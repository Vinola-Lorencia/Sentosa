<?php

namespace App\Console\Commands;

use App\Http\Controllers\PengirimanController;
use App\Http\Controllers\PiutangController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\PurchaseOrderController;
use App\Http\Controllers\SaleController;
use App\Http\Controllers\TokoController;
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
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;

/**
 * Fills a complete set of test transactions (supplier → PO → pembelian →
 * penjualan → piutang → pengiriman → pesanan baru) on behalf of the owner
 * account, so the Pemilik can walk the whole flow on the live site. Every
 * created id is logged so --undo removes exactly that data and nothing else.
 *
 * Transactions go through the same controller methods the app's forms post
 * to (stock, unit conversion, receivables, statuses), inside one DB
 * transaction — a failure anywhere leaves nothing behind.
 */
class SeedOwnerFlow extends Command
{
    public const ADMIN_EMAIL = 'admin@tokosentosa.com';

    public const TIMEZONE = 'Asia/Jakarta';

    public const SUPPLIER_NAME = 'CV Maju Jaya';

    public const WHATSAPP_PHONE = 'whatsapp:+6280000000001';

    /**
     * New products, all starting at stock 0. dus_to_unit = sale units per
     * purchase unit (see PurchaseOrderController::saveDetails()).
     *
     * @var array<string, array{sale_unit: string, purchase_unit: string, dus_to_unit: int, default_buy_price: int, sale_price: int}>
     */
    public const PRODUCTS = [
        'Baskom Plastik 33' => ['sale_unit' => 'Buah', 'purchase_unit' => 'Dus', 'dus_to_unit' => 24, 'default_buy_price' => 4000, 'sale_price' => 7000],
        'Toples Kaca 12' => ['sale_unit' => 'Lusin', 'purchase_unit' => 'Karton', 'dus_to_unit' => 4, 'default_buy_price' => 60000, 'sale_price' => 90000],
        'Kursi Santai 07' => ['sale_unit' => 'Buah', 'purchase_unit' => 'Kodi', 'dus_to_unit' => 20, 'default_buy_price' => 45000, 'sale_price' => 65000],
    ];

    /**
     * @var array<string, array{phone: ?string, address: string}>
     */
    public const CUSTOMERS = [
        'Budi Santoso' => ['phone' => null, 'address' => 'Jl. Sei Batang Hari No. 12, Medan'],
        'Rina Wijaya' => ['phone' => null, 'address' => 'Jl. Gatot Subroto No. 45, Medan'],
        'Siti Rahmawati' => ['phone' => self::WHATSAPP_PHONE, 'address' => 'Jl. Brigjend Katamso No. 8, Medan'],
    ];

    private const ID_KEYS = ['products', 'suppliers', 'customers', 'purchase_orders', 'purchases', 'sales', 'receivables', 'receivable_payments', 'deliveries'];

    protected $signature = 'seed:owner-flow
                            {--dry-run : Hanya tampilkan rencana (default)}
                            {--apply : Buat data uji}
                            {--undo : Hapus data yang tercatat di log}
                            {--with-related : Saat --undo, ikut hapus data yang dibuat manual dari data uji (mis. Pembelian dari PO Pending)}';

    protected $description = 'Isi data transaksi uji alur Pemilik atas nama '.self::ADMIN_EMAIL.' (bisa dibersihkan dengan --undo)';

    public function handle(): int
    {
        if ($this->option('apply') && $this->option('undo')) {
            $this->error('Pilih salah satu: --apply atau --undo.');

            return self::FAILURE;
        }

        if ($this->option('undo')) {
            return $this->undo();
        }

        $admin = User::with('role')->where('email', self::ADMIN_EMAIL)->first();
        if (! $admin) {
            $this->error('User '.self::ADMIN_EMAIL.' tidak ditemukan. Tidak ada data yang dibuat.');

            return self::FAILURE;
        }
        if ($admin->role?->role_name !== 'Pemilik') {
            $this->error('User '.self::ADMIN_EMAIL.' bukan Pemilik (role: '.($admin->role?->role_name ?? '-').'). Tidak ada data yang dibuat.');

            return self::FAILURE;
        }

        return $this->option('apply') ? $this->apply($admin) : $this->dryRun($admin);
    }

