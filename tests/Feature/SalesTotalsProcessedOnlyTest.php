<?php

namespace Tests\Feature;

use App\Exports\PenjualanExport;
use App\Exports\PiutangExport;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Receivable;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\View;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

/**
 * Production case: "Penjualan Bulan Ini" showed Rp 459.000, exactly INV-034,
 * a WhatsApp order still in "Pesanan Baru" (is_new = true, not processed).
 * Only processed sales (is_new = false) count — everywhere — and an order
 * counts as soon as "Proses" is pressed.
 */
class SalesTotalsProcessedOnlyTest extends TestCase
{
    use RefreshDatabase;

    private User $pemilik;

    private Customer $customer;

    private Sale $adminSale;

    private Sale $whatsappOrder;

    private Receivable $adminReceivable;

    private Receivable $whatsappReceivable;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-15 10:00:00');

        $this->pemilik = User::factory()->create(); // role Pemilik
        $this->customer = Customer::create(['customer_name' => 'Budi', 'phone' => '081234567890', 'address' => 'Medan']);
        $product = Product::create([
            'product_name' => 'TOPLES JUMBO', 'sale_price' => 51000, 'sale_unit' => 'Lusin',
            'purchase_unit' => 'Dus', 'dus_to_unit' => 1, 'stock' => 240,
            'default_buy_price' => 0, 'default_buy_discount' => 0,
        ]);

        // Admin sale (is_new = false from the start), on credit.
        $this->adminSale = Sale::create([
            'customer_id' => $this->customer->id, 'user_id' => $this->pemilik->id, 'sale_date' => '2026-12-02',
            'payment_method' => 'Utang', 'payment_status' => 'Belum Bayar', 'total_amount' => 100000, 'is_new' => false,
        ]);
        $this->adminReceivable = Receivable::create([
            'sale_id' => $this->adminSale->sale_id, 'customer_id' => $this->customer->id, 'due_date' => '2026-12-20',
            'amount' => 100000, 'paid_amount' => 40000, 'remaining_amount' => 60000, 'status' => 'Unpaid',
        ]);

