<?php

namespace Tests\Feature;

use App\Http\Middleware\NormalizeRupiahInput;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Price fields are text inputs showing "1.500.000". The browser submits a
 * plain number, but when JavaScript fails the formatted text arrives; the
 * server must still store the right number.
 */
class RupiahPriceInputTest extends TestCase
{
    use RefreshDatabase;

    private User $pemilik;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pemilik = User::factory()->create(); // role Pemilik
    }

    private function product(array $overrides = []): Product
    {
        return Product::create(array_merge([
            'product_name' => 'TOPLES JUMBO', 'sale_price' => 1500000, 'sale_unit' => 'Buah',
            'purchase_unit' => 'Dus', 'dus_to_unit' => 1, 'stock' => 10,
            'default_buy_price' => 1250000, 'default_buy_discount' => 5,
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function updateForm(array $overrides = []): array
    {
        return array_merge([
            'product_name' => 'TOPLES JUMBO', 'sale_price' => '1500000', 'default_buy_price' => '1250000',
            'default_buy_discount' => '5', 'sale_unit' => 'Buah', 'purchase_unit' => 'Dus',
            'dus_to_unit' => '1', 'stock_qty' => '10', 'stock_unit' => 'Buah',
        ], $overrides);
    }

    public function test_store_accepts_formatted_price_and_saves_plain_number(): void
    {
        $this->actingAs($this->pemilik)->post(route('products.store'), [
            'product_name' => 'EMBER 20L',
            'default_buy_price' => '1.500.000',
            'sale_price' => 'Rp 1.750.000',
            'stock_qty' => 10,
            'stock_unit' => 'Buah',
            'image' => UploadedFile::fake()->image('produk.jpg'),
        ])->assertSessionDoesntHaveErrors();

        $product = Product::where('product_name', 'EMBER 20L')->firstOrFail();
        $this->assertEquals(1500000, (float) $product->default_buy_price);
        $this->assertEquals(1750000, (float) $product->sale_price);
    }

    public function test_update_accepts_formatted_price_with_decimal_comma(): void
    {
        $product = $this->product();

        $this->actingAs($this->pemilik)
            ->put(route('products.update', $product), $this->updateForm(['sale_price' => '1.666,67', 'default_buy_price' => '1.500.000']))
            ->assertSessionDoesntHaveErrors();

        $this->assertEquals(1666.67, (float) $product->fresh()->sale_price);
        $this->assertEquals(1500000, (float) $product->fresh()->default_buy_price);
    }

    public function test_plain_number_from_javascript_is_unchanged_including_decimals(): void
    {
        $product = $this->product();

        $this->actingAs($this->pemilik)
            ->put(route('products.update', $product), $this->updateForm(['sale_price' => '1500.5', 'default_buy_price' => '1500000']))
            ->assertSessionDoesntHaveErrors();

        $this->assertEquals(1500.5, (float) $product->fresh()->sale_price);
        $this->assertEquals(1500000, (float) $product->fresh()->default_buy_price);
    }

    public function test_text_that_is_not_a_price_is_rejected_with_indonesian_message(): void
    {
        $product = $this->product();

        $this->actingAs($this->pemilik)
            ->put(route('products.update', $product), $this->updateForm(['sale_price' => 'seribu']))
            ->assertSessionHasErrors(['sale_price' => 'Harga jual harus berupa angka.']);

        $this->assertEquals(1500000, (float) $product->fresh()->sale_price);
    }

    public function test_edit_form_shows_prices_with_thousand_separators(): void
    {
        $product = $this->product(['sale_price' => 1666.67]);

        $this->actingAs($this->pemilik)
            ->get(route('products.edit', $product))
            ->assertOk()
            ->assertSee('id="default_buy_price" name="default_buy_price"', false)
            ->assertSee('value="1.250.000"', false)
            ->assertSee('value="1.666,67"', false)
            ->assertSee('inputmode="numeric"', false)
            ->assertSee('x-rupiah', false)
            ->assertSee('Harga Beli Default')
            ->assertSee('Diskon Beli Default (%)');
    }

    public function test_sale_rows_accept_formatted_prices_and_total_is_correct(): void
    {
        $customer = Customer::create(['customer_name' => 'Budi', 'phone' => '081234567890', 'address' => 'Medan']);
        $toples = $this->product(['sale_price' => 60000, 'stock' => 100]);
        $baskom = $this->product(['product_name' => 'BASKOM 123', 'sale_price' => 1666.67, 'stock' => 100]);

        $this->actingAs($this->pemilik)->post(route('sales.store'), [
            'customer_id' => $customer->id,
            'sale_date' => '2026-12-01',
            'payment_method' => 'Cash',
            'payment_status' => 'Lunas',
            'product_id' => [$toples->id, $baskom->id],
            'quantity' => [2, 3],
            'unit' => ['Buah', 'Buah'],
            'price' => ['60.000', '1.666,67'],
            'discount' => [0, 0],
        ])->assertSessionDoesntHaveErrors()->assertSessionMissing('error');

        $sale = Sale::firstOrFail();
        $this->assertEquals(125000.01, (float) $sale->total_amount);
        $this->assertEquals([60000.0, 1666.67], $sale->details()->orderBy('product_id')->pluck('price')->map(fn ($price) => (float) $price)->all());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function normalizeCases(): array
    {
        return [
            'thousands' => ['1.500.000', '1500000'],
            'thousands with decimals' => ['1.666,67', '1666.67'],
            'with Rp prefix' => ['Rp 25.000', '25000'],
            'decimal comma only' => ['12,5', '12.5'],
            'plain integer' => ['1500000', '1500000'],
            'plain decimal from JS/database' => ['15000.00', '15000.00'],
            'one thousand group' => ['1.500', '1500'],
            'not a number stays as typed' => ['seribu', 'seribu'],
            'empty' => ['', ''],
        ];
    }

    #[DataProvider('normalizeCases')]
    public function test_normalize_rules(string $input, string $expected): void
    {
        $this->assertSame($expected, NormalizeRupiahInput::normalize($input));
    }

    public function test_quantity_and_discount_are_not_touched(): void
    {
        $product = $this->product();

        // "1.5" stock and "2.5" discount are decimals, not thousands.
        $this->actingAs($this->pemilik)
            ->put(route('products.update', $product), $this->updateForm(['stock_qty' => '1.5', 'default_buy_discount' => '2.5']))
            ->assertSessionDoesntHaveErrors();

        $this->assertEquals(1.5, (float) $product->fresh()->stock);
        $this->assertEquals(2.5, (float) $product->fresh()->default_buy_discount);
    }
}
