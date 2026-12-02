<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Role;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SaleTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::create(['role_name' => 'Pemilik']);
        $this->user = User::create([
            'name' => 'Test User',
            'email' => 'test@test.com',
            'password' => bcrypt('password'),
            'role_id' => $role->id,
        ]);
    }

    public function test_can_view_sales_index()
    {
        $response = $this->actingAs($this->user)
            ->get(route('sales.index'));

        $response->assertStatus(200);
    }

    public function test_sales_index_marks_unprocessed_orders_until_processed(): void
    {
        $sale = fn (bool $isNew, int $total) => Sale::create([
            'user_id' => $this->user->id, 'sale_date' => '2026-12-01', 'payment_method' => 'Transfer Bank',
            'payment_status' => 'Belum Bayar', 'total_amount' => $total, 'is_new' => $isNew,
        ]);
        $whatsappOrder = $sale(true, 459000);
        $adminSale = $sale(false, 100000);

        $rowOf = function (string $html, Sale $sale): string {
            $invoice = 'INV-'.str_pad((string) $sale->sale_id, 3, '0', STR_PAD_LEFT);
            preg_match('/<tr>(?:(?!<\/tr>).)*'.preg_quote($invoice, '/').'(?:(?!<\/tr>).)*<\/tr>/s', $html, $row);

            return $row[0] ?? '';
        };

        $html = $this->actingAs($this->user)->get(route('sales.index'))->assertOk()->getContent();

        $this->assertStringContainsString('Belum diproses', $rowOf($html, $whatsappOrder));
        $this->assertStringNotContainsString('Belum diproses', $rowOf($html, $adminSale));
        $this->assertNotSame('', $rowOf($html, $adminSale));
        $this->assertSame(1, substr_count($html, 'data-badge="belum-diproses"'));

        // After "Proses" the label is gone.
        $whatsappOrder->update(['is_new' => false]);
        $html = $this->actingAs($this->user)->get(route('sales.index'))->assertOk()->getContent();

        $this->assertStringNotContainsString('Belum diproses', $html);
    }

    public function test_can_view_create_sale_form()
    {
        $response = $this->actingAs($this->user)
            ->get(route('sales.create'));

        $response->assertStatus(200);
    }

    public function test_can_create_sale()
    {
        $product = Product::create([
            'product_name' => 'Produk Test',
            'brand' => 'Brand Test',
            'default_buy_price' => 10000,
            'default_buy_discount' => 0,
            'sale_price' => 15000,
            'sale_unit' => 'Lusin',
            'purchase_unit' => 'Dus',
            'dus_to_unit' => 12,
            'stock' => 24, // 2 dozen in base units (Buah)
        ]);

        $response = $this->actingAs($this->user)
            ->post(route('sales.store'), [
                'sale_date' => now()->format('Y-m-d'),
                'payment_method' => 'Cash',
                'payment_status' => 'Lunas',
                'notes' => null,
                'product_id' => [$product->id],
                'quantity' => [1],
                'price' => [15000],
                'discount' => [0],
                'unit' => ['Lusin'],
            ]);

        $response->assertRedirect(route('sales.index'));
        $this->assertDatabaseHas('sales', [
            'payment_method' => 'Cash',
            'payment_status' => 'Lunas',
        ]);

        // Stok berkurang 12 (1 Lusin = 12 Buah), bukan 1
        $this->assertEquals(12, $product->fresh()->stock);
    }

    public function test_cannot_create_sale_if_stock_insufficient()
    {
        $product = Product::create([
            'product_name' => 'Produk Test',
            'brand' => 'Brand Test',
            'default_buy_price' => 10000,
            'default_buy_discount' => 0,
            'sale_price' => 15000,
            'sale_unit' => 'Lusin',
            'purchase_unit' => 'Dus',
            'dus_to_unit' => 12,
            'stock' => 1,
        ]);

        $response = $this->actingAs($this->user)
            ->from(route('sales.create'))
            ->post(route('sales.store'), [
                'sale_date' => now()->format('Y-m-d'),
                'payment_method' => 'Cash',
                'payment_status' => 'Lunas',
                'product_id' => [$product->id],
                'quantity' => [5], // melebihi stok
                'price' => [15000],
                'discount' => [0],
                'unit' => ['Lusin'],
            ]);

        // Redirect back to the form (not the index) with a specific error —
        // nothing is silently swallowed.
        $response->assertRedirect(route('sales.create'));
        $response->assertSessionHas('error');
        $this->assertStringContainsString('Produk Test', session('error'));
        $this->assertStringContainsString('tidak mencukupi', session('error'));

        // Stok tidak berubah, dan tidak ada sale/detail yang tersimpan.
        $this->assertEquals(1, $product->fresh()->stock);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('sale_details', 0);

        // withInput() flashed the whole form — old() must repopulate every
        // item row on the next render of the create form, not just leave
        // the user with a single blank row to start over from.
        $response->assertSessionHasInput([
            'product_id.0' => (string) $product->id,
            'quantity.0' => '5',
            'price.0' => '15000',
            'unit.0' => 'Lusin',
        ]);

        $formResponse = $this->actingAs($this->user)->get(route('sales.create'));
        $formResponse->assertStatus(200);
        $formResponse->assertSee('value="5"', false);
        $formResponse->assertSee('value="15000"', false);

        // The failing product's <option> must carry `selected` so the
        // dropdown itself (not just the qty/price inputs) survives the redirect.
        $this->assertMatchesRegularExpression(
            '/<option value="'.$product->id.'"[^>]*selected/',
            $formResponse->getContent()
        );
    }

    public function test_can_delete_sale_and_restore_stock()
    {
        $product = Product::create([
            'product_name' => 'Produk Test',
            'brand' => 'Brand Test',
            'default_buy_price' => 10000,
            'default_buy_discount' => 0,
            'sale_price' => 15000,
            'sale_unit' => 'Lusin',
            'purchase_unit' => 'Dus',
            'dus_to_unit' => 12,
            'stock' => 36, // 3 dozen in base units (Buah)
        ]);

        // Buat sale dulu (2 Lusin = 24 Buah)
        $this->actingAs($this->user)
            ->post(route('sales.store'), [
                'sale_date' => now()->format('Y-m-d'),
                'payment_method' => 'Cash',
                'payment_status' => 'Lunas',
                'product_id' => [$product->id],
                'quantity' => [2],
                'price' => [15000],
                'discount' => [0],
                'unit' => ['Lusin'],
            ]);

        $sale = Sale::latest('sale_id')->first();

        // Hapus sale
        $this->actingAs($this->user)
            ->delete(route('sales.destroy', $sale->sale_id));

        // Stok kembali ke 36
        $this->assertEquals(36, $product->fresh()->stock);
    }
}