    private function dryRun(User $admin): int
    {
        $this->info('[DRY RUN] Tidak ada yang ditulis.');

        if ($log = $this->readLog()) {
            $this->line("Data uji sudah dibuat pada {$log['applied_at']}. --apply tidak akan membuat ulang.");
            $this->printSummary($log);

            return self::SUCCESS;
        }

        $this->line("Pelaku   : {$admin->name} <{$admin->email}>");
        $this->line('Tanggal  : '.$this->today().' (WIB)');
        $this->line('Supplier : '.self::SUPPLIER_NAME);
        $this->line('Produk   : '.implode(', ', array_keys(self::PRODUCTS)).' (stok awal 0)');
        $this->line('Pelanggan: '.implode(', ', array_keys(self::CUSTOMERS)));
        $this->line('Rencana  : PO Ordered → Pembelian (PO jadi Completed), PO Pending, penjualan Lunas,');
        $this->line('           penjualan Belum Bayar + piutang + bayar sebagian, pengiriman,');
        $this->line('           pesanan toko online baru, pesanan WhatsApp baru.');

        foreach ($this->blockers($admin) as $blocker) {
            $this->warn("Tidak bisa --apply: {$blocker}");
        }

        return self::SUCCESS;
    }

    private function apply(User $admin): int
    {
        if ($log = $this->readLog()) {
            $this->info("Data uji sudah dibuat pada {$log['applied_at']}. Tidak ada yang dibuat ulang.");
            $this->printSummary($log);

            return self::SUCCESS;
        }

        if ($blockers = $this->blockers($admin)) {
            foreach ($blockers as $blocker) {
                $this->error($blocker);
            }

            return self::FAILURE;
        }

        try {
            $log = DB::transaction(function () use ($admin) {
                $log = $this->createFlow($admin);
                // Written last, still inside the transaction: if the file
                // cannot be written, every row above is rolled back.
                $this->writeLog($log);

                return $log;
            });
        } catch (Throwable $e) {
            File::delete($this->logPath());
            $this->error('Gagal, tidak ada data yang disimpan: '.$e->getMessage());

            return self::FAILURE;
        } finally {
            Auth::forgetUser();
        }

        $this->info('Data uji berhasil dibuat.');
        $this->printSummary($log);

        return self::SUCCESS;
    }

    /**
     * Reasons --apply must not run; empty when it is safe.
     *
     * @return list<string>
     */
    private function blockers(User $admin): array
    {
        $blockers = [];

        // TokoController::prosesCheckout() dates the order with the UTC date,
        // which is still yesterday between 00:00 and 06:59 WIB.
        if (now()->toDateString() !== $this->today()) {
            $blockers[] = 'Jalankan antara pukul 07:00–23:59 WIB: sebelum itu pesanan toko online akan bertanggal kemarin.';
        }

        foreach (array_keys(self::PRODUCTS) as $name) {
            if (Product::whereRaw('LOWER(product_name) = ?', [strtolower($name)])->exists()) {
                $blockers[] = "Produk \"{$name}\" sudah ada di database.";
            }
        }

        if (Supplier::whereRaw('LOWER(supplier_name) = ?', [strtolower(self::SUPPLIER_NAME)])->exists()) {
            $blockers[] = 'Supplier "'.self::SUPPLIER_NAME.'" sudah ada di database.';
        }

        foreach (self::CUSTOMERS as $name => $customer) {
            $exists = Customer::whereRaw('LOWER(customer_name) = ?', [strtolower($name)])
                ->when($customer['phone'], fn ($q) => $q->orWhere('phone', $customer['phone']))
                ->exists();
            if ($exists) {
                $blockers[] = "Pelanggan \"{$name}\" sudah ada di database.";
            }
        }

        // prosesCheckout() checks out (and clears) the acting user's whole cart.
        if (CartItem::where('user_id', $admin->id)->exists()) {
            $blockers[] = 'Keranjang toko online milik '.self::ADMIN_EMAIL.' tidak kosong.';
        }

        return $blockers;
    }

