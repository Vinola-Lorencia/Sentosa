<?php

namespace Tests\Feature;

use App\Http\Controllers\WhatsAppController;
use App\Models\Product;
use App\Models\WhatsAppSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Resources\Chat;
use OpenAI\Responses\Chat\CreateResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * After a stock refusal ("stok X hanya 1 Lusin … Mau pesan 1 Lusin saja?"),
 * the next message accepting the offer — even with typos in the product
 * names — orders the refused products instead of starting a new order.
 */
class WhatsAppRefusedOfferTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = 'whatsapp:+6281234567890';

    private Product $basi;

    private Product $baskom;

    private Product $ember;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.fonnte.token' => 'test-fonnte-token', 'services.whatsapp.webhook_secret' => 'test-webhook-secret']);

        putenv('WHATSAPP_PROVIDER=fonnte');
        $_ENV['WHATSAPP_PROVIDER'] = 'fonnte';
        $_SERVER['WHATSAPP_PROVIDER'] = 'fonnte';

        Http::fake(['api.fonnte.com/*' => Http::response(['status' => true, 'detail' => 'success'], 200)]);

        // Same shape as the production conversation: stok 1 Lusin + 2 buah and 1 Lusin.
        $this->basi = $this->product('BASI TUTUP BULAT 666', 14);
        $this->baskom = $this->product('BASKOM 123', 12);
        $this->product('BASKOM 456', 120);
        $this->product('BASKOM 789', 120);
        $this->ember = $this->product('EMBER 10L', 240);
    }

    protected function tearDown(): void
    {
        putenv('WHATSAPP_PROVIDER');
        unset($_ENV['WHATSAPP_PROVIDER'], $_SERVER['WHATSAPP_PROVIDER']);

        parent::tearDown();
    }

    private function product(string $name, float $stock): Product
    {
        return Product::create([
            'product_name' => $name, 'sale_price' => 60000, 'sale_unit' => 'Lusin',
            'purchase_unit' => 'Dus', 'dus_to_unit' => 1, 'stock' => $stock,
            'default_buy_price' => 0, 'default_buy_discount' => 0,
        ]);
    }

    private function send(string $message): string
    {
        $this->postJson('/webhook/whatsapp?key=test-webhook-secret', [
            'device' => '6281111111111', 'sender' => '6281234567890',
            'message' => $message, 'text' => 'non-button message',
        ])->assertOk();

        return (string) collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn (HttpRequest $r) => $r->url() === 'https://api.fonnte.com/send')
            ->map(fn (HttpRequest $r) => (string) $r['message'])
            ->last();
    }

    /**
     * @param  list<array{item: string, qty: float|int, unit: string}>  $items
     */
    private function bulkIntent(array $items): CreateResponse
    {
        return CreateResponse::fake(['choices' => [['message' => [
            'content' => json_encode(['mode' => 'bulk', 'keywords' => [], 'bulk_items' => $items]),
        ]]]]);
    }

    private function currentSession(): WhatsAppSession
    {
        return WhatsAppSession::where('phone_number', self::PHONE)->firstOrFail();
    }

    /**
     * @return array{qty: float, unit: string}|null
     */
    private function cartLine(Product $product): ?array
    {
        $line = collect($this->currentSession()->cart ?? [])->firstWhere('product_id', $product->id);

        return $line ? ['qty' => (float) $line['qty'], 'unit' => $line['unit']] : null;
    }

    /**
     * Step 1 of the production conversation: EMBER added, BASI and BASKOM 123
     * refused for lack of stock.
     */
    private function orderWithTwoRefusals(): void
    {
        OpenAI::fake([$this->bulkIntent([
            ['item' => 'ember 10l', 'qty' => 1, 'unit' => 'lusin'],
            ['item' => 'basi tutup bulat 666', 'qty' => 2, 'unit' => 'lusin'],
            ['item' => 'baskom 123', 'qty' => 2, 'unit' => 'lusin'],
        ])]);

        $reply = $this->send('ember 10l 1 lusin, basi tutup bulat 666 2 lusin, baskom 123 2 lusin');

        $this->assertStringContainsString('stok *BASI TUTUP BULAT 666* hanya', $reply);
        $this->assertStringContainsString('stok *BASKOM 123* hanya 1 Lusin', $reply);
        $this->assertNull($this->cartLine($this->basi));
        $this->assertNull($this->cartLine($this->baskom));
    }

    // ─── Menerima tawaran ─────────────────────────────────────────────────

    public function test_production_reply_with_typo_names_orders_both_refused_products(): void
    {
        $this->orderWithTwoRefusals();
        OpenAI::fake([]);

        $reply = $this->send('ya bsi rurup dan baskom 666 1 lusin aj');

        $this->assertSame(['qty' => 1.0, 'unit' => 'Lusin'], $this->cartLine($this->basi));
        $this->assertSame(['qty' => 1.0, 'unit' => 'Lusin'], $this->cartLine($this->baskom));
        $this->assertSame(['qty' => 1.0, 'unit' => 'Lusin'], $this->cartLine($this->ember));
        $this->assertStringContainsString('✅ BASI TUTUP BULAT 666 × 1 Lusin', $reply);
        $this->assertStringContainsString('✅ BASKOM 123 × 1 Lusin', $reply);
        $this->assertStringNotContainsString('tidak ditemukan', $reply);
        $this->assertNull($this->currentSession()->pending_clarification);
        OpenAI::assertNothingSent();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function acceptingReplies(): array
    {
        return [
            'ya 1 lusin aj' => ['ya 1 lusin aj'],
            '1 lusin' => ['1 lusin'],
            'boleh 1 lsn' => ['boleh 1 lsn'],
            'ya saja' => ['ya'],
            'oke kak' => ['oke kak'],
        ];
    }

    #[DataProvider('acceptingReplies')]
    public function test_accepting_reply_orders_every_refused_product(string $message): void
    {
        $this->orderWithTwoRefusals();
        OpenAI::fake([]);

        $this->send($message);

        $this->assertSame(['qty' => 1.0, 'unit' => 'Lusin'], $this->cartLine($this->basi));
        $this->assertSame(['qty' => 1.0, 'unit' => 'Lusin'], $this->cartLine($this->baskom));
        OpenAI::assertNothingSent();
    }

    public function test_reply_naming_only_one_refused_product_orders_just_that_one(): void
    {
        $this->orderWithTwoRefusals();
        OpenAI::fake([]);

        $this->send('ya baskom 1 lusin');

        $this->assertSame(['qty' => 1.0, 'unit' => 'Lusin'], $this->cartLine($this->baskom));
        $this->assertNull($this->cartLine($this->basi));
    }

    public function test_quantity_above_stock_is_still_refused_and_offered_again(): void
    {
        $this->orderWithTwoRefusals();
        OpenAI::fake([]);

        $reply = $this->send('ya 2 lusin');

        $this->assertNull($this->cartLine($this->basi));
        $this->assertNull($this->cartLine($this->baskom));
        $this->assertStringContainsString('stok *BASKOM 123* hanya 1 Lusin, jadi 2 Lusin belum bisa ditambahkan', $reply);

        // The new refusal is a fresh offer: accepting it now works.
        $this->send('1 lusin');

        $this->assertSame(['qty' => 1.0, 'unit' => 'Lusin'], $this->cartLine($this->basi));
        $this->assertSame(['qty' => 1.0, 'unit' => 'Lusin'], $this->cartLine($this->baskom));
        OpenAI::assertNothingSent();
    }

    public function test_quantity_within_stock_is_kept(): void
    {
        $this->orderWithTwoRefusals();
        OpenAI::fake([]);

        $this->send('ya 6 buah');

        $this->assertSame(['qty' => 0.5, 'unit' => 'Lusin'], $this->cartLine($this->basi));
        $this->assertSame(['qty' => 0.5, 'unit' => 'Lusin'], $this->cartLine($this->baskom));
    }

    // ─── Nama tidak cocok: konfirmasi, bukan menebak ──────────────────────

    public function test_unmatched_name_asks_for_confirmation_then_ya_orders(): void
    {
        $this->orderWithTwoRefusals();
        OpenAI::fake([]);

        $reply = $this->send('ya panci 1 lusin');

        $this->assertStringContainsString('saya belum yakin produk yang dimaksud', $reply);
        $this->assertStringContainsString('• *BASI TUTUP BULAT 666* × 1 Lusin', $reply);
        $this->assertStringContainsString('• *BASKOM 123* × 1 Lusin', $reply);
        $this->assertNull($this->cartLine($this->basi));
        $this->assertNull($this->cartLine($this->baskom));

        $this->send('ya');

        $this->assertSame(['qty' => 1.0, 'unit' => 'Lusin'], $this->cartLine($this->basi));
        $this->assertSame(['qty' => 1.0, 'unit' => 'Lusin'], $this->cartLine($this->baskom));
        OpenAI::assertNothingSent();
    }

    public function test_partly_matching_name_asks_for_confirmation(): void
    {
        $this->orderWithTwoRefusals();
        OpenAI::fake([]);

        $reply = $this->send('ya basi 1 lusin sama gayung');

        $this->assertStringContainsString('saya belum yakin produk yang dimaksud', $reply);
        $this->assertNull($this->cartLine($this->basi));
    }

    // ─── Bukan jawaban tawaran: alur biasa ────────────────────────────────

    public function test_new_order_for_another_product_goes_through_the_normal_flow(): void
    {
        $this->orderWithTwoRefusals();
        OpenAI::fake([$this->bulkIntent([['item' => 'ember 10l', 'qty' => 5, 'unit' => 'lusin']])]);

        $this->send('ember 10l 5 lusin');

        $this->assertSame(['qty' => 5.0, 'unit' => 'Lusin'], $this->cartLine($this->ember));
        $this->assertNull($this->cartLine($this->basi));
        $this->assertNull($this->cartLine($this->baskom));
        OpenAI::assertSent(Chat::class, 1);
    }

    public function test_refused_product_named_without_approval_word_goes_through_the_normal_flow(): void
    {
        $this->orderWithTwoRefusals();
        OpenAI::fake([$this->bulkIntent([['item' => 'baskom 123', 'qty' => 1, 'unit' => 'lusin']])]);

        $this->send('baskom 123 1 lusin');

        $this->assertSame(['qty' => 1.0, 'unit' => 'Lusin'], $this->cartLine($this->baskom));
        OpenAI::assertSent(Chat::class, 1);
    }

    public function test_declining_reply_is_left_to_the_normal_flow(): void
    {
        $this->orderWithTwoRefusals();
        OpenAI::fake([CreateResponse::fake(['choices' => [['message' => [
            'content' => json_encode(['mode' => 'cancel', 'keywords' => [], 'bulk_items' => []]),
        ]]]])]);

        $reply = $this->send('ga jadi 1 lusin');

        // Not an acceptance: the refused products stay out of the cart. "ga
        // jadi" without a product no longer empties the cart — it asks
        // whether to cancel everything or one item (WhatsAppCartRemovalTest).
        $this->assertStringStartsWith(WhatsAppController::UNDECIDED_CANCEL_REPLY, $reply);
        $this->assertNull($this->cartLine($this->basi));
        $this->assertNull($this->cartLine($this->baskom));
        $this->assertSame(['qty' => 1.0, 'unit' => 'Lusin'], $this->cartLine($this->ember));
        OpenAI::assertSent(Chat::class, 0);
    }

    public function test_offer_only_answers_the_very_next_message(): void
    {
        $this->orderWithTwoRefusals();
        OpenAI::fake([]);
        $this->send('lihat keranjang');

        $reply = $this->send('1 lusin');

        // Back to the old quantity-only behaviour: ask which product.
        $this->assertStringContainsString('Produk yang mana untuk 1 Lusin?', $reply);
        $this->assertNull($this->cartLine($this->basi));
        $this->assertNull($this->cartLine($this->baskom));
    }

    // ─── Toleransi typo di pencarian nama produk ──────────────────────────

    public function test_product_search_tolerates_a_typo_once_every_old_pass_failed(): void
    {
        // "embber" matches no LIKE pass (old result: "tidak ditemukan").
        OpenAI::fake([$this->bulkIntent([['item' => 'embber', 'qty' => 2, 'unit' => 'lusin']])]);

        $reply = $this->send('embber 2 lusin');

        $this->assertSame(['qty' => 2.0, 'unit' => 'Lusin'], $this->cartLine($this->ember));
        $this->assertStringNotContainsString('tidak ditemukan', $reply);
    }

    public function test_product_search_keeps_short_words_and_first_letters_strict(): void
    {
        // "bsi" (basi: ≤4 letters, must be exact) and "rurup" (tutup: other
        // first letter) only match inside an offer reply, never in the catalog.
        OpenAI::fake([$this->bulkIntent([['item' => 'bsi rurup', 'qty' => 1, 'unit' => 'lusin']])]);

        $reply = $this->send('bsi rurup 1 lusin');

        $this->assertStringContainsString('❌ bsi rurup — tidak ditemukan', $reply);
        $this->assertNull($this->cartLine($this->basi));
    }

    public function test_product_search_results_of_old_passes_are_unchanged(): void
    {
        OpenAI::fake([$this->bulkIntent([['item' => 'baskom', 'qty' => 1, 'unit' => 'lusin']])]);

        $reply = $this->send('baskom 1 lusin');

        $this->assertStringContainsString('❓ *baskom* ada beberapa pilihan', $reply);
        $this->assertStringContainsString('• BASKOM 123', $reply);
        $this->assertStringContainsString('• BASKOM 456', $reply);
        $this->assertStringContainsString('• BASKOM 789', $reply);
    }
}
