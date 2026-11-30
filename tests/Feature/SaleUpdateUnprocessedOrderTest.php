<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Product;
use App\Models\Receivable;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Production case (sale #18): a WhatsApp order not yet processed has an
 * out-of-stock item; the owner removes that row in the edit form and saves.
 * That must work without a database error, recalculate the total, leave
 * stock alone until "Proses", and never create a receivable for nothing owed.
 */
class SaleUpdateUnprocessedOrderTest extends TestCase
{
    use RefreshDatabase;

    private User $pemilik;

    private Customer $customer;

    private Product $toples;

    private Product $baskom;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pemilik = User::factory()->create(); // role Pemilik
        $this->customer = Customer::create(['customer_name' => 'Budi', 'phone' => 'whatsapp:+6281234567890', 'address' => 'Jl. Bengkalis II']);
        $this->toples = $this->product('TOPLES JUMBO', 120); // 10 Lusin
        $this->baskom = $this->product('BASKOM 123', 0);     // habis
    }

    private function product(string $name, float $stock): Product
    {
        return Product::create([
            'product_name' => $name, 'sale_price' => 60000, 'sale_unit' => 'Lusin',
            'purchase_unit' => 'Dus', 'dus_to_unit' => 1, 'stock' => $stock,
            'default_buy_price' => 0, 'default_buy_discount' => 0,
        ]);
    }

    /**
     * Same shape as WhatsAppController::createOrder(): Belum Bayar, no
     * receivable, stock not yet deducted (is_new).
     *
     * @param  array<string, mixed>  $overrides
     */
    private function whatsappOrder(array $overrides = []): Sale
    {
        $sale = Sale::create(array_merge([
            'customer_id' => $this->customer->id,
            'user_id' => $this->pemilik->id,
            'sale_date' => '2026-11-30',
            'payment_method' => 'Transfer Bank',
            'payment_status' => 'Belum Bayar',
            'total_amount' => 180000,
            'is_new' => true,
            'notes' => 'Pesanan via WhatsApp (whatsapp:+6281234567890)',
        ], $overrides));

        foreach ([[$this->toples, 2], [$this->baskom, 1]] as [$product, $qty]) {
            SaleDetail::create([
                'sale_id' => $sale->sale_id, 'product_id' => $product->id, 'quantity' => $qty,
                'unit' => 'Lusin', 'price' => 60000, 'discount' => 0, 'subtotal' => $qty * 60000,
            ]);
        }

        return $sale;
    }

    /**
     * What the edit form submits after the BASKOM row is removed: the
     * payment method falls back to the first option ("Cash") and "Jatuh
     * Tempo" is empty, as it is for every WhatsApp order.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function formWithOnlyToples(array $overrides = []): array
    {
        return array_merge([
            'customer_id' => $this->customer->id,
            'sale_date' => '2026-11-30',
            'payment_method' => 'Cash',
            'payment_status' => 'Belum Bayar',
            'due_date' => '',
            'notes' => 'Pesanan via WhatsApp (whatsapp:+6281234567890)',
            'product_id' => [$this->toples->id],
            'quantity' => [2],
            'unit' => ['Lusin'],
            'price' => [60000],
            'discount' => [0],
        ], $overrides);
    }

    public function test_removing_an_item_from_unprocessed_whatsapp_order_saves_without_database_error(): void
    {
        $sale = $this->whatsappOrder();

        $this->actingAs($this->pemilik)
            ->put(route('sales.update', $sale->sale_id), $this->formWithOnlyToples())
            ->assertRedirect(route('sales.show', $sale->sale_id))
            ->assertSessionMissing('error');

        $sale->refresh();
        $this->assertEquals(120000, (float) $sale->total_amount);
        $this->assertSame([$this->toples->id], $sale->details()->pluck('product_id')->all());

        // Stock untouched until Proses.
        $this->assertEquals(120, $this->toples->fresh()->stock);
        $this->assertEquals(0, $this->baskom->fresh()->stock);

        // Belum Bayar without a due date: receivable for what is owed, no due date.
        $receivable = Receivable::where('sale_id', $sale->sale_id)->firstOrFail();
        $this->assertNull($receivable->due_date);
        $this->assertEquals(120000, (float) $receivable->amount);
        $this->assertEquals(0, (float) $receivable->paid_amount);
        $this->assertEquals(120000, (float) $receivable->remaining_amount);
        $this->assertSame('Unpaid', $receivable->status);

        // Proses deducts only what is left: 120 - 2 Lusin (24) = 96.
        $this->actingAs($this->pemilik)
            ->patch(route('sales.tandai-diproses', $sale->sale_id))
            ->assertSessionHas('success');

        $this->assertEquals(96, $this->toples->fresh()->stock);
        $this->assertEquals(0, $this->baskom->fresh()->stock);
        $this->assertFalse((bool) $sale->fresh()->is_new);
    }

    public function test_removing_every_item_is_refused_with_a_clear_message(): void
    {
        $sale = $this->whatsappOrder();

        $this->actingAs($this->pemilik)
            ->from(route('sales.edit', $sale->sale_id))
            ->put(route('sales.update', $sale->sale_id), $this->formWithOnlyToples([
                'product_id' => [], 'quantity' => [], 'unit' => [], 'price' => [], 'discount' => [],
            ]))
            ->assertRedirect(route('sales.edit', $sale->sale_id))
            ->assertSessionHasErrors(['product_id' => 'Penjualan harus berisi minimal satu barang. Jika semua barang dibatalkan, hapus penjualan ini.']);

        $this->assertSame(2, $sale->details()->count());
        $this->assertEquals(180000, (float) $sale->fresh()->total_amount);
        $this->assertSame(0, Receivable::count());
    }

    public function test_no_receivable_is_created_when_nothing_is_owed(): void
    {
        $sale = $this->whatsappOrder();

        $this->actingAs($this->pemilik)
            ->put(route('sales.update', $sale->sale_id), $this->formWithOnlyToples(['price' => [0]]))
            ->assertRedirect(route('sales.show', $sale->sale_id));

        $this->assertEquals(0, (float) $sale->fresh()->total_amount);
        $this->assertSame(0, Receivable::count());
    }

    public function test_due_date_given_is_saved_on_the_receivable(): void
    {
        $sale = $this->whatsappOrder();

        $this->actingAs($this->pemilik)
            ->put(route('sales.update', $sale->sale_id), $this->formWithOnlyToples(['payment_method' => 'Utang', 'due_date' => '2026-12-14']));

        $this->assertSame('2026-12-14', substr((string) Receivable::where('sale_id', $sale->sale_id)->value('due_date'), 0, 10));
    }

    public function test_existing_receivable_remaining_amount_follows_the_new_total(): void
    {
        $sale = $this->whatsappOrder(['is_new' => false, 'payment_method' => 'Utang']);
        Receivable::create([
            'sale_id' => $sale->sale_id, 'customer_id' => $this->customer->id, 'due_date' => '2026-12-14',
            'amount' => 180000, 'paid_amount' => 50000, 'remaining_amount' => 130000, 'status' => 'Unpaid',
        ]);
        $this->toples->update(['stock' => 96]); // 2 Lusin already deducted when processed

        $this->actingAs($this->pemilik)
            ->put(route('sales.update', $sale->sale_id), $this->formWithOnlyToples(['payment_method' => 'Utang', 'due_date' => '2026-12-14']));

        $receivable = Receivable::where('sale_id', $sale->sale_id)->firstOrFail();
        $this->assertEquals(120000, (float) $receivable->amount);
        $this->assertEquals(50000, (float) $receivable->paid_amount);
        $this->assertEquals(70000, (float) $receivable->remaining_amount);
        $this->assertSame('Unpaid', $receivable->status);
    }

    public function test_existing_receivable_is_paid_when_new_total_is_covered_by_payments(): void
    {
        $sale = $this->whatsappOrder(['is_new' => false, 'payment_method' => 'Utang']);
        Receivable::create([
            'sale_id' => $sale->sale_id, 'customer_id' => $this->customer->id, 'due_date' => '2026-12-14',
            'amount' => 180000, 'paid_amount' => 150000, 'remaining_amount' => 30000, 'status' => 'Unpaid',
        ]);
        $this->toples->update(['stock' => 96]);

        $this->actingAs($this->pemilik)
            ->put(route('sales.update', $sale->sale_id), $this->formWithOnlyToples(['payment_method' => 'Utang', 'due_date' => '2026-12-14']));

        $receivable = Receivable::where('sale_id', $sale->sale_id)->firstOrFail();
        $this->assertEquals(0, (float) $receivable->remaining_amount);
        $this->assertSame('Paid', $receivable->status);
        $this->assertSame(1, Receivable::count());
    }

    public function test_failed_update_rolls_back_every_change(): void
    {
        // Processed order: stock is given back and re-checked inside the
        // transaction; asking more than the stock fails after the rows were
        // already deleted — everything must be rolled back.
        $sale = $this->whatsappOrder(['is_new' => false]);
        $this->toples->update(['stock' => 96]);

        $this->actingAs($this->pemilik)
            ->put(route('sales.update', $sale->sale_id), $this->formWithOnlyToples(['quantity' => [50]]))
            ->assertSessionHas('error');

        $this->assertSame(2, $sale->details()->count());
        $this->assertEquals(180000, (float) $sale->fresh()->total_amount);
        $this->assertSame('Transfer Bank', $sale->fresh()->payment_method);
        $this->assertEquals(96, $this->toples->fresh()->stock);
        $this->assertSame(0, Receivable::count());
    }

    public function test_store_belum_bayar_without_due_date_creates_receivable_without_due_date(): void
    {
        $this->actingAs($this->pemilik)
            ->post(route('sales.store'), $this->formWithOnlyToples(['payment_method' => 'Utang']))
            ->assertSessionMissing('error');

        $receivable = Receivable::firstOrFail();
        $this->assertNull($receivable->due_date);
        $this->assertEquals(120000, (float) $receivable->remaining_amount);
        $this->assertEquals(96, $this->toples->fresh()->stock); // direct sale deducts at once, as before
    }

    public function test_store_with_nothing_owed_creates_no_receivable(): void
    {
        $this->actingAs($this->pemilik)
            ->post(route('sales.store'), $this->formWithOnlyToples(['payment_method' => 'Utang', 'price' => [0]]));

        $this->assertSame(1, Sale::count());
        $this->assertSame(0, Receivable::count());
    }
}