        // INV-034: WhatsApp order not processed yet. Its receivable exists
        // because the owner edited the order as "Belum Bayar".
        $this->whatsappOrder = Sale::create([
            'customer_id' => $this->customer->id, 'user_id' => $this->pemilik->id, 'sale_date' => '2026-12-01',
            'payment_method' => 'Transfer Bank', 'payment_status' => 'Belum Bayar', 'total_amount' => 459000, 'is_new' => true,
            'notes' => 'Pesanan via WhatsApp',
        ]);
        SaleDetail::create([
            'sale_id' => $this->whatsappOrder->sale_id, 'product_id' => $product->id, 'quantity' => 9,
            'unit' => 'Lusin', 'price' => 51000, 'discount' => 0, 'subtotal' => 459000,
        ]);
        $this->whatsappReceivable = Receivable::create([
            'sale_id' => $this->whatsappOrder->sale_id, 'customer_id' => $this->customer->id, 'due_date' => '2026-12-10',
            'amount' => 459000, 'paid_amount' => 0, 'remaining_amount' => 459000, 'status' => 'Unpaid',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function proses(): void
    {
        $this->actingAs($this->pemilik)
            ->patch(route('sales.tandai-diproses', $this->whatsappOrder->sale_id))
            ->assertSessionHas('success');
    }

    /**
     * @return array<string, mixed>
     */
    private function dashboardData(): array
    {
        $response = $this->actingAs($this->pemilik)->get(route('dashboard'))->assertOk();

        return [
            'penjualan' => (float) $response->viewData('totalPenjualanBulanIni'),
            'grafik' => (float) collect($response->viewData('grafikPenjualan'))->last()['total'],
            'transaksi' => $response->viewData('transaksiTerakhir')->pluck('sale_id')->all(),
            'piutang' => (float) $response->viewData('totalPiutang'),
            'jatuhTempo' => $response->viewData('piutangJatuhTempo')->pluck('receivable_id')->all(),
        ];
    }

    public function test_dashboard_ignores_unprocessed_order_until_it_is_processed(): void
    {
        $before = $this->dashboardData();

        $this->assertEquals(100000, $before['penjualan']);
        $this->assertEquals(100000, $before['grafik']);
        $this->assertSame([$this->adminSale->sale_id], $before['transaksi']);
        $this->assertEquals(60000, $before['piutang']);
        $this->assertSame([$this->adminReceivable->receivable_id], $before['jatuhTempo']);

        $this->proses();
        $after = $this->dashboardData();

        $this->assertEquals(559000, $after['penjualan']);
        $this->assertEquals(559000, $after['grafik']);
        $this->assertSame([$this->whatsappOrder->sale_id, $this->adminSale->sale_id], $after['transaksi']);
        $this->assertEquals(519000, $after['piutang']);
        $this->assertSame([$this->whatsappReceivable->receivable_id, $this->adminReceivable->receivable_id], $after['jatuhTempo']);
    }

    public function test_dashboard_still_shows_unprocessed_order_in_pesanan_baru(): void
    {
        $response = $this->actingAs($this->pemilik)->get(route('dashboard'))->assertOk();

        $this->assertSame([$this->whatsappOrder->sale_id], $response->viewData('pesananBaru')->pluck('sale_id')->all());
    }

    public function test_sales_report_ignores_unprocessed_order_until_it_is_processed(): void
    {
        $walkIn = Sale::create([
            'user_id' => $this->pemilik->id, 'sale_date' => '2026-12-03', 'payment_method' => 'Cash',
            'payment_status' => 'Lunas', 'total_amount' => 25000, 'is_new' => false,
        ]);
        Sale::create([
            'user_id' => $this->pemilik->id, 'sale_date' => '2026-12-03', 'payment_method' => 'Cash',
            'payment_status' => 'Belum Bayar', 'total_amount' => 7000, 'is_new' => true,
        ]);

        $report = fn () => $this->actingAs($this->pemilik)->get(route('laporan.penjualan'))->assertOk();

        $response = $report();
        $this->assertEqualsCanonicalizing([$this->adminSale->sale_id, $walkIn->sale_id], $response->viewData('sales')->pluck('sale_id')->all());
        $this->assertEquals(125000, (float) $response->viewData('total'));
        $this->assertEquals(0, (float) $response->viewData('labaTotal'), 'no detail lines on the processed sales');
        $this->assertEquals(100000, (float) $response->viewData('omsetPerCustomer')->firstWhere('id', $this->customer->id)->total_penjualan);
        $this->assertEquals(1, (int) $response->viewData('omsetPerCustomer')->firstWhere('id', $this->customer->id)->jumlah_transaksi);
        $this->assertEquals(25000, (float) $response->viewData('walkInTotal'));
        $this->assertEquals(1, (int) $response->viewData('walkInCount'));
        $response->assertDontSee('INV-'.str_pad((string) $this->whatsappOrder->sale_id, 3, '0', STR_PAD_LEFT));

        $this->proses();

        $response = $report();
        $this->assertEquals(584000, (float) $response->viewData('total'));
        $this->assertEquals(3, $response->viewData('sales')->count());
        $this->assertEquals(459000, (float) $response->viewData('labaTotal'), 'buy price 0: the whole subtotal is profit');
        $this->assertEquals(559000, (float) $response->viewData('omsetPerCustomer')->firstWhere('id', $this->customer->id)->total_penjualan);
        $this->assertEquals(2, (int) $response->viewData('omsetPerCustomer')->firstWhere('id', $this->customer->id)->jumlah_transaksi);
    }

    public function test_sales_report_pdf_ignores_unprocessed_order_until_it_is_processed(): void
    {
        $captured = null;
        View::composer('laporan.pdf.penjualan', function ($view) use (&$captured) {
            $captured = $view->getData();
        });

        $this->actingAs($this->pemilik)->get(route('laporan.penjualan.pdf'))->assertOk();
        $this->assertSame([$this->adminSale->sale_id], $captured['sales']->pluck('sale_id')->all());
        $this->assertEquals(100000, (float) $captured['total']);
        $this->assertEquals(100000, (float) $captured['omsetPerCustomer']->firstWhere('id', $this->customer->id)->total_penjualan);

        $this->proses();

        $this->actingAs($this->pemilik)->get(route('laporan.penjualan.pdf'))->assertOk();
        $this->assertEquals(559000, (float) $captured['total']);
        $this->assertEquals(559000, (float) $captured['omsetPerCustomer']->firstWhere('id', $this->customer->id)->total_penjualan);
    }

    public function test_sales_report_excel_ignores_unprocessed_order_until_it_is_processed(): void
    {
        Excel::fake();
        $filename = 'laporan-penjualan-2026-12-01-sd-2026-12-31.xlsx';

        $this->actingAs($this->pemilik)->get(route('laporan.penjualan.excel'));
        Excel::assertDownloaded($filename, fn (PenjualanExport $export) => $export->collection()->pluck('sale_id')->all() === [$this->adminSale->sale_id]);

        $this->proses();

        $this->actingAs($this->pemilik)->get(route('laporan.penjualan.excel'));
        Excel::assertDownloaded($filename, fn (PenjualanExport $export) => $export->collection()->pluck('sale_id')->all() === [$this->whatsappOrder->sale_id, $this->adminSale->sale_id]);
    }

    public function test_piutang_page_and_reports_hide_receivable_of_unprocessed_order(): void
    {
        $page = $this->actingAs($this->pemilik)->get(route('piutang.index'))->assertOk();
        $this->assertSame([$this->adminReceivable->receivable_id], $page->viewData('piutang')->pluck('receivable_id')->all());

        $report = $this->actingAs($this->pemilik)->get(route('laporan.piutang'))->assertOk();
        $this->assertSame([$this->adminReceivable->receivable_id], $report->viewData('piutang')->pluck('receivable_id')->all());
        $this->assertEquals(100000, (float) $report->viewData('totalPiutang'));
        $this->assertEquals(60000, (float) $report->viewData('totalSisa'));

        $captured = null;
        View::composer('laporan.pdf.piutang', function ($view) use (&$captured) {
            $captured = $view->getData();
        });
        $this->actingAs($this->pemilik)->get(route('laporan.piutang.pdf'))->assertOk();
        $this->assertSame([$this->adminReceivable->receivable_id], $captured['piutang']->pluck('receivable_id')->all());

        Excel::fake();
        $this->actingAs($this->pemilik)->get(route('laporan.piutang.excel'));
        Excel::assertDownloaded('laporan-piutang-2026-12-15.xlsx', fn (PiutangExport $export) => $export->collection()->pluck('receivable_id')->all() === [$this->adminReceivable->receivable_id]);

        $this->proses();

        $page = $this->actingAs($this->pemilik)->get(route('piutang.index'))->assertOk();
        $this->assertEqualsCanonicalizing([$this->adminReceivable->receivable_id, $this->whatsappReceivable->receivable_id], $page->viewData('piutang')->pluck('receivable_id')->all());
        $report = $this->actingAs($this->pemilik)->get(route('laporan.piutang'))->assertOk();
        $this->assertEquals(519000, (float) $report->viewData('totalSisa'));
        $this->actingAs($this->pemilik)->get(route('laporan.piutang.excel'));
        Excel::assertDownloaded('laporan-piutang-2026-12-15.xlsx', fn (PiutangExport $export) => $export->collection()->count() === 2);
    }

    public function test_piutang_cards_count_all_receivables_not_just_the_current_page(): void
    {
        // 11 more processed credit sales: 12 receivables in total, 10 per page.
        foreach (range(1, 11) as $i) {
            $sale = Sale::create([
                'customer_id' => $this->customer->id, 'user_id' => $this->pemilik->id, 'sale_date' => '2026-12-05',
                'payment_method' => 'Utang', 'payment_status' => $i <= 3 ? 'Lunas' : 'Belum Bayar', 'total_amount' => 10000, 'is_new' => false,
            ]);
            Receivable::create([
                'sale_id' => $sale->sale_id, 'customer_id' => $this->customer->id, 'due_date' => '2026-12-30',
                'amount' => 10000, 'paid_amount' => $i <= 3 ? 10000 : 2500, 'remaining_amount' => $i <= 3 ? 0 : 7500,
                'status' => $i <= 3 ? 'Paid' : 'Unpaid',
            ]);
        }

        $response = $this->actingAs($this->pemilik)->get(route('piutang.index'))->assertOk();
        $ringkasan = $response->viewData('ringkasan');

        $this->assertCount(10, $response->viewData('piutang'), 'the table is still paginated');
        // Total Piutang: amount of every receivable (unprocessed INV-034 excluded).
        $this->assertEquals(100000 + 11 * 10000, (float) $ringkasan->total_amount);
        $this->assertEquals(12, (int) $ringkasan->total_count);
        // Belum Lunas: what is still owed (remaining_amount) on unpaid ones.
        $this->assertEquals(60000 + 8 * 7500, (float) $ringkasan->unpaid_remaining);
        $this->assertEquals(9, (int) $ringkasan->unpaid_count);
        // Sudah Lunas: amount of paid-off receivables.
        $this->assertEquals(3 * 10000, (float) $ringkasan->paid_amount);
        $this->assertEquals(3, (int) $ringkasan->paid_count);

        $response->assertSee('Rp 210.000')->assertSee('Rp 120.000')->assertSee('Rp 30.000');
    }
}