    /**
     * @return array<string, mixed>
     */
    private function createFlow(User $admin): array
    {
        $today = $this->today();
        $ids = array_fill_keys(self::ID_KEYS, []);

        Auth::setUser($admin);

        // 1. Master data — products through the model (the product form
        //    requires a Supabase photo upload), stock starts at 0.
        $products = [];
        foreach (self::PRODUCTS as $name => $attributes) {
            $products[$name] = Product::create($attributes + [
                'product_name' => $name, 'default_buy_discount' => 0, 'stock' => 0, 'created_by' => $admin->id,
            ]);
            $ids['products'][] = $products[$name]->id;
        }
        $baskom = $products['Baskom Plastik 33'];
        $toples = $products['Toples Kaca 12'];
        $kursi = $products['Kursi Santai 07'];

        $supplier = Supplier::create(['supplier_name' => self::SUPPLIER_NAME, 'address' => 'Jl. Industri No. 3, Medan']);
        $ids['suppliers'][] = $supplier->id;

        $customers = [];
        foreach (self::CUSTOMERS as $name => $customer) {
            $customers[$name] = Customer::create(['customer_name' => $name] + $customer);
            $ids['customers'][] = $customers[$name]->id;
        }
        $stockBefore = collect($products)->mapWithKeys(fn (Product $p) => [$p->product_name => (float) $p->stock])->all();

        // 2. PO Ordered → Pembelian (stok bertambah, PO Completed); PO Pending dibiarkan.
        $orderedPo = $this->createPurchaseOrder($supplier, 'Ordered', $today, [
            [$baskom, 2, 4000, 0],   // 2 Dus   = 48 Buah
            [$toples, 3, 60000, 5],  // 3 Karton = 12 Lusin
            [$kursi, 1, 45000, 0],   // 1 Kodi  = 20 Buah
        ]);
        $ids['purchase_orders'][] = $orderedPo->po_id;

        // Same fields the Pembelian form fills from PurchaseOrderController::getItems().
        $items = $orderedPo->details;
        $this->post(PurchaseController::class, 'store', [
            'po_id' => $orderedPo->po_id, 'purchase_date' => $today, 'notes' => null,
            'product_id' => $items->pluck('product_id')->all(), 'quantity' => $items->pluck('quantity')->all(),
            'unit' => $items->pluck('unit')->all(), 'price' => $items->pluck('price')->all(), 'discount' => $items->pluck('discount')->all(),
        ]);
        $ids['purchases'][] = Purchase::where('po_id', $orderedPo->po_id)->sole()->purchase_id;

        $pendingPo = $this->createPurchaseOrder($supplier, 'Pending', $today, [
            [$baskom, 1, 4000, 0],
            [$kursi, 2, 45000, 0],
        ]);
        $ids['purchase_orders'][] = $pendingPo->po_id;

        // 3. Penjualan langsung: Lunas, lalu Belum Bayar + piutang + bayar sebagian.
        $budi = $customers['Budi Santoso'];
        $lunas = $this->createSale($budi, $today, 'Cash', 'Lunas', null, [
            [$baskom, 10, 'Buah', 7000],
            [$toples, 1, 'Lusin', 90000],
        ]);
        $ids['sales'][] = $lunas->sale_id;

        $utang = $this->createSale($budi, $today, 'Utang', 'Belum Bayar', now(self::TIMEZONE)->addDays(14)->toDateString(), [
            [$kursi, 4, 'Buah', 65000],
            [$toples, 6, 'Buah', 8000], // harga per Buah dari Rp90.000/Lusin, dibulatkan ke atas
        ]);
        $ids['sales'][] = $utang->sale_id;

        $receivable = Receivable::where('sale_id', $utang->sale_id)->sole();
        $ids['receivables'][] = $receivable->receivable_id;

        $this->post(PiutangController::class, 'bayar', ['amount' => 100000, 'payment_date' => $today, 'notes' => 'Bayar sebagian'], [(string) $receivable->receivable_id]);
        $ids['receivable_payments'][] = ReceivablePayment::where('receivable_id', $receivable->receivable_id)->sole()->payment_id;

        // 4. Pengiriman (surat jalan) dari penjualan Belum Bayar.
        $this->post(PengirimanController::class, 'store', [
            'sale_id' => $utang->sale_id, 'delivery_date' => $today, 'type' => 'Dikirim', 'status' => 'Pending',
            'recipient_name' => $budi->customer_name, 'recipient_phone' => null, 'address' => $budi->address,
            'expedition' => 'Kurir Toko', 'shipping_cost' => 0, 'colly' => 2, 'notes' => null,
        ]);
        $ids['deliveries'][] = Delivery::where('sale_id', $utang->sale_id)->sole()->delivery_id;

        // 5a. Pesanan toko online lewat keranjang + checkout. prosesCheckout()
        //     links the customer by the acting user's NAME, so the owner acts
        //     under the buyer's name in memory only (never saved).
        $rina = $customers['Rina Wijaya'];
        $buyer = clone $admin;
        $buyer->name = $rina->customer_name;
        Auth::setUser($buyer);
        $this->post(TokoController::class, 'tambahKeranjang', ['product_id' => $baskom->id, 'quantity' => 6, 'unit' => 'Buah']);
        $this->post(TokoController::class, 'prosesCheckout', [
            'nama' => $rina->customer_name, 'alamat' => $rina->address, 'catatan' => null, 'payment_method' => 'Transfer',
        ]);
        Auth::setUser($admin);
        $ids['sales'][] = Sale::where('customer_id', $rina->id)->sole()->sale_id;

        // 5b. Pesanan WhatsApp — same rows WhatsAppController::createOrder()
        //     writes (no stock change until "Proses"), but on behalf of the
        //     owner and dated by WIB.
        $siti = $customers['Siti Rahmawati'];
        $waLines = [[$kursi, 2, 'Buah', 65000], [$toples, 1, 'Lusin', 90000]];
        $waSale = Sale::create([
            'customer_id' => $siti->id, 'user_id' => $admin->id, 'sale_date' => $today,
            'payment_method' => 'Bayar di Toko', 'payment_status' => 'Belum Bayar',
            'total_amount' => collect($waLines)->sum(fn ($l) => $l[1] * $l[3]),
            'is_new' => true, 'notes' => 'Pesanan via WhatsApp ('.self::WHATSAPP_PHONE.')',
        ]);
        foreach ($waLines as [$product, $qty, $unit, $price]) {
            SaleDetail::create([
                'sale_id' => $waSale->sale_id, 'product_id' => $product->id, 'quantity' => $qty,
                'unit' => $unit, 'price' => $price, 'discount' => 0, 'subtotal' => $qty * $price,
            ]);
        }
        $ids['sales'][] = $waSale->sale_id;

        return [
            'applied_at' => now(self::TIMEZONE)->toDateTimeString().' WIB',
            'user' => ['id' => $admin->id, 'email' => $admin->email, 'name' => $admin->name],
            'ids' => $ids,
            'stock' => collect($products)->mapWithKeys(fn (Product $p) => [$p->product_name => [
                'awal' => $stockBefore[$p->product_name], 'akhir' => (float) $p->fresh()->stock, 'sale_unit' => $p->sale_unit,
            ]])->all(),
            'purchase_orders' => ['ordered' => $orderedPo->po_id, 'pending' => $pendingPo->po_id],
            'sales' => [
                'lunas' => $lunas->sale_id, 'belum_bayar' => $utang->sale_id,
                'toko_online' => $ids['sales'][2], 'whatsapp' => $waSale->sale_id,
            ],
        ];
    }

