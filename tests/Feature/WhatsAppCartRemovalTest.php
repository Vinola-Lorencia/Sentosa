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
use Tests\TestCase;

/**
 * Production case: with 5 items in the cart the customer typed "konokan 013
 * tidak jadi" (typo of KOBOKAN 013) and the bot cancelled the whole order.
 * A cancel word plus a cart item name removes only that item.
 */
class WhatsAppCartRemovalTest extends TestCase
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

        // The production cart, in order; "baskom 123" is lowercase in the product table.
        $cart = [];
        foreach (['KOBOKAN 013' => 10000, 'BASI TUTUP BULAT 888' => 20000, 'BASKOM JERMAN 86' => 30000, 'BASI TUTUP BULAT 666' => 40000, 'baskom 123' => 50000] as $name => $price) {
            $product = Product::create([
                'product_name' => $name, 'sale_price' => $price, 'sale_unit' => 'Lusin',
                'purchase_unit' => 'Dus', 'dus_to_unit' => 1, 'stock' => 240,
                'default_buy_price' => 0, 'default_buy_discount' => 0,
            ]);
            $this->products[$name] = $product;
            $cart[] = ['product_id' => $product->id, 'product_name' => $name, 'qty' => 1, 'unit' => 'Lusin', 'price' => $price, 'subtotal' => $price];
        }
        Product::create([
            'product_name' => 'EMBER 10L', 'sale_price' => 5000, 'sale_unit' => 'Buah',
            'purchase_unit' => 'Dus', 'dus_to_unit' => 1, 'stock' => 240,
            'default_buy_price' => 0, 'default_buy_discount' => 0,
        ]);

        WhatsAppSession::create(['phone_number' => self::PHONE, 'messages' => [], 'cart' => $cart, 'step' => 'chat']);
    }

    protected function tearDown(): void
    {
        putenv('WHATSAPP_PROVIDER');
        unset($_ENV['WHATSAPP_PROVIDER'], $_SERVER['WHATSAPP_PROVIDER']);

        parent::tearDown();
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

    public function test_typo_name_with_tidak_jadi_removes_only_that_item(): void
    {
        OpenAI::fake([]);

        $reply = $this->send('konokan 013 tidak jadi');

        $this->assertSame(['BASI TUTUP BULAT 888', 'BASKOM JERMAN 86', 'BASI TUTUP BULAT 666', 'baskom 123'], $this->cartNames());
        $this->assertStringStartsWith('✅ KOBOKAN 013 dihapus dari keranjang.', $reply);
        $this->assertStringContainsString('- BASKOM JERMAN 86: 1 Lusin', $reply);
        $this->assertStringNotContainsString('- KOBOKAN 013', $reply);
        $this->assertStringContainsString('Total: Rp140.000', $reply);
        $this->assertStringNotContainsString('Pesanan dibatalkan', $reply);
        OpenAI::assertNothingSent();
    }

    public function test_hapus_with_full_name_removes_that_item(): void
    {
        OpenAI::fake([]);

        $reply = $this->send('hapus basi tutup bulat 666');

        $this->assertSame(['KOBOKAN 013', 'BASI TUTUP BULAT 888', 'BASKOM JERMAN 86', 'baskom 123'], $this->cartNames());
        $this->assertStringStartsWith('✅ BASI TUTUP BULAT 666 dihapus dari keranjang.', $reply);
        $this->assertStringContainsString('Total: Rp110.000', $reply);
    }

    public function test_other_cancel_words_with_a_name_remove_one_item(): void
    {
        OpenAI::fake([]);

        $this->send('gajadi baskom 123 kak');
        $this->send('buang baskom jerman 86 dari keranjang');
        $this->send('batal kobokan 013');

        $this->assertSame(['BASI TUTUP BULAT 888', 'BASI TUTUP BULAT 666'], $this->cartNames());
        OpenAI::assertNothingSent();
    }

    public function test_batal_cancels_the_whole_order(): void
    {
        OpenAI::fake([]);

        $reply = $this->send('batal');

        $this->assertSame('Pesanan dibatalkan. Ada yang bisa kami bantu lagi?', $reply);
        $this->assertSame([], $this->currentSession()->cart);
        $this->assertSame('chat', $this->currentSession()->step);
    }

    public function test_batalkan_pesanan_and_cancel_semua_cancel_the_whole_order(): void
    {
        OpenAI::fake([]);
        $this->send('batalkan pesanan');
        $this->assertSame([], $this->currentSession()->cart);

        $this->currentSession()->update(['cart' => [['product_id' => $this->products['KOBOKAN 013']->id, 'product_name' => 'KOBOKAN 013', 'qty' => 1, 'unit' => 'Lusin', 'price' => 10000, 'subtotal' => 10000]]]);
        $this->send('cancel semua');
        $this->assertSame([], $this->currentSession()->cart);
    }

    public function test_tidak_jadi_alone_asks_instead_of_cancelling(): void
    {
        OpenAI::fake([]);

        $reply = $this->send('tidak jadi');

        $this->assertStringStartsWith(WhatsAppController::UNDECIDED_CANCEL_REPLY, $reply);
        $this->assertStringContainsString('- KOBOKAN 013: 1 Lusin', $reply);
        $this->assertCount(5, $this->cartNames());
        OpenAI::assertNothingSent();
    }

    public function test_answer_to_the_question_with_a_name_removes_that_item(): void
    {
        OpenAI::fake([]);
        $this->send('gak jadi');

        $reply = $this->send('baskom jerman 86');

        $this->assertStringStartsWith('✅ BASKOM JERMAN 86 dihapus dari keranjang.', $reply);
        $this->assertSame(['KOBOKAN 013', 'BASI TUTUP BULAT 888', 'BASI TUTUP BULAT 666', 'baskom 123'], $this->cartNames());
        $this->assertNull($this->currentSession()->pending_clarification);
    }

    public function test_answer_batal_to_the_question_cancels_everything(): void
    {
        OpenAI::fake([]);
        $this->send('tidak jadi');

        $reply = $this->send('batal');

        $this->assertSame('Pesanan dibatalkan. Ada yang bisa kami bantu lagi?', $reply);
        $this->assertSame([], $this->currentSession()->cart);
    }

    public function test_unrelated_answer_to_the_question_goes_through_the_normal_flow(): void
    {
        OpenAI::fake([CreateResponse::fake(['choices' => [['message' => [
            'content' => json_encode(['mode' => 'bulk', 'keywords' => [], 'bulk_items' => [['item' => 'ember 10l', 'qty' => 2, 'unit' => 'buah']]]),
        ]]]])]);
        $this->send('tidak jadi');

        $this->send('ember 10l 2 buah');

        $this->assertSame(['KOBOKAN 013', 'BASI TUTUP BULAT 888', 'BASKOM JERMAN 86', 'BASI TUTUP BULAT 666', 'baskom 123', 'EMBER 10L'], $this->cartNames());
        $this->assertNull($this->currentSession()->pending_clarification);
    }

    public function test_product_not_in_the_cart_is_reported_and_cart_kept(): void
    {
        OpenAI::fake([]);

        $reply = $this->send('hapus ember 10l');

        $this->assertStringStartsWith('Barang *ember 10l* tidak ada di keranjang.', $reply);
        $this->assertStringContainsString('- KOBOKAN 013: 1 Lusin', $reply);
        $this->assertCount(5, $this->cartNames());
    }

    public function test_ambiguous_name_asks_which_item_then_removes_the_picked_one(): void
    {
        OpenAI::fake([]);

        $reply = $this->send('basi tutup bulat tidak jadi');

        $this->assertStringContainsString("1. BASI TUTUP BULAT 888\n2. BASI TUTUP BULAT 666", $reply);
        $this->assertStringContainsString('Barang yang mana yang ingin dihapus?', $reply);
        $this->assertCount(5, $this->cartNames());

        $reply = $this->send('2');

        $this->assertStringStartsWith('✅ BASI TUTUP BULAT 666 dihapus dari keranjang.', $reply);
        $this->assertSame(['KOBOKAN 013', 'BASI TUTUP BULAT 888', 'BASKOM JERMAN 86', 'baskom 123'], $this->cartNames());
        OpenAI::assertNothingSent();
    }

    public function test_removing_the_last_item_says_the_cart_is_empty(): void
    {
        OpenAI::fake([]);
        $this->currentSession()->update(['step' => 'confirm_order', 'cart' => [
            ['product_id' => $this->products['KOBOKAN 013']->id, 'product_name' => 'KOBOKAN 013', 'qty' => 1, 'unit' => 'Lusin', 'price' => 10000, 'subtotal' => 10000],
        ]]);

        $reply = $this->send('hapus kobokan 013');

        $this->assertSame("✅ KOBOKAN 013 dihapus dari keranjang.\n\nKeranjang sekarang kosong. Silakan sebutkan produk yang ingin dipesan.", $reply);
        $this->assertSame([], $this->currentSession()->cart);
        $this->assertSame('chat', $this->currentSession()->step);
    }

    public function test_declining_a_quantity_keeps_the_cart_and_asks(): void
    {
        OpenAI::fake([]);

        $reply = $this->send('ga jadi 1 lusin');

        $this->assertStringStartsWith(WhatsAppController::UNDECIDED_CANCEL_REPLY, $reply);
        $this->assertCount(5, $this->cartNames());
    }

    public function test_messages_that_are_not_a_cancel_keep_the_cart(): void
    {
        OpenAI::fake([]);

        $reply = $this->send('jadi totalnya berapa?');

        $this->assertStringContainsString('Total: Rp150.000', $reply);
        $this->assertCount(5, $this->cartNames());
        OpenAI::assertSent(Chat::class, 0);
    }

    public function test_cart_total_is_shown_after_removal_in_confirm_step_with_confirm_footer(): void
    {
        OpenAI::fake([]);
        $this->currentSession()->update(['step' => 'confirm_order']);

        $reply = $this->send('kobokan 013 gak jadi');

        $this->assertStringContainsString('Total: Rp140.000', $reply);
        $this->assertStringEndsWith('Ketik *ya* untuk konfirmasi atau *batal* untuk membatalkan.', $reply);
        $this->assertSame('confirm_order', $this->currentSession()->step);
    }
}
