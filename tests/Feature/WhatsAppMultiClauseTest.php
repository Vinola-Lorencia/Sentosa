<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\WhatsAppSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Responses\Chat\CreateResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Production case: two stock offers pending (BASI TUTUP BULAT 666 and baskom
 * 123), the customer answered "basi tutup bulat 666 1 lusin, baskom tidak jd"
 * and got "Barang basi tutup bulat 666 baskom tidak ada di keranjang." Each
 * clause must be handled on its own.
 */
class WhatsAppMultiClauseTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = 'whatsapp:+6281234567890';

    /** @var array<string, Product> */
    private array $products = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.fonnte.token' => 'test-fonnte-token', 'services.whatsapp.webhook_secret' => 'test-webhook-secret']);

        putenv('WHATSAPP_PROVIDER=fonnte');
        $_ENV['WHATSAPP_PROVIDER'] = 'fonnte';
        $_SERVER['WHATSAPP_PROVIDER'] = 'fonnte';

        Http::fake(['api.fonnte.com/*' => Http::response(['status' => true, 'detail' => 'success'], 200)]);

        // Prices per Lusin; stock in Buah. BASI 666 = 1 Lusin + 2 buah, baskom 123 = 1 Lusin.
        foreach ([
            'KOBOKAN 013' => [30000, 240], 'BASI TUTUP BULAT 888' => [40000, 240], 'BASKOM JERMAN 86' => [35000, 240],
            'BASI TUTUP BULAT 666' => [60000, 14], 'baskom 123' => [50000, 12],
        ] as $name => [$price, $stock]) {
            $this->products[$name] = Product::create([
                'product_name' => $name, 'sale_price' => $price, 'sale_unit' => 'Lusin',
                'purchase_unit' => 'Dus', 'dus_to_unit' => 1, 'stock' => $stock,
                'default_buy_price' => 0, 'default_buy_discount' => 0,
            ]);
        }

        WhatsAppSession::create(['phone_number' => self::PHONE, 'messages' => [], 'step' => 'chat', 'cart' => [
            $this->cartLine('KOBOKAN 013', 30000), $this->cartLine('BASI TUTUP BULAT 888', 40000), $this->cartLine('BASKOM JERMAN 86', 35000),
        ]]);
    }

    protected function tearDown(): void
    {
        putenv('WHATSAPP_PROVIDER');
        unset($_ENV['WHATSAPP_PROVIDER'], $_SERVER['WHATSAPP_PROVIDER']);

        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private function cartLine(string $name, int $price): array
    {
        return ['product_id' => $this->products[$name]->id, 'product_name' => $name, 'qty' => 1, 'unit' => 'Lusin', 'price' => $price, 'subtotal' => $price];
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

    private function currentSession(): WhatsAppSession
    {
        return WhatsAppSession::where('phone_number', self::PHONE)->firstOrFail();
    }

    /**
     * @return list<string>
     */
    private function cartNames(): array
    {
        return collect($this->currentSession()->cart ?? [])->pluck('product_name')->all();
    }

    private function cartTotal(): float
    {
        return (float) collect($this->currentSession()->cart ?? [])->sum('subtotal');
    }

    /**
     * The bot refuses both (2 Lusin asked, stock lower) and offers the stock.
     */
    private function orderBothOverStock(): void
    {
        OpenAI::fake([CreateResponse::fake(['choices' => [['message' => [
            'content' => json_encode(['mode' => 'bulk', 'keywords' => [], 'bulk_items' => [
                ['item' => 'basi tutup bulat 666', 'qty' => 2, 'unit' => 'lusin'],
                ['item' => 'baskom 123', 'qty' => 2, 'unit' => 'lusin'],
            ]]),
        ]]]])]);

        $reply = $this->send('basi tutup bulat 666 2 lusin, baskom 123 2 lusin');

        $this->assertStringContainsString('Stok tidak cukup', $reply);
        $this->assertCount(3, $this->cartNames());
    }

    private function assertOfferAcceptedAndBaskomDeclined(string $reply): void
    {
        $this->assertSame(['KOBOKAN 013', 'BASI TUTUP BULAT 888', 'BASKOM JERMAN 86', 'BASI TUTUP BULAT 666'], $this->cartNames());
        $this->assertEquals(165000, $this->cartTotal());
        $this->assertStringContainsString('❌ baskom 123 tidak jadi dipesan.', $reply);
        $this->assertStringContainsString('BASI TUTUP BULAT 666 × 1 Lusin', $reply);
        $this->assertStringContainsString('Total: Rp165.000', $reply);
        $this->assertStringNotContainsString('tidak ada di keranjang', $reply);
        $this->assertNull(Cache::get('whatsapp:refused-offer:'.self::PHONE), 'every offered product was answered');
        OpenAI::assertNothingSent();
    }

    public function test_production_message_accepts_one_offer_and_declines_the_other(): void
    {
        $this->orderBothOverStock();
        OpenAI::fake([]);

        $reply = $this->send('basi tutup bulat 666 1 lusin, baskom tidak jd');

        $this->assertOfferAcceptedAndBaskomDeclined($reply);
    }

    public function test_clauses_separated_by_dan(): void
    {
        $this->orderBothOverStock();
        OpenAI::fake([]);

        $reply = $this->send('basi tutup bulat 666 1 lusin dan baskom 123 tidak jadi');

        $this->assertOfferAcceptedAndBaskomDeclined($reply);
    }

    public function test_short_names_and_gausah(): void
    {
        $this->orderBothOverStock();
        OpenAI::fake([]);

        $reply = $this->send('666 1 lusin, baskom gausah');

        $this->assertOfferAcceptedAndBaskomDeclined($reply);
    }

    public function test_declining_one_offer_keeps_the_other_offer_pending(): void
    {
        $this->orderBothOverStock();
        OpenAI::fake([]);

        $reply = $this->send('baskom tidak jd');

        $this->assertStringStartsWith('❌ baskom 123 tidak jadi dipesan.', $reply);
        $this->assertStringContainsString('Penawaran untuk *BASI TUTUP BULAT 666* masih berlaku', $reply);
        $this->assertSame(['KOBOKAN 013', 'BASI TUTUP BULAT 888', 'BASKOM JERMAN 86'], $this->cartNames(), 'BASKOM JERMAN 86 is not touched');
        $this->assertSame([$this->products['BASI TUTUP BULAT 666']->id], Cache::get('whatsapp:refused-offer:'.self::PHONE)['product_ids']);

        // The remaining offer still answers the next message.
        $this->send('1 lusin');

        $this->assertSame(['KOBOKAN 013', 'BASI TUTUP BULAT 888', 'BASKOM JERMAN 86', 'BASI TUTUP BULAT 666'], $this->cartNames());
        $this->assertEquals(165000, $this->cartTotal());
        OpenAI::assertNothingSent();
    }

    public function test_quantity_only_reply_still_accepts_every_offer(): void
    {
        $this->orderBothOverStock();
        OpenAI::fake([]);

        $this->send('1 lusin');

        $this->assertSame(['KOBOKAN 013', 'BASI TUTUP BULAT 888', 'BASKOM JERMAN 86', 'BASI TUTUP BULAT 666', 'baskom 123'], $this->cartNames());
    }

    public function test_without_offer_baskom_tidak_jd_removes_the_baskom_in_the_cart(): void
    {
        OpenAI::fake([]);

        $reply = $this->send('baskom tidak jd');

        $this->assertStringStartsWith('✅ BASKOM JERMAN 86 dihapus dari keranjang.', $reply);
        $this->assertSame(['KOBOKAN 013', 'BASI TUTUP BULAT 888'], $this->cartNames());
    }

    public function test_without_offer_baskom_not_in_cart_is_reported(): void
    {
        OpenAI::fake([]);
        $this->currentSession()->update(['cart' => [$this->cartLine('KOBOKAN 013', 30000)]]);

        $reply = $this->send('baskom tidak jd');

        $this->assertStringStartsWith('Barang *baskom* tidak ada di keranjang.', $reply);
        $this->assertSame(['KOBOKAN 013'], $this->cartNames());
    }

    public function test_remove_and_add_in_one_message_without_offer(): void
    {
        OpenAI::fake([]);

        $reply = $this->send('kobokan 013 tidak jadi, basi tutup bulat 666 1 lusin');

        $this->assertStringStartsWith('✅ KOBOKAN 013 dihapus dari keranjang.', $reply);
        $this->assertSame(['BASI TUTUP BULAT 888', 'BASKOM JERMAN 86', 'BASI TUTUP BULAT 666'], $this->cartNames());
        $this->assertEquals(135000, $this->cartTotal());
        OpenAI::assertNothingSent();
    }

    public function test_unrecognised_clause_is_asked_about_without_failing_the_rest(): void
    {
        OpenAI::fake([]);

        $reply = $this->send('kobokan 013 tidak jadi, qwerty');

        $this->assertStringContainsString('✅ KOBOKAN 013 dihapus dari keranjang.', $reply);
        $this->assertStringContainsString('Bagian *qwerty* belum kami pahami', $reply);
        $this->assertStringNotContainsString('kobokan 013 qwerty', $reply);
        $this->assertSame(['BASI TUTUP BULAT 888', 'BASKOM JERMAN 86'], $this->cartNames());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function chatCancelPhrases(): array
    {
        return array_map(fn (string $phrase) => [$phrase], [
            'tdk jd' => 'tdk jd', 'tidak jd' => 'tidak jd', 'gak jd' => 'gak jd', 'ga jd' => 'ga jd', 'gk jd' => 'gk jd',
            'tdk jadi' => 'tdk jadi', 'ga usah' => 'ga usah', 'gausah' => 'gausah', 'nggak jadi' => 'nggak jadi',
        ]);
    }

    #[DataProvider('chatCancelPhrases')]
    public function test_chat_abbreviations_remove_one_item(string $phrase): void
    {
        OpenAI::fake([]);

        $reply = $this->send("kobokan 013 {$phrase}");

        $this->assertStringStartsWith('✅ KOBOKAN 013 dihapus dari keranjang.', $reply);
        $this->assertSame(['BASI TUTUP BULAT 888', 'BASKOM JERMAN 86'], $this->cartNames());
    }
}