    /**
     * @param  list<array{Product, float|int, float|int, float|int}>  $lines  [product, purchase_qty, price, discount]
     */
    private function createPurchaseOrder(Supplier $supplier, string $status, string $date, array $lines): PurchaseOrder
    {
        $existing = PurchaseOrder::where('supplier_id', $supplier->id)->pluck('po_id');

        $this->post(PurchaseOrderController::class, 'store', [
            'supplier_id' => $supplier->id, 'po_date' => $date, 'status' => $status, 'notes' => null,
            'product_id' => array_map(fn ($l) => $l[0]->id, $lines),
            'purchase_qty' => array_column($lines, 1), 'price' => array_column($lines, 2), 'discount' => array_column($lines, 3),
        ]);

        return PurchaseOrder::with('details')->where('supplier_id', $supplier->id)->whereNotIn('po_id', $existing)->sole();
    }

    /**
     * @param  list<array{Product, float|int, string, float|int}>  $lines  [product, qty, unit, price]
     */
    private function createSale(Customer $customer, string $date, string $method, string $status, ?string $dueDate, array $lines): Sale
    {
        $existing = Sale::where('customer_id', $customer->id)->pluck('sale_id');

        $this->post(SaleController::class, 'store', [
            'customer_id' => $customer->id, 'sale_date' => $date, 'payment_method' => $method,
            'payment_status' => $status, 'due_date' => $dueDate, 'notes' => null,
            'product_id' => array_map(fn ($l) => $l[0]->id, $lines), 'quantity' => array_column($lines, 1),
            'unit' => array_column($lines, 2), 'price' => array_column($lines, 3), 'discount' => array_fill(0, count($lines), 0),
        ]);

        return Sale::where('customer_id', $customer->id)->whereNotIn('sale_id', $existing)->sole();
    }

