<?php

namespace Tests\Feature;

use App\Console\Commands\SeedOwnerFlow;
use App\Models\CartItem;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseDetail;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderDetail;
use App\Models\Receivable;
use App\Models\ReceivablePayment;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class SeedOwnerFlowCommandTest extends TestCase
{
    use RefreshDatabase;

    private const TABLES = [
        Product::class, Supplier::class, Customer::class, PurchaseOrder::class, PurchaseOrderDetail::class,
        Purchase::class, PurchaseDetail::class, Sale::class, SaleDetail::class, Receivable::class,
        ReceivablePayment::class, Delivery::class, CartItem::class, User::class, Role::class,
    ];

    private string $storageDir;

    private User $admin;

    private Product $existingProduct;

    private Customer $existingCustomer;

    private Supplier $existingSupplier;

    protected function setUp(): void
    {
        parent::setUp();

        // 05:00 UTC = 12:00 WIB, same calendar day.
        Carbon::setTestNow(Carbon::parse('2026-10-29 05:00:00', 'UTC'));
        Http::preventStrayRequests();

        $this->storageDir = sys_get_temp_dir().'/owner-flow-test-'.uniqid();
        File::ensureDirectoryExists($this->storageDir.'/app');
        $this->app->useStoragePath($this->storageDir);

        Role::create(['role_name' => 'Karyawan']);
        $this->admin = User::factory()->create([
            'name' => 'Admin Sentosa', 'email' => SeedOwnerFlow::ADMIN_EMAIL,
            'role_id' => Role::firstOrCreate(['role_name' => 'Pemilik'])->id,
        ]);

        // Real shop data that must never change.
        $this->existingProduct = Product::create([
            'product_name' => 'EMBER LAMA', 'sale_price' => 15000, 'sale_unit' => 'Buah', 'purchase_unit' => 'Dus',
            'dus_to_unit' => 1, 'stock' => 37, 'default_buy_price' => 9000, 'default_buy_discount' => 0,
        ]);
        $this->existingCustomer = Customer::create(['customer_name' => 'Pelanggan Lama', 'phone' => '0811', 'address' => 'Medan']);
        $this->existingSupplier = Supplier::create(['supplier_name' => 'Supplier Lama']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        File::deleteDirectory($this->storageDir);

        parent::tearDown();
    }

    /**
     * @return array<string, int>
     */
    private function counts(): array
    {
        return collect(self::TABLES)->mapWithKeys(fn (string $model) => [class_basename($model) => $model::count()])->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function existingSnapshot(): array
    {
        return [
            'product' => array_intersect_key($this->existingProduct->fresh()->getRawOriginal(), array_flip(['product_name', 'sale_price', 'stock', 'default_buy_price', 'updated_at'])),
            'customer' => array_intersect_key($this->existingCustomer->fresh()->getRawOriginal(), array_flip(['customer_name', 'phone', 'address', 'updated_at'])),
            'supplier' => array_intersect_key($this->existingSupplier->fresh()->getRawOriginal(), array_flip(['supplier_name', 'updated_at'])),
            'admin' => array_intersect_key($this->admin->fresh()->getRawOriginal(), array_flip(['name', 'email', 'password', 'role_id', 'updated_at'])),
        ];
    }

    private function logFile(): string
    {
        return $this->storageDir.'/app/owner-flow-seed-log.json';
    }

    private function stockOf(string $name): float
    {
        return (float) Product::where('product_name', $name)->value('stock');
    }

    public function test_dry_run_is_default_and_writes_nothing(): void
    {
        $before = $this->counts();

        $this->artisan('seed:owner-flow')
            ->expectsOutputToContain('[DRY RUN]')
            ->expectsOutputToContain('Baskom Plastik 33')
            ->expectsOutputToContain(SeedOwnerFlow::ADMIN_EMAIL)
            ->assertSuccessful();

        $this->assertSame($before, $this->counts());
        $this->assertFileDoesNotExist($this->logFile());
    }

    public function test_apply_creates_full_flow_with_manual_stock_and_all_on_behalf_of_admin(): void
    {
        $this->artisan('seed:owner-flow --apply')
            ->expectsOutputToContain('Data uji berhasil dibuat')
            ->expectsOutputToContain('Admin Sentosa <'.SeedOwnerFlow::ADMIN_EMAIL.'>')
            ->assertSuccessful();

        // Stok: Baskom 2 Dus (48) − 10 = 38;
        // Toples 3 Karton (12 Lusin = 144) − 1 Lusin − 6 Buah = 126; Kursi 1 Kodi (20) − 4 = 16.
        // Pesanan toko online dan WhatsApp belum memotong stok sebelum "Proses".
        $this->assertSame(38.0, $this->stockOf('Baskom Plastik 33'));
        $this->assertSame(126.0, $this->stockOf('Toples Kaca 12'));
        $this->assertSame(16.0, $this->stockOf('Kursi Santai 07'));

        $this->assertSame(3, Product::where('created_by', $this->admin->id)->count());
        $this->assertTrue(Supplier::where('supplier_name', 'CV Maju Jaya')->exists());

        $pos = PurchaseOrder::whereHas('supplier', fn ($q) => $q->where('supplier_name', 'CV Maju Jaya'))->orderBy('po_id')->get();
        $this->assertSame(['Completed', 'Pending'], $pos->pluck('status')->all());
        $purchase = Purchase::sole();
        $this->assertSame($pos[0]->po_id, $purchase->po_id);
        $this->assertSame($this->admin->id, $purchase->user_id);
        $this->assertEquals(48 * 4000 + 12 * 60000 * 0.95 + 20 * 45000, $purchase->total_amount);
        $this->assertSame(0, Purchase::where('po_id', $pos[1]->po_id)->count());

        $sales = Sale::orderBy('sale_id')->get();
        $this->assertCount(4, $sales);
        $this->assertSame([$this->admin->id], $sales->pluck('user_id')->unique()->values()->all());
        $this->assertSame(['2026-10-29'], $sales->map(fn ($s) => (string) $s->sale_date)->unique()->values()->all());
        $this->assertSame(['Lunas', 'Belum Bayar', 'Belum Bayar', 'Belum Bayar'], $sales->pluck('payment_status')->all());
        $this->assertSame([false, false, true, true], $sales->map(fn ($s) => (bool) $s->is_new)->all());
        $this->assertEquals(10 * 7000 + 90000, $sales[0]->total_amount);
        $this->assertEquals(4 * 65000 + 6 * 8000, $sales[1]->total_amount);

        $receivable = Receivable::sole();
        $this->assertSame($sales[1]->sale_id, $receivable->sale_id);
        $this->assertSame('2026-11-12', (string) $receivable->due_date);
        $this->assertEquals(100000, $receivable->paid_amount);
        $this->assertEquals(208000, $receivable->remaining_amount);
        $this->assertSame('Unpaid', $receivable->status);
        $this->assertSame(1, ReceivablePayment::count());

        $delivery = Delivery::sole();
        $this->assertSame($sales[1]->sale_id, $delivery->sale_id);
        $this->assertSame('Budi Santoso', $delivery->recipient_name);

        $this->assertSame('Rina Wijaya', $sales[2]->customer->customer_name);
        $this->assertStringStartsWith('Pembeli: Rina Wijaya', $sales[2]->notes);
        $this->assertSame('Siti Rahmawati', $sales[3]->customer->customer_name);
        $this->assertStringContainsString('Pesanan via WhatsApp', $sales[3]->notes);
        $this->assertSame(0, CartItem::count());

        $log = json_decode(File::get($this->logFile()), true);
        $this->assertCount(3, $log['ids']['products']);
        $this->assertCount(4, $log['ids']['sales']);
        $this->assertCount(2, $log['ids']['purchase_orders']);
        $this->assertSame(SeedOwnerFlow::ADMIN_EMAIL, $log['user']['email']);
    }

    public function test_dashboard_shows_the_two_new_orders_and_proses_works(): void
    {
        $this->artisan('seed:owner-flow --apply')->assertSuccessful();
        $wa = Sale::where('notes', 'like', 'Pesanan via WhatsApp%')->sole();

        $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()->assertSee('2 Pesanan Baru!');

        $this->actingAs($this->admin)->patch(route('sales.tandai-diproses', $wa->sale_id));
        $this->assertSame(14.0, $this->stockOf('Kursi Santai 07'));
        $this->assertSame(114.0, $this->stockOf('Toples Kaca 12'));
    }

    public function test_apply_twice_does_not_duplicate(): void
    {
        $this->artisan('seed:owner-flow --apply')->assertSuccessful();
        $after = $this->counts();
        $log = File::get($this->logFile());

        $this->artisan('seed:owner-flow --apply')->expectsOutputToContain('sudah dibuat pada')->assertSuccessful();

        $this->assertSame($after, $this->counts());
        $this->assertSame($log, File::get($this->logFile()));
    }

    public function test_undo_removes_everything_logged_and_existing_data_is_untouched(): void
    {
        $before = $this->counts();
        $snapshot = $this->existingSnapshot();

        $this->artisan('seed:owner-flow --apply')->assertSuccessful();
        $this->assertSame($snapshot, $this->existingSnapshot());

        $this->artisan('seed:owner-flow --undo')->expectsOutputToContain('Data uji dihapus')->assertSuccessful();

        $this->assertSame($before, $this->counts());
        $this->assertSame($snapshot, $this->existingSnapshot());
        $this->assertFalse(Product::where('product_name', 'Baskom Plastik 33')->exists());
        $this->assertFileDoesNotExist($this->logFile());

        // Can be applied again from scratch afterwards.
        $this->artisan('seed:owner-flow --apply')->assertSuccessful();
        $this->assertSame(38.0, $this->stockOf('Baskom Plastik 33'));
    }

    public function test_undo_stops_when_owner_added_data_on_top_unless_with_related(): void
    {
        $before = $this->counts();
        $this->artisan('seed:owner-flow --apply')->assertSuccessful();

        // Pemilik melunasi sisa piutang uji lewat aplikasi.
        $receivable = Receivable::sole();
        $this->actingAs($this->admin)->post(route('piutang.bayar', $receivable->receivable_id), ['amount' => 208000, 'payment_date' => '2026-10-29']);
        $this->assertSame(2, ReceivablePayment::count());

        $this->artisan('seed:owner-flow --undo')
            ->expectsOutputToContain('Pembayaran piutang #2')
            ->assertFailed();
        $this->assertSame(3, Product::where('created_by', $this->admin->id)->count());

        $this->artisan('seed:owner-flow --undo --with-related')->assertSuccessful();
        $this->assertSame($before, $this->counts());
    }

    public function test_undo_refuses_related_data_that_also_contains_real_products(): void
    {
        $this->artisan('seed:owner-flow --apply')->assertSuccessful();
        $baskom = Product::where('product_name', 'Baskom Plastik 33')->sole();

        // Pemilik mencatat penjualan campuran produk uji + produk asli.
        $this->actingAs($this->admin)->post(route('sales.store'), [
            'sale_date' => '2026-10-29', 'payment_method' => 'Cash', 'payment_status' => 'Lunas',
            'product_id' => [$baskom->id, $this->existingProduct->id], 'quantity' => [1, 2], 'unit' => ['Buah', 'Buah'],
            'price' => [7000, 15000], 'discount' => [0, 0],
        ]);
        $this->assertSame(35.0, (float) $this->existingProduct->fresh()->stock);

        $this->artisan('seed:owner-flow --undo --with-related')
            ->expectsOutputToContain('produk toko asli')
            ->assertFailed();

        $this->assertTrue($baskom->exists());
        $this->assertSame(35.0, (float) $this->existingProduct->fresh()->stock);
    }

    public function test_missing_admin_stops_with_clear_message(): void
    {
        $this->admin->delete();
        $before = $this->counts();

        $this->artisan('seed:owner-flow --apply')
            ->expectsOutputToContain('User admin@tokosentosa.com tidak ditemukan')
            ->assertFailed();

        $this->assertSame($before, $this->counts());
        $this->assertFileDoesNotExist($this->logFile());
    }

    public function test_admin_without_pemilik_role_is_refused(): void
    {
        $this->admin->update(['role_id' => Role::firstWhere('role_name', 'Karyawan')->id]);

        $this->artisan('seed:owner-flow --apply')->expectsOutputToContain('bukan Pemilik')->assertFailed();

        $this->assertSame(0, Sale::count());
    }

    public function test_existing_name_conflict_refuses_apply(): void
    {
        Supplier::create(['supplier_name' => 'cv maju jaya']);
        $before = $this->counts();

        $this->artisan('seed:owner-flow --apply')
            ->expectsOutputToContain('Supplier "CV Maju Jaya" sudah ada')
            ->assertFailed();

        $this->assertSame($before, $this->counts());
    }

    public function test_early_morning_wib_refuses_apply_so_dates_are_never_yesterday(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-29 20:00:00', 'UTC')); // 30 Okt 03:00 WIB
        $before = $this->counts();

        $this->artisan('seed:owner-flow --apply')->expectsOutputToContain('07:00–23:59 WIB')->assertFailed();

        $this->assertSame($before, $this->counts());
    }

    public function test_failure_midway_rolls_everything_back(): void
    {
        $before = $this->counts();
        Sale::creating(function (Sale $sale) {
            if (str_contains((string) $sale->notes, 'WhatsApp')) {
                throw new RuntimeException('simulasi gagal');
            }
        });

        $this->artisan('seed:owner-flow --apply')->expectsOutputToContain('tidak ada data yang disimpan')->assertFailed();

        $this->assertSame($before, $this->counts());
        $this->assertFileDoesNotExist($this->logFile());
    }

    public function test_apply_and_undo_together_is_rejected(): void
    {
        $this->artisan('seed:owner-flow --apply --undo')->assertFailed();

        $this->assertSame(0, Sale::count());
    }
}