    /**
     * Calls a controller action the way its form would. Controllers report
     * failures by redirecting with an "error" flash or validation errors
     * instead of throwing, so those are turned into an exception here to
     * roll the whole transaction back.
     *
     * @param  class-string  $controller
     * @param  array<string, mixed>  $data
     * @param  list<string>  $arguments
     */
    private function post(string $controller, string $method, array $data, array $arguments = []): void
    {
        session()->forget(['error', 'errors']);

        $request = Request::create('/', 'POST', $data);
        $request->setUserResolver(fn () => Auth::user());
        $request->setLaravelSession(session()->driver());
        app()->instance('request', $request);

        app($controller)->{$method}($request, ...$arguments);

        if ($error = session('error')) {
            throw new RuntimeException($error);
        }
        if ($errors = session('errors')) {
            throw new RuntimeException(implode(' ', $errors->all()));
        }
    }

    private function undo(): int
    {
        $log = $this->readLog();
        if (! $log) {
            $this->info('Tidak ada catatan data uji (storage/app/owner-flow-seed-log.json). Tidak ada yang dihapus.');

            return self::SUCCESS;
        }

        $ids = $log['ids'];
        $related = $this->relatedRows($ids);

        if ($related['rows'] !== [] && ! $this->option('with-related')) {
            $this->error('Ada data lain yang dibuat dari data uji (tidak tercatat di log):');
            foreach ($related['rows'] as $row) {
                $this->line("  - {$row}");
            }
            $this->line('Hapus data itu dulu, atau jalankan ulang dengan --undo --with-related.');

            return self::FAILURE;
        }

        if ($related['touches_other_products']) {
            $this->error('Data terkait juga memuat produk toko asli; hapus manual lewat aplikasi agar stoknya ikut dikembalikan:');
            foreach ($related['rows'] as $row) {
                $this->line("  - {$row}");
            }

            return self::FAILURE;
        }

        $saleIds = array_merge($ids['sales'], $related['sales']);
        $purchaseIds = array_merge($ids['purchases'], $related['purchases']);

        DB::transaction(function () use ($ids, $related, $saleIds, $purchaseIds) {
            ReceivablePayment::whereIn('payment_id', array_merge($ids['receivable_payments'], $related['payments']))->delete();
            ReceivablePayment::whereIn('receivable_id', $ids['receivables'])->delete();
            Receivable::whereIn('receivable_id', array_merge($ids['receivables'], $related['receivables']))->delete();
            Delivery::whereIn('delivery_id', array_merge($ids['deliveries'], $related['deliveries']))->delete();
            SaleDetail::whereIn('sale_id', $saleIds)->delete();
            Sale::whereIn('sale_id', $saleIds)->delete();
            PurchaseDetail::whereIn('purchase_id', $purchaseIds)->delete();
            Purchase::whereIn('purchase_id', $purchaseIds)->delete();
            PurchaseOrderDetail::whereIn('po_id', array_merge($ids['purchase_orders'], $related['purchase_orders']))->delete();
            PurchaseOrder::whereIn('po_id', array_merge($ids['purchase_orders'], $related['purchase_orders']))->delete();
            CartItem::whereIn('product_id', $ids['products'])->delete();
            // Deleting the new products also takes away the stock they were
            // given — no existing product's stock was ever touched.
            Product::whereIn('id', $ids['products'])->delete();
            Customer::whereIn('id', $ids['customers'])->delete();
            Supplier::whereIn('id', $ids['suppliers'])->delete();
        });

        File::delete($this->logPath());

        $this->info('Data uji dihapus: '.count($ids['products']).' produk, '.count($saleIds).' penjualan, '
            .count($purchaseIds).' pembelian, '.count($ids['purchase_orders']).' PO, '.count($ids['customers']).' pelanggan, '
            .count($ids['suppliers']).' supplier.');

        return self::SUCCESS;
    }

    /**
     * Rows NOT in the log that point at logged rows — e.g. a Pembelian the
     * owner made from the Pending PO, or a payment added to the test piutang.
     *
     * @param  array<string, list<int>>  $ids
     * @return array{rows: list<string>, touches_other_products: bool, sales: list<int>, purchases: list<int>, purchase_orders: list<int>, receivables: list<int>, payments: list<int>, deliveries: list<int>}
     */
    private function relatedRows(array $ids): array
    {
        $sales = Sale::whereNotIn('sale_id', $ids['sales'])
            ->where(fn ($q) => $q->whereIn('customer_id', $ids['customers'])
                ->orWhereIn('sale_id', SaleDetail::whereIn('product_id', $ids['products'])->select('sale_id')))
            ->pluck('sale_id')->all();
        $purchaseOrders = PurchaseOrder::whereNotIn('po_id', $ids['purchase_orders'])
            ->where(fn ($q) => $q->whereIn('supplier_id', $ids['suppliers'])
                ->orWhereIn('po_id', PurchaseOrderDetail::whereIn('product_id', $ids['products'])->select('po_id')))
            ->pluck('po_id')->all();
        $purchases = Purchase::whereNotIn('purchase_id', $ids['purchases'])
            ->where(fn ($q) => $q->whereIn('supplier_id', $ids['suppliers'])->orWhereIn('po_id', $ids['purchase_orders'])
                ->orWhereIn('purchase_id', PurchaseDetail::whereIn('product_id', $ids['products'])->select('purchase_id')))
            ->pluck('purchase_id')->all();
        $allSales = array_merge($ids['sales'], $sales);
        $receivables = Receivable::whereIn('sale_id', $allSales)->whereNotIn('receivable_id', $ids['receivables'])->pluck('receivable_id')->all();
        $payments = ReceivablePayment::whereIn('receivable_id', array_merge($ids['receivables'], $receivables))
            ->whereNotIn('payment_id', $ids['receivable_payments'])->pluck('payment_id')->all();
        $deliveries = Delivery::whereIn('sale_id', $allSales)->whereNotIn('delivery_id', $ids['deliveries'])->pluck('delivery_id')->all();
        $carts = CartItem::whereIn('product_id', $ids['products'])->count();

        $touchesOtherProducts = SaleDetail::whereIn('sale_id', $sales)->whereNotIn('product_id', $ids['products'])->exists()
            || PurchaseDetail::whereIn('purchase_id', $purchases)->whereNotIn('product_id', $ids['products'])->exists()
            || PurchaseOrderDetail::whereIn('po_id', $purchaseOrders)->whereNotIn('product_id', $ids['products'])->exists();

        $rows = array_merge(
            array_map(fn ($id) => 'Penjualan INV-'.str_pad((string) $id, 3, '0', STR_PAD_LEFT), $sales),
            array_map(fn ($id) => "Pembelian #{$id}", $purchases),
            array_map(fn ($id) => 'PO-'.str_pad((string) $id, 3, '0', STR_PAD_LEFT), $purchaseOrders),
            array_map(fn ($id) => "Piutang #{$id}", $receivables),
            array_map(fn ($id) => "Pembayaran piutang #{$id}", $payments),
            array_map(fn ($id) => "Pengiriman #{$id}", $deliveries),
            $carts ? ["{$carts} baris keranjang toko online"] : [],
        );

        return [
            'rows' => $rows, 'touches_other_products' => $touchesOtherProducts,
            'sales' => $sales, 'purchases' => $purchases, 'purchase_orders' => $purchaseOrders,
            'receivables' => $receivables, 'payments' => $payments, 'deliveries' => $deliveries,
        ];
    }

    /**
     * @param  array<string, mixed>  $log
     */
    private function printSummary(array $log): void
    {
        $po = fn (int $id) => 'PO-'.str_pad((string) $id, 3, '0', STR_PAD_LEFT);
        $inv = fn (int $id) => 'INV-'.str_pad((string) $id, 3, '0', STR_PAD_LEFT);

        $this->newLine();
        $this->line("Pelaku       : {$log['user']['name']} <{$log['user']['email']}> (id {$log['user']['id']})");
        $this->line('PO           : '.$po($log['purchase_orders']['ordered']).' (Completed, sudah jadi pembelian), '
            .$po($log['purchase_orders']['pending']).' (Pending)');
        $this->line('Invoice      : '.$inv($log['sales']['lunas']).' Lunas, '.$inv($log['sales']['belum_bayar']).' Belum Bayar + piutang + pengiriman,');
        $this->line('               '.$inv($log['sales']['toko_online']).' toko online (baru), '.$inv($log['sales']['whatsapp']).' WhatsApp (baru)');

        $this->table(['Produk baru', 'Stok awal (Buah)', 'Stok akhir (Buah)'], collect($log['stock'])
            ->map(fn ($s, $name) => [$name, $s['awal'], $s['akhir']])->values()->all());

        $this->line('Masih bisa dicoba Pemilik secara manual:');
        $this->line('  - Dashboard → Pesanan Baru → tekan "Proses" pada '.$inv($log['sales']['toko_online']).' dan '.$inv($log['sales']['whatsapp']).'.');
        $this->line('  - Pembelian → Tambah → pilih '.$po($log['purchase_orders']['pending']).' (Pending).');
        $this->line('  - Piutang '.$inv($log['sales']['belum_bayar']).' → catat pelunasan sisa tagihan.');
        $this->line('  - Pengiriman '.$inv($log['sales']['belum_bayar']).' → cetak surat jalan, ubah status ke Dikirim.');
        $this->line('Bersihkan dengan: php artisan seed:owner-flow --undo');
    }

    private function today(): string
    {
        return now(self::TIMEZONE)->toDateString();
    }

    private function logPath(): string
    {
        return storage_path('app/owner-flow-seed-log.json');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readLog(): ?array
    {
        if (! is_file($this->logPath())) {
            return null;
        }

        return json_decode((string) file_get_contents($this->logPath()), true) ?: null;
    }

    /**
     * @param  array<string, mixed>  $log
     */
    private function writeLog(array $log): void
    {
        File::ensureDirectoryExists(dirname($this->logPath()));

        if (File::put($this->logPath(), json_encode($log, JSON_PRETTY_PRINT)) === false) {
            throw new RuntimeException('Log tidak bisa ditulis: '.$this->logPath());
        }
    }
}
