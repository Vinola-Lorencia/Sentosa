<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleDetail;
use App\Models\WhatsAppSession;
use App\Services\SupabaseStorageService;
use App\Services\UnitConverter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use OpenAI\Exceptions\RateLimitException;
use OpenAI\Laravel\Facades\OpenAI;
use Twilio\Rest\Client;

class WhatsAppController extends Controller
{
    private const MAX_HISTORY = 20;

    private const MAX_IMAGES = 3;

    private const VOICE_NOTE_PREFIX = '[Voice Note] ';

    private const VOICE_NOTE_FAILED_REPLY = 'Maaf, kami tidak dapat memproses pesan suara Anda. Silakan kirim pesan teks.';

    private const UNSUPPORTED_MESSAGE_REPLY = 'Maaf, saya hanya bisa membaca pesan teks atau voice note. Silakan ketik produk yang ingin dipesan ya 🙏';

    /**
     * Media extensions treated as a voice note (WhatsApp voice notes are ogg/opus).
     *
     * @var list<string>
     */
    private const AUDIO_EXTENSIONS = ['ogg', 'oga', 'opus', 'mp3', 'mpeg', 'mpga', 'm4a', 'wav', 'webm', 'flac', 'aac', 'amr'];

    /**
     * Extensions Whisper decodes by file name; anything else is saved as .ogg.
     *
     * @var list<string>
     */
    private const WHISPER_FILE_EXTENSIONS = ['ogg', 'oga', 'mp3', 'mpeg', 'mpga', 'm4a', 'wav', 'webm', 'flac'];

    /**
     * Fonnte payload fields that may carry the media URL of a non-text message.
     *
     * @var list<string>
     */
    private const FONNTE_MEDIA_FIELDS = ['url', 'file', 'media', 'attachment'];

    /**
     * Photo extensions accepted as a possible transfer receipt. WebP is left
     * out on purpose: WhatsApp stickers are sent as .webp.
     *
     * @var list<string>
     */
    private const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png'];

    /**
     * Order verbs a customer puts before a quantity ("pesan 2 lusin") — never
     * part of a product name.
     *
     * @var list<string>
     */
    private const ORDER_VERBS = ['pesan', 'mau', 'beli', 'order', 'ambil', 'tambah'];

    /**
     * Casual filler words — never (part of) a product name or a quantity.
     * Matched as whole words, case-insensitive. Order verbs ("mau") are in
     * ORDER_VERBS and treated the same way.
     */
    private const FILLER_WORDS = [
        'aj', 'aja', 'aje', 'saja', 'sj', 'ya', 'yaa', 'yah', 'dong', 'deh', 'lah', 'kok', 'nih', 'tuh', 'sih',
        'minta', 'tolong', 'kak', 'kakak', 'gan', 'bos', 'yg', 'yang',
    ];

    /**
     * Units recognized in a quantity-only reply such as "2 lusin".
     *
     * @var list<string>
     */
    private const QUANTITY_UNITS = ['buah', 'pcs', 'biji', 'lusin', 'kodi', 'gross', 'pak', 'set', 'dus', 'goni', 'karton'];

    /**
     * Common abbreviations customers type for a unit.
     */
    private const UNIT_ALIASES = [
        'lsn' => 'lusin', 'lsin' => 'lusin', 'lusinan' => 'lusin', 'pc' => 'pcs', 'bh' => 'buah',
        'kd' => 'kodi', 'grs' => 'gross', 'gros' => 'gross', 'krt' => 'karton', 'ktn' => 'karton',
    ];

    /**
     * Words that accept a stock-refusal offer ("Mau pesan 1 Lusin saja?").
     * "mau" is also an order verb, so it never counts as an explicit "yes"
     * on its own (see parseRefusedOfferReply()).
     *
     * @var list<string>
     */
    private const APPROVAL_WORDS = ['ya', 'iya', 'yaa', 'iyaa', 'yes', 'boleh', 'oke', 'ok', 'okay', 'okey', 'setuju', 'siap', 'sip', 'mau'];

    /**
     * Linking words in an offer reply ("ya basi dan baskom 1 lusin semua") —
     * never part of a product name.
     *
     * @var list<string>
     */
    private const OFFER_LINK_WORDS = ['dan', 'sama', 'juga', 'semua', 'semuanya', 'keduanya', 'duanya', 'itu', 'ini', 'sesuai', 'stok', 'stoknya', 'ada', 'nya', 'untuk', 'utk'];

    /**
     * A reply containing one of these declines the offer — left to the normal flow.
     *
     * @var list<string>
     */
    private const NEGATION_WORDS = ['tidak', 'tdk', 'gak', 'ga', 'gk', 'nggak', 'ngga', 'enggak', 'engga', 'jangan', 'batal', 'cancel', 'gajadi'];

    /**
     * How long a stock-refusal offer stays answerable. It is also consumed by
     * the very next message, whatever that message is (see handle()).
     */
    private const REFUSED_OFFER_TTL_MINUTES = 120;

    /**
     * Products refused for lack of stock while handling this message, so a
     * follow-up like "30 lusin" (the offered maximum) knows which product.
     *
     * @var list<int>
     */
    private array $refusedProductIds = [];

    /**
     * Example quantity for the createOrder() stock refusal ("30 Lusin").
     */
    private ?string $lastOfferedQty = '2 Lusin';

    private const HOW_TO_ORDER_REPLY = "Untuk memesan, ketik nama produk beserta jumlah dan satuannya, contoh: *TOPLES JUMBO 2 lusin*.\n"
        .'Belum tahu nama produknya? Tanyakan dulu, misalnya: *ada toples?* — setelah produknya tampil, cukup balas jumlahnya (contoh: *2 lusin*).';

    private const TRANSFER_PROOF_REPLY = 'Terima kasih kak 🙏 Bukti transfer akan diperiksa oleh pemilik toko. Pesanan akan diproses setelah pembayaran dikonfirmasi.';

    /**
     * Fixed reply for messages unrelated to the shop (general knowledge,
     * homework, news, ...); sent without a second GPT call.
     */
    public const OFF_TOPIC_REPLY = 'Maaf kak, saya asisten Toko Sentosa dan hanya bisa membantu seputar produk, harga, stok, dan pemesanan di toko kami. Ada barang yang ingin dicari atau dipesan?';

    /**
     * Reply when GPT says off_topic but the message mentions a shop word
     * (often with a typo: "syaa ingin memesan barafng") — ask what they want
     * instead of refusing.
     */
    public const ORDER_CLARIFICATION_REPLY = 'Barang apa yang ingin dicari atau dipesan, kak? Sebutkan nama produk, jumlah, dan satuannya (contoh: *TOPLES JUMBO 2 lusin*).';

    /**
     * Shop-related words that veto an off_topic refusal. Words of 4 letters
     * or fewer must match exactly ("tau" ≠ "mau", "tokoh" ≠ "toko"); longer
     * ones also match a typo with the same first letter (see mentionsShopWord()).
     *
     * @var list<string>
     */
    private const SHOP_WORDS = [
        'pesan', 'memesan', 'pesanan', 'pesen', 'mesen', 'order', 'beli', 'membeli', 'mau', 'mw', 'ambil',
        'barang', 'produk', 'stok', 'stock', 'ready', 'harga', 'kirim', 'pengiriman', 'ongkir',
        'bayar', 'pembayaran', 'transfer', 'toko', 'katalog', 'keranjang', 'lusin', 'kodi', 'grosir',
    ];

    // ─── Entry point ──────────────────────────────────────────────────────────

    public function handle(Request $request): Response
    {
        // The webhook is public (no session/CSRF), so every POST must carry
        // the shared secret as ?key=... — fails closed when none is configured.
        $secret = (string) config('services.whatsapp.webhook_secret');
        if ($secret === '' || ! hash_equals($secret, (string) $request->query('key', ''))) {
            Log::warning('WhatsApp webhook rejected: invalid or missing key', ['ip' => $request->ip()]);

            return response('Forbidden', 403);
        }

        // Per message: the controller instance can be reused between
        // requests (route-cached), so refusals of an earlier message must
        // not leak into this one.
        $this->refusedProductIds = [];

        [$from, $body] = $this->parseIncoming($request);

        if ($from === null) {
            return response('', 200);
        }

        // Every parser marks a transcribed voice note with VOICE_NOTE_PREFIX.
        // It's stripped here so step-based matching (isConfirmation,
        // parsePaymentMethod, isPickup, name/address capture) sees exactly
        // what the customer said, and only re-added in the GPT history.
        $isVoiceNote = str_starts_with($body, self::VOICE_NOTE_PREFIX);
        if ($isVoiceNote) {
            $body = $this->normalizeVoiceTranscript(substr($body, strlen(self::VOICE_NOTE_PREFIX)));
        }

        // Photo/sticker/document without caption: nothing to read, so reply
        // with a fixed hint instead of sending an empty prompt to GPT — and
        // before the session is touched, so step/cart/name/address/
        // pending_clarification all stay exactly as they were.
        if (trim($body) === '') {
            $this->sendMessage($from, self::UNSUPPORTED_MESSAGE_REPLY);

            return response('', 200);
        }

        $session = WhatsAppSession::firstOrCreate(
            ['phone_number' => $from],
            ['messages' => [], 'cart' => [], 'step' => 'greeting']
        );

        $reply = '';
        $productsToShow = collect();

        try {
            $handled = false;

            // A stock-refusal offer only answers the very next message; a
            // refusal while handling this one stores a fresh offer.
            $refusedOffer = $this->pullRefusedOffer($from);

            // ── Priority 0: cart inquiry at ANY step ─────────────────────────────
            if ($this->isLikelyCartQuery($body)) {
                if (empty($session->cart)) {
                    $reply = 'Keranjang masih kosong. Silakan pilih produk terlebih dahulu.';
                } else {
                    $reply = $this->formatCartSummary($session->cart);
                    if ($session->step === 'confirm_order') {
                        $reply .= "\n\nKetik *ya* untuk konfirmasi atau *batal* untuk membatalkan.";
                    } else {
                        $reply .= "\n\nKetik *selesai* jika sudah selesai berbelanja.";
                    }
                }
                $handled = true;
            }

            // ── Priority 1a: collecting name ──────────────────────────────────────
            if (! $handled && $session->step === 'need_name') {
                if ($this->isLikelyNonInput($body)) {
                    // Looks like a question/command — fall through to intent detection
                } else {
                    $session->customer_name = trim($body);
                    $session->step = 'need_address';
                    $session->save();
                    $reply = "Terima kasih, *{$session->customer_name}*! Sekarang tolong berikan alamat pengiriman Anda.\n_(Ketik *ambil sendiri* jika akan mengambil langsung ke toko)_";
                    $handled = true;
                }
            }

            // ── Priority 1b: collecting address ───────────────────────────────────
            if (! $handled && $session->step === 'need_address') {
                if ($this->isPickup($body)) {
                    $session->address = 'Ambil Sendiri di Toko';
                    $session->step = 'need_payment';
                    $session->save();
                    $reply = $this->paymentPrompt();
                    $handled = true;
                } elseif ($this->isLikelyNonInput($body)) {
                    // Looks like a question/command — fall through to intent detection
                } else {
                    $session->address = trim($body);
                    $session->step = 'need_payment';
                    $session->save();
                    $reply = $this->paymentPrompt();
                    $handled = true;
                }
            }

            // ── Priority 1b.5: collecting payment method ──────────────────────────
            if (! $handled && $session->step === 'need_payment') {
                $paymentMethod = $this->parsePaymentMethod($body);
                if ($paymentMethod !== null) {
                    $session->payment_method = $paymentMethod;
                    $session->save();
                    [$reply, $productsToShow] = $this->createOrder($session);
                    $handled = true;
                } elseif ($this->isLikelyNonInput($body)) {
                    // Question/command — fall through to intent detection
                } else {
                    // Unrecognised input — re-prompt
                    $reply = "Maaf, pilihan tidak dikenali.\n\n".$this->paymentPrompt();
                    $handled = true;
                }
            }

            // ── Priority 1c: waiting for explicit order confirmation ───────────────
            if (! $handled && $session->step === 'confirm_order') {
                if ($this->isConfirmation($body)) {
                    if (empty($session->customer_name)) {
                        $session->step = 'need_name';
                        $session->save();
                        $reply = 'Siap! Boleh minta nama Anda untuk pesanan ini?';
                    } elseif (empty($session->address)) {
                        $session->step = 'need_address';
                        $session->save();
                        $reply = "Boleh minta alamat pengirimannya, *{$session->customer_name}*?\n_(Ketik *ambil sendiri* jika akan mengambil langsung ke toko)_";
                    } elseif (empty($session->payment_method)) {
                        $session->step = 'need_payment';
                        $session->save();
                        $reply = $this->paymentPrompt();
                    } else {
                        [$reply, $productsToShow] = $this->createOrder($session);
                    }
                    $handled = true;
                }
                // Not a confirmation — fall through to intent detection
                // (allows customer to ask questions or add more items)
            }

            // ── Priority 1c.3: several commands in one message ────────────────────
            // "basi tutup bulat 666 1 lusin, baskom tidak jd": each clause on
            // its own (accept / decline an offer, remove, add); a cancel word
            // only applies to its own clause.
            if (! $handled && (empty($session->pending_clarification) || $this->isRemovalPending($session))
                && ($clauseReply = $this->handleMultiClauseMessage($body, $refusedOffer, $session)) !== null) {
                $reply = $clauseReply;
                $handled = true;
            }

            // ── Priority 1c.4: answer to a stock-refusal offer ────────────────────
            // "ya 1 lusin aj" right after "stok X hanya 1 Lusin … Mau pesan
            // 1 Lusin saja?" → order that quantity (capped by stock) of the
            // refused product(s); an unclear name gets a confirmation question.
            if (! $handled && $refusedOffer !== null && empty($session->pending_clarification)) {
                $offerReply = $this->handleRefusedOfferReply($body, $refusedOffer, $session);
                if ($offerReply !== null) {
                    $reply = $offerReply;
                    $handled = true;
                }
            }

            // ── Priority 1c.45: remove one item / cancel the order ────────────────
            // "konokan 013 tidak jadi" removes only that cart item; "batal"
            // cancels everything; "tidak jadi" alone asks which one. Also
            // answers the "barang yang mana?" question asked here before.
            if (! $handled && ($removalReply = $this->handleCartRemoval($body, $session)) !== null) {
                $reply = $removalReply;
                $handled = true;
            }

            // ── Priority 1c.5: quantity-only follow-up ("pesan 2 lusin") ──────────
            // Refers to the product(s) the bot just showed; never sent to GPT,
            // which would otherwise extract the verb itself as a product name.
            if (! $handled && empty($session->pending_clarification) && ($quantity = $this->parseQuantityOnly($body)) !== null) {
                [$reply, $productsToShow] = $this->handleQuantityOnly($quantity['qty'], $quantity['unit'], $session);
                $handled = true;
            }

            // ── Priority 1d: resolve pending clarification ────────────────────────
            // Never hijack a message that looks like a brand new multi-item
            // bulk order — otherwise a leftover unresolved clarification from
            // an earlier test/conversation silently swallows the next real
            // order instead of letting it reach extractIntent()/
            // handleBulkOrder() normally (see resolveClarification()'s own
            // number-pick shortcut, which a stray digit anywhere in a long
            // new message could otherwise trigger).
            if (! $handled && ! empty($session->pending_clarification) && ! $this->looksLikeMultiItemBulkMessage($body)) {
                [$handled, $reply] = $this->resolveClarification($body, $session);
            }

            // ── Priority 2: intent-based routing ─────────────────────────────────
            if (! $handled) {
                $intent = $this->extractIntent($body);
                $mode = $intent['mode'] ?? 'chat';
                $keywords = $intent['keywords'] ?? [];
                $bulkItems = $intent['bulk_items'] ?? [];

                if ($mode === 'cancel') {
                    $reply = $this->cancelWholeOrder($session);

                } elseif (($mode === 'done' || $mode === 'confirm') && $this->collectingStepPrompt($session) !== null) {
                    // Already confirmed and collecting name/address/payment — a
                    // repeated "ya"/"selesai" must not send the flow back to
                    // confirm_order; just repeat the pending question.
                    $reply = $this->collectingStepPrompt($session);

                } elseif ($mode === 'done' || $mode === 'confirm') {
                    // Both "selesai" and "ya/iya" without confirm_order step → show cart + ask
                    if (empty($session->cart)) {
                        $reply = 'Belum ada produk dalam keranjang. Silakan pilih produk terlebih dahulu.';
                    } else {
                        $reply = $this->formatCartSummary($session->cart)
                               ."\n\nKetik *YA* untuk konfirmasi pesanan, atau *batal* untuk membatalkan.";
                        $session->step = 'confirm_order';
                        $session->save();
                    }

                } elseif ($mode === 'off_topic' && $this->mentionsShopWord($body)) {
                    // GPT misread a (typo'd) order/search as off topic — ask
                    // what they want; cart/step stay exactly as they were.
                    Log::info('Intent off_topic overridden (shop word found)', ['body' => $body]);
                    $reply = self::ORDER_CLARIFICATION_REPLY;

                } elseif ($mode === 'off_topic') {
                    // Not about the shop: fixed reply, no GPT reply call, and
                    // cart/step/session data stay exactly as they were.
                    $reply = self::OFF_TOPIC_REPLY;

                } elseif ($mode === 'bulk' && ! empty($bulkItems)) {
                    [$reply, $productsToShow] = $this->handleBulkOrder($bulkItems, $session);

                } else {
                    // Stage 2: search DB with extracted keywords (order verbs
                    // like "pesan"/"mau" are never product keywords)
                    $keywords = array_values(array_filter(array_map(fn ($kw) => $this->stripFillerWords((string) $kw), $keywords)));
                    $matchedProducts = $this->searchByKeywords($keywords);

                    // Stage 3: GPT generates reply using only the relevant product subset
                    [$reply, $productsToShow, $cartAdd] = $this->generateChatReply($body, $session, $matchedProducts, $keywords);

                    $cart = $session->cart ?? [];
                    $cartAdded = [];
                    $cartProblems = [];
                    foreach ($cartAdd as $item) {
                        $cartAddName = $this->stripFillerWords((string) ($item['product_name'] ?? ''));
                        if ($cartAddName === '') {
                            continue;
                        }
                        $product = Product::where('stock', '>', 0)
                            ->whereRaw('LOWER(product_name) LIKE ?', ['%'.strtolower($cartAddName).'%'])
                            ->first();
                        if (! $product) {
                            $cartProblems[] = "❌ Maaf, produk *{$cartAddName}* tidak ditemukan atau stoknya habis, jadi belum ditambahkan ke keranjang.";

                            continue;
                        }
                        $qty = (float) ($item['qty'] ?? 1);
                        $unit = $this->normalizeUnit((string) ($item['unit'] ?? $product->sale_unit), $product);
                        $shortfall = $this->stockShortfallMessage($cart, $product, $qty, $unit, false);
                        if ($shortfall !== null) {
                            $cartProblems[] = $shortfall;

                            continue;
                        }
                        $cart = $this->addToCart($cart, $product, $qty, $unit);
                        $cartAdded[] = "{$product->product_name} × ".$this->formatQtyUnit($qty, $unit);
                    }

                    // GPT writes "sudah ditambahkan" before the system checks
                    // stock — when anything was refused, the customer gets
                    // what actually happened instead of GPT's claim.
                    if ($cartProblems !== []) {
                        $reply = ($cartAdded !== [] ? '✅ Ditambahkan: *'.implode(', ', $cartAdded)."*\n\n" : '')
                               .implode("\n\n", $cartProblems);
                    }

                    $history = $session->messages ?? [];
                    $history[] = ['role' => 'user',     'content' => $isVoiceNote ? self::VOICE_NOTE_PREFIX.$body : $body];
                    $history[] = ['role' => 'assistant', 'content' => $reply];

                    $session->cart = $cart;
                    $session->messages = $history;
                    $session->last_shown_products = $this->shownProductIds((string) $reply, $matchedProducts, $productsToShow);
                    $this->rememberRefusedProducts($session);
                    if (! in_array($session->step, ['confirm_order', 'need_name', 'need_address', 'need_payment'])) {
                        $session->step = 'chat';
                    }
                    $session->save();
                }
            }

            $session->last_activity = now();
            $session->save();

        } catch (RateLimitException $e) {
            \Log::warning('OpenAI rate limit hit', ['from' => $from]);
            $reply = 'Maaf, sistem kami sedang sibuk. Silakan coba lagi dalam beberapa saat.';
        } catch (\Throwable $e) {
            \Log::error('WhatsApp webhook error: '.$e->getMessage(), ['from' => $from]);
            $reply = 'Maaf, terjadi kesalahan. Silakan coba lagi atau hubungi kami langsung.';
        }

        // Send reply + optional product images
        try {
            $this->sendMessage($from, $reply);

            $baseUrl = rtrim(env('FILESYSTEM_URL', env('APP_URL')), '/');
            $isLocalhost = str_contains($baseUrl, 'localhost') || str_contains($baseUrl, '127.0.0.1');

            foreach ($productsToShow as $product) {
                // Current uploads live in Supabase (image_path, always a public
                // URL); only legacy rows fall back to the old local `image`.
                $imageUrl = $product->image_path
                    ? app(SupabaseStorageService::class)->getPublicUrl($product->image_path)
                    : $baseUrl.'/storage_link/'.ltrim((string) $product->image, '/');

                \Log::info('WhatsApp image debug', [
                    'product' => $product->product_name,
                    'image_path' => $product->image_path,
                    'image_field' => $product->image,
                    'image_url' => $imageUrl,
                    'localhost' => $isLocalhost,
                ]);

                $caption = "📦 *{$product->product_name}*\n"
                         .'💰 Rp'.number_format($product->sale_price, 0, ',', '.')."/{$product->sale_unit}\n"
                         ."📦 Stok: {$product->stock_for_customer}";

                if ($isLocalhost && ! $product->image_path) {
                    // Twilio cannot fetch localhost URLs — send text-only with a note
                    $caption .= "\n🖼️ _(Gambar tersedia di sistem)_";
                    $this->sendMessage($from, $caption);
                } else {
                    $this->sendMessage($from, $caption, $imageUrl);
                }
            }
        } catch (\Throwable $e) {
            \Log::error('WhatsApp send failed: '.$e->getMessage(), ['to' => $from]);
        }

        return response('', 200);
    }

    // ─── Conversation guard helpers ───────────────────────────────────────────

    private function transcribeVoiceNote(string $mediaUrl): ?string
    {
        try {
            Storage::makeDirectory('temp');
            $tempPath = storage_path('app/temp/voice_'.uniqid().'.ogg');

            $response = Http::withBasicAuth(
                config('services.twilio.sid'),
                config('services.twilio.token')
            )->get($mediaUrl);

            if (! $response->successful()) {
                Log::error('Voice note download failed', ['url' => $mediaUrl, 'status' => $response->status()]);

                return null;
            }

            file_put_contents($tempPath, $response->body());

            $result = OpenAI::audio()->transcribe([
                'model' => 'whisper-1',
                'file' => fopen($tempPath, 'r'),
                'language' => 'id',
            ]);

            @unlink($tempPath);

            return trim($result->text);
        } catch (\Throwable $e) {
            Log::error('Whisper transcription failed', ['error' => $e->getMessage()]);
            if (isset($tempPath) && file_exists($tempPath)) {
                @unlink($tempPath);
            }

            return null;
        }
    }

    /**
     * True when the message looks like a multi-item bulk order: 2+
     * comma/newline-separated parts that each contain a number AND letters
     * (e.g. "panci 2 lusin, ember 5 buah"). Shared by every place that must
     * never mistake a fresh bulk order for something else (a cart query, a
     * leftover clarification reply, GPT's own intent classification).
     */
    private function looksLikeMultiItemBulkMessage(string $body): bool
    {
        $parts = preg_split('/[,\n]+/', $body);
        $itemLike = array_filter($parts, fn ($p) => preg_match('/\d/', $p) && preg_match('/[a-zA-Z]/u', $p));

        return count($itemLike) >= 2;
    }

    private function isLikelyCartQuery(string $body): bool
    {
        // Never intercept bulk orders (2+ comma/newline parts that each have a number + letters)
        if ($this->looksLikeMultiItemBulkMessage($body)) {
            return false;
        }

        $lower = strtolower($body);

        // Explicit "what's my total" phrasing wins even alongside product words.
        foreach (['berapa total', 'total berapa', 'berapa semuanya', 'semuanya berapa', 'totalnya'] as $kw) {
            if (str_contains($lower, $kw)) {
                return true;
            }
        }

        // "keranjang" excluded — it's also a common product name (keranjang sampah, keranjang plastik)
        // Only match explicit cart-view phrases or clear financial queries
        foreach (['total belanja', 'lihat keranjang', 'cek keranjang', 'isi keranjang',
            'ringkasan', 'summary', 'cart', 'total saya', 'total ku'] as $kw) {
            if (str_contains($lower, $kw)) {
                return true;
            }
        }

        // "harga baskom 88 berapa?" / "ada ember?" is a product question, not
        // a cart one. Whole words only, so "ada" doesn't match "padahal".
        if (preg_match('/\b(harga|stok|ada|jual)\b/u', $lower)) {
            return false;
        }

        // Single-word trigger only safe when message is short (no product list).
        // "berapa"/"lihat" are deliberately excluded: "kobokan 03 berapa" asks a price.
        return strlen(trim($body)) <= 30 && str_contains($lower, 'total');
    }

    private function isLikelyNonInput(string $body): bool
    {
        // True when the message looks like a question or command, not a name/address
        if (str_contains($body, '?')) {
            return true;
        }
        $lower = strtolower($body);
        $flags = [
            'total', 'berapa', 'lihat', 'tidak', 'engga', 'enggak', 'nggak', 'batal',
            'cancel', 'iya', 'ya', 'ok', 'oke', 'okay', 'setuju', 'selesai', 'pesan',
            'order', 'beli', 'gambar', 'foto', 'harga', 'stok', 'info', 'mau', 'ingin',
        ];
        // Whole words only (optionally with the "-nya" suffix, e.g. "harganya"),
        // so names/addresses like "Surya", "Jl. ... Raya", "Maulana",
        // "Jl. Beringin" or "Jl. Pesantren" aren't mistaken for commands.
        $pattern = '/\b(?:'.implode('|', array_map(fn ($kw) => preg_quote($kw, '/'), $flags)).')(?:nya)?\b/u';

        return preg_match($pattern, $lower) === 1;
    }

    private function isConfirmation(string $body): bool
    {
        // Trailing punctuation is ignored so "ya." / "oke!" still confirm.
        $lower = rtrim(strtolower(trim($body)), " \t.,!");

        return in_array($lower, ['ya', 'iya', 'ok', 'oke', 'okay', 'setuju', 'yes', 'yep', 'yap', 'confirm']);
    }

    /**
     * The question the bot is waiting on while collecting order details,
     * or null when the session isn't in a collecting step.
     */
    private function collectingStepPrompt(WhatsAppSession $session): ?string
    {
        return match ($session->step) {
            'need_name' => 'Siap! Boleh minta nama Anda untuk pesanan ini?',
            'need_address' => "Boleh minta alamat pengirimannya, *{$session->customer_name}*?\n_(Ketik *ambil sendiri* jika akan mengambil langsung ke toko)_",
            'need_payment' => $this->paymentPrompt(),
            default => null,
        };
    }

    /**
     * A message that is only a quantity + unit, with any order verbs and
     * filler words around it: "2 lusin", "pesan 2 lusin", "20 lusin aj",
     * "yg 20 lusin dong", "aj 20 lsn" → ['qty' => 20.0, 'unit' => 'lusin'];
     * null for anything else.
     *
     * @return array{qty: float, unit: string}|null
     */
    private function parseQuantityOnly(string $body): ?array
    {
        $text = (string) preg_replace('/[.!?]+$/u', '', mb_strtolower(trim($body)));
        $ignored = array_merge(self::FILLER_WORDS, self::ORDER_VERBS);
        $words = array_filter(preg_split('/\s+/u', $text) ?: [], fn ($w) => $w !== '' && ! in_array($w, $ignored, true));

        if (! preg_match('/^(\d+(?:[.,]\d+)?)\s*(\p{L}+)$/u', implode(' ', $words), $m)) {
            return null;
        }

        $unit = $this->normalizeUnit($m[2]);
        if (! in_array($unit, self::QUANTITY_UNITS, true)) {
            return null;
        }

        return ['qty' => (float) str_replace(',', '.', $m[1]), 'unit' => $unit];
    }

    /**
     * Quantity-only reply: one product last shown → normal bulk flow
     * (unit conversion, stock check, price); several → ask which one via the
     * existing clarification flow; none → explain how to order.
     */
    private function handleQuantityOnly(float $qty, string $unit, WhatsAppSession $session): array
    {
        $ids = $session->last_shown_products ?? [];
        $products = Product::whereIn('id', $ids)->where('stock', '>', 0)->get()
            ->sortBy(fn ($p) => array_search($p->id, $ids))
            ->values();

        if ($products->count() === 1) {
            return $this->handleBulkOrder([['item' => $products->first()->product_name, 'qty' => $qty, 'unit' => $unit]], $session);
        }

        $displayQty = (fmod($qty, 1) === 0.0) ? (int) $qty : $qty;

        if ($products->isEmpty()) {
            return ["Produk apa yang dimaksud untuk {$displayQty} ".ucfirst($unit)."?\n".self::HOW_TO_ORDER_REPLY, collect()];
        }

        $session->pending_clarification = [[
            'original' => "{$displayQty} {$unit}",
            'options' => $products->map(fn ($p) => ['id' => $p->id, 'name' => $p->product_name])->all(),
            'qty' => $qty,
            'unit' => $unit,
        ]];
        $session->save();

        $options = $products->values()->map(fn ($p, $i) => ($i + 1).". {$p->product_name}")->join("\n");

        return ["Produk yang mana untuk {$displayQty} ".ucfirst($unit)."?\n{$options}\n\nBalas dengan nomornya (contoh: *1*).", collect()];
    }

    /**
     * Product-name candidate without the order verbs / filler words around
     * it: "tolong pesan kotak trisula 900 aja" → "kotak trisula 900",
     * "aj" → "". Only leading/trailing words are removed, so a product whose
     * name merely contains such a word in the middle is left intact.
     */
    private function stripFillerWords(string $name): string
    {
        $words = preg_split('/\s+/u', trim($name)) ?: [];
        $isFiller = fn (string $w) => in_array(mb_strtolower(trim($w, '.,!?')), self::FILLER_WORDS, true);
        $isLeading = fn (string $w) => $isFiller($w) || in_array(mb_strtolower(trim($w, '.,!?')), self::ORDER_VERBS, true);

        while ($words !== [] && $isLeading($words[0])) {
            array_shift($words);
        }
        while ($words !== [] && $isFiller(end($words))) {
            array_pop($words);
        }

        return trim(implode(' ', $words));
    }

    /**
     * IDs (max 5) of the products a chat reply actually showed: named in the
     * reply text, or sent as a photo. A name that only appears inside a
     * longer listed name ("TOPLES JUMBO" in "TOPLES JUMBO SEALWARE 25 KG")
     * isn't counted unless it also appears on its own.
     *
     * @return list<int>|null
     */
    private function shownProductIds(string $reply, Collection $promptProducts, Collection $photoProducts): ?array
    {
        $lowerReply = mb_strtolower($reply);
        $named = $promptProducts->filter(fn ($p) => str_contains($lowerReply, mb_strtolower($p->product_name)));

        $shown = $named->filter(function ($p) use ($named, $lowerReply) {
            $name = mb_strtolower($p->product_name);
            $insideLonger = $named
                ->filter(fn ($q) => $q->id !== $p->id && mb_strlen($q->product_name) > mb_strlen($name) && str_contains(mb_strtolower($q->product_name), $name))
                ->sum(fn ($q) => substr_count($lowerReply, mb_strtolower($q->product_name)));

            return substr_count($lowerReply, $name) > $insideLonger;
        });

        $ids = $shown->pluck('id')->merge($photoProducts->pluck('id'))->unique()->take(5)->values()->all();

        return $ids === [] ? null : $ids;
    }

    private function paymentPrompt(): string
    {
        return "Pembayaran dilakukan dengan cara apa?\n\n"
             ."1️⃣ Transfer Bank\n"
             ."2️⃣ Bayar di Toko (COD)\n\n"
             .'Balas dengan angka *1* atau *2*';
    }

    private function parsePaymentMethod(string $body): ?string
    {
        $lower = strtolower(trim($body));
        $transfer = ['1', 'transfer', 'transfer bank', 'bank', 'bca', 'bni', 'bri', 'mandiri'];
        $cod = ['2', 'cod', 'cash', 'tunai', 'bayar di toko', 'bayar toko', 'bayar langsung', 'cash on delivery'];
        if (in_array($lower, $transfer)) {
            return 'Transfer Bank';
        }
        if (in_array($lower, $cod)) {
            return 'Bayar di Toko';
        }
        foreach ($transfer as $kw) {
            if (str_contains($lower, $kw)) {
                return 'Transfer Bank';
            }
        }
        foreach ($cod as $kw) {
            if (str_contains($lower, $kw)) {
                return 'Bayar di Toko';
            }
        }

        return null;
    }

    private function isPickup(string $body): bool
    {
        $lower = strtolower(trim($body));
        $phrases = ['ambil sendiri', 'ambil langsung', 'datang sendiri', 'pickup', 'pick up',
            'jemput sendiri', 'ambil di toko', 'ke toko', 'self pickup'];
        foreach ($phrases as $phrase) {
            if (str_contains($lower, $phrase)) {
                return true;
            }
        }

        return false;
    }

    // ─── Stage 1: intent + keyword extraction (no product list needed) ────────

    private function extractIntent(string $body): array
    {
        $response = OpenAI::chat()->create([
            'model' => 'gpt-4o-mini',
            'response_format' => ['type' => 'json_object'],
            'messages' => [
                [
                    'role' => 'system',
                    'content' => 'Kamu adalah ekstraktor intent pembelian. Analisis pesan pelanggan dan kembalikan JSON:
{
  "mode": "bulk" | "chat" | "confirm" | "done" | "cancel" | "off_topic",
  "keywords": ["kata kunci nama produk dari pesan"],
  "bulk_items": [{"item": "nama produk", "qty": angka, "unit": "satuan"}]
}

Panduan mode:
- "bulk": pesan mengandung LEBIH DARI SATU produk dengan jumlah, ATAU satu produk dengan jumlah yang dipisah koma/newline. WAJIB bulk jika ada koma yang memisahkan item produk berbeda (contoh: "panci 2 lusin, mangkok 3 lusin, ember 5 lusin" → HARUS bulk). Jika ragu antara bulk dan chat, pilih bulk.
- "chat": pertanyaan umum, tanya harga/stok SATU produk saja, atau percakapan tanpa angka pemesanan
- "confirm": setuju/konfirmasi pesanan ("ya", "iya", "ok", "setuju", "benar", "lanjut")
- "done": selesai memilih ("udah", "cukup", "itu saja", "sudah", "selesai", "segitu saja")
- "cancel": batalkan ("batal", "cancel", "tidak jadi")
- "off_topic": pesan yang TIDAK berkaitan dengan Toko Sentosa (produk, harga, stok, pemesanan, pengiriman, pembayaran, informasi toko), misalnya pengetahuan umum ("siapa penemu gravitasi"), tugas sekolah, berita, politik, resep, curhat, atau minta dibuatkan tulisan. Sapaan dan basa-basi singkat ("halo", "selamat pagi", "terima kasih", "ok kak") BUKAN off_topic, tetap "chat". Pilih "off_topic" HANYA jika topiknya jelas tidak berkaitan dengan toko; jika ragu, pilih "chat".
- Pelanggan sering salah ketik atau menyingkat (contoh: "syaa ingin memesan barafng" = "saya ingin memesan barang", "memsan", "pesen", "mw" = "mau", "baranng"). Pahami maksudnya: pesan yang berniat memesan, membeli, atau bertanya barang/stok/harga BUKAN off_topic walaupun ada salah ketik.

⚠️ ATURAN WAJIB:
- Jika pesan mengandung koma (,) dan setiap bagian berisi nama produk + angka → mode HARUS "bulk"
- Ekstrak qty dan unit PERSIS seperti yang dikatakan pelanggan. JANGAN konversi atau ubah satuan.
- Contoh BENAR: "3 lusin" → {"qty": 3, "unit": "lusin"}
- Contoh SALAH: "3 lusin" → {"qty": 36, "unit": "buah"} ← DILARANG
- unit default "buah" jika tidak disebutkan sama sekali.
- Kata kerja seperti "pesan", "mau", "beli", "order", "ambil" BUKAN nama produk — jangan masukkan ke item maupun keywords.
- Kata pengisi santai seperti "aj", "aja", "saja", "sj", "ya", "dong", "deh", "lah", "nih", "sih", "kak", "gan", "bos", "yg", "tolong", "minta" BUKAN nama produk. Jika pesan hanya berisi jumlah + satuan (contoh: "20 lusin aj"), isi item dengan "" (kosong).',
                ],
                ['role' => 'user', 'content' => $body],
            ],
        ]);

        $intent = json_decode($response->choices[0]->message->content, true) ?? [];

        // Safety net: if the message contains commas and at least 2 number+word pairs,
        // force mode=bulk regardless of what GPT returned.
        if (($intent['mode'] ?? '') !== 'bulk' && $this->looksLikeMultiItemBulkMessage($body)) {
            Log::info('Intent override → bulk (comma+number pattern)', ['original_mode' => $intent['mode'] ?? null, 'body' => $body]);
            $intent['mode'] = 'bulk';
        }

        \Log::info('Intent extracted', ['body' => $body, 'intent' => $intent]);

        return $intent;
    }

    /**
     * Whether any word in the message is (a typo of) a SHOP_WORDS entry —
     * see isTypoOf() for the tolerance.
     */
    private function mentionsShopWord(string $body): bool
    {
        $words = preg_split('/[^\p{L}]+/u', mb_strtolower($body), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        foreach ($words as $word) {
            foreach (self::SHOP_WORDS as $shopWord) {
                if ($this->isTypoOf($word, $shopWord)) {
                    return true;
                }
            }
        }

        return false;
    }

    // ─── Stage 2: DB search with keywords ────────────────────────────────────

    private function searchByKeywords(array $keywords): Collection
    {
        if (empty($keywords)) {
            return Product::where('stock', '>', 0)->get();
        }

        // Pass 1: AND — product must contain ALL keywords (strictest)
        $andResults = Product::where('stock', '>', 0)
            ->where(function ($q) use ($keywords) {
                foreach ($keywords as $kw) {
                    $q->whereRaw('LOWER(product_name) LIKE ?', ['%'.strtolower($kw).'%']);
                }
            })
            ->get();

        if ($andResults->isNotEmpty()) {
            return $andResults;
        }

        // Pass 2: OR — product contains ANY keyword
        $orResults = Product::where('stock', '>', 0)
            ->where(function ($q) use ($keywords) {
                foreach ($keywords as $kw) {
                    $q->orWhereRaw('LOWER(product_name) LIKE ?', ['%'.strtolower($kw).'%']);
                }
            })
            ->get();

        // Fall back to full catalog only if nothing matched at all
        return $orResults->isEmpty()
            ? Product::where('stock', '>', 0)->get()
            : $orResults;
    }

    // ─── Stage 3: GPT reply with only the relevant product subset ────────────

    /**
     * @param  list<string>  $keywords
     */
    private function generateChatReply(string $body, WhatsAppSession $session, Collection $products, array $keywords = []): array
    {
        $cart = $session->cart ?? [];

        $productList = $products->map(fn ($p) => $this->formatProductLine($p))->join("\n");

        $cartSummary = empty($cart)
            ? 'Keranjang kosong.'
            : collect($cart)->map(fn ($i) => "- {$i['product_name']}: {$i['qty']} {$i['unit']}")->join("\n");

        $history = $session->messages ?? [];
        $messages = array_merge(
            [[
                'role' => 'system',
                'content' => "Kamu adalah asisten penjualan Toko Sentosa, toko grosir peralatan rumah tangga.


=== DATA PRODUK TERBARU (dari database, diperbarui sekarang) ===
{$productList}
=== AKHIR DATA PRODUK ===

Keranjang saat ini:
{$cartSummary}

Panduan:
- Gunakan HANYA harga dan stok dari daftar produk di atas, bukan dari riwayat percakapan.
- Stok di daftar sudah dalam satuan jual produk. Tulis persis seperti tertulis (contoh: \"30 Lusin\" atau \"2 Lusin + 6 buah\"), jangan dihitung ulang, jangan ditambah desimal, dan jangan diganti satuannya.
- Cocokkan nama produk yang mirip jika tidak ada yang persis sama.
- Jika pembeli mau memesan, tambahkan ke cart_add.
- Jika pelanggan menggunakan kata 'tambah', 'pesan', 'mau', 'beli', 'order' diikuti nama produk dan jumlah, langsung tambahkan ke cart_add TANPA tanya konfirmasi lagi.
- Tampilkan gambar (show_products) jika pembeli menanyakan atau ingin melihat produk tertentu.
- Sistem akan OTOMATIS mengirim foto produk (maksimal 3) untuk setiap nama produk yang kamu isi di show_products. Jadi kamu BISA mengirim foto: jangan pernah menjawab bahwa kamu tidak dapat mengirim gambar/foto. Cukup isi show_products dan tulis misalnya \"Berikut fotonya kak.\"
- Cara memesan yang benar: pelanggan mengetik nama produk + jumlah + satuan (contoh: \"TOPLES JUMBO SEALWARE 25 KG 2 lusin\"). Jika kamu baru menampilkan SATU produk, pelanggan cukup membalas jumlah dan satuan (contoh: \"2 lusin\"). JANGAN pernah membuat perintah atau format lain seperti \"ketik 'pesan'\", kode, atau nomor perintah.
- Jika pelanggan bertanya produk apa saja yang tersedia (contoh: ada apa, ada barang apa, produk apa saja, ada apa lagi), tampilkan MAKSIMAL 10 produk saja dalam format singkat satu baris: \`- Nama Produk - Rp harga/satuan\`, lalu tambahkan catatan (ketik nama produk untuk info lebih detail). JANGAN tampilkan semua produk sekaligus karena akan terlalu panjang.
- Jawab singkat dan ramah dalam Bahasa Indonesia.

BATASAN TOPIK:
- Kamu HANYA membantu urusan Toko Sentosa: produk, harga, stok, pemesanan, pengiriman, pembayaran, dan informasi toko.
- Jika pertanyaan di luar itu (pengetahuan umum, tugas sekolah, berita, politik, resep, curhat, minta dibuatkan tulisan, dll), JANGAN menjawab isinya sama sekali. Balas dengan sopan bahwa kamu hanya bisa membantu seputar produk dan pemesanan di Toko Sentosa, lalu tawarkan bantuan mencari produk.
- Untuk pertanyaan di luar topik, kosongkan show_products dan cart_add.

Balas dalam format JSON:
{
  \"reply\": \"teks balasan\",
  \"show_products\": [\"nama produk\"],
  \"cart_add\": [{\"product_name\": \"nama\", \"qty\": angka, \"unit\": \"satuan\"}]
}",
            ]],
            array_slice($history, -self::MAX_HISTORY),
            [['role' => 'user', 'content' => $body]]
        );

        $response = OpenAI::chat()->create([
            'model' => 'gpt-4o-mini',
            'messages' => $messages,
            'response_format' => ['type' => 'json_object'],
        ]);

        $raw = $response->choices[0]->message->content;
        $result = json_decode($raw, true) ?? [];

        $reply = $result['reply'] ?? $raw;
        $cartAdd = $result['cart_add'] ?? [];
        $showNames = $result['show_products'] ?? [];

        $productListFallback = $this->productListFallback((string) $reply, $products, $keywords);
        if ($productListFallback !== null) {
            $reply = rtrim((string) $reply)."\n\n".$productListFallback;
        }

        Log::info('Chat reply generated', [
            'body' => $body,
            'reply' => mb_substr((string) $reply, 0, 1000),
            'products_in_prompt' => $products->count(),
            'product_list_appended' => $productListFallback !== null,
        ]);

        $productsToShow = collect($showNames)
            ->take(self::MAX_IMAGES)
            ->map(fn ($name) => Product::where('stock', '>', 0)
                ->whereRaw('LOWER(product_name) LIKE ?', ['%'.strtolower($name).'%'])
                ->first())
            ->filter(fn ($p) => $p && ($p->image_path || $p->image));

        return [$reply, $productsToShow, $cartAdd];
    }

    /**
     * GPT sometimes replies with only an intro ("Berikut adalah daftar
     * kobokan yang tersedia:") and no actual items. When the reply names
     * none of the keyword-matched products, the list is built from the
     * database instead. Skipped when $products is searchByKeywords()'s
     * full-catalog fallback (no product matches a keyword), so an unrelated
     * catalog is never appended to e.g. "maaf, ember tidak tersedia".
     *
     * @param  list<string>  $keywords
     */
    private function productListFallback(string $reply, Collection $products, array $keywords): ?string
    {
        $keywords = collect($keywords)
            ->map(fn ($kw) => strtolower(trim((string) $kw)))
            ->filter()
            ->values();

        if ($keywords->isEmpty() || $products->isEmpty()) {
            return null;
        }

        $matchesKeyword = $products->contains(fn ($p) => $keywords
            ->contains(fn ($kw) => str_contains(strtolower($p->product_name), $kw)));
        if (! $matchesKeyword) {
            return null;
        }

        $lowerReply = strtolower($reply);
        if ($products->contains(fn ($p) => str_contains($lowerReply, strtolower($p->product_name)))) {
            return null;
        }

        $lines = $products->take(10)->map(fn ($p) => '- '.$this->formatProductLine($p));
        if ($products->count() > 10) {
            $lines->push('Ketik nama produk untuk info lebih detail.');
        }

        return $lines->join("\n");
    }

    private function formatProductLine(Product $product): string
    {
        return "{$product->product_name} - Rp".number_format($product->sale_price, 0, ',', '.')."/{$product->sale_unit} (stok: {$product->stock_for_customer})";
    }

    // ─── Product search with fuzzy word-split fallback ───────────────────────

    private function searchProduct(string $name): Collection
    {
        // Pass 0: exact (case-insensitive) name match wins outright, even
        // when a LIKE/fuzzy pass below would also match other similarly
        // named products — e.g. typing "KOBOKAN 03" must never trigger a
        // clarification prompt just because "KOBOKAN 013" also contains it.
        // Only acts when exactly one row matches exactly; if two or more
        // products share the identical name (case-insensitive) — a data
        // duplication issue, not real customer-facing ambiguity — this
        // falls through to the fuzzy passes below instead of guessing which
        // duplicate to silently pick.
        $exact = Product::where('stock', '>', 0)
            ->whereRaw('LOWER(product_name) = ?', [strtolower(trim($name))])
            ->get();

        if ($exact->count() === 1) {
            return $exact;
        }

        // Pass 1: exact phrase LIKE
        $found = Product::where('stock', '>', 0)
            ->whereRaw('LOWER(product_name) LIKE ?', ['%'.strtolower($name).'%'])
            ->get();

        if ($found->isNotEmpty()) {
            return $found;
        }

        $words = array_values(array_filter(
            explode(' ', preg_replace('/\s+/', ' ', trim($name))),
            fn ($w) => mb_strlen($w) >= 3
        ));

        if (empty($words)) {
            return collect();
        }

        // Pass 2: AND — product must contain ALL words
        $andFound = Product::where('stock', '>', 0)
            ->where(function ($q) use ($words) {
                foreach ($words as $word) {
                    $q->whereRaw('LOWER(product_name) LIKE ?', ['%'.strtolower($word).'%']);
                }
            })
            ->get();

        if ($andFound->isNotEmpty()) {
            return $andFound;
        }

        // Pass 3: OR fallback — handles typos/partial names
        $orFound = Product::where('stock', '>', 0)
            ->where(function ($q) use ($words) {
                foreach ($words as $word) {
                    $q->orWhereRaw('LOWER(product_name) LIKE ?', ['%'.strtolower($word).'%']);
                }
            })
            ->get();

        if ($orFound->isNotEmpty()) {
            return $orFound;
        }

        // Pass 4: per-word typo tolerance ("toples jumbbo"), only once every
        // pass above found nothing, so earlier results never change. Every
        // typed word must be (a typo of) a word in the product name.
        $typedWords = array_map(fn ($w) => mb_strtolower($w), $words);

        return Product::where('stock', '>', 0)->get()->filter(function (Product $product) use ($typedWords) {
            $nameWords = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($product->product_name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

            foreach ($typedWords as $typed) {
                if (! collect($nameWords)->contains(fn ($nameWord) => $this->isTypoOf($typed, $nameWord))) {
                    return false;
                }
            }

            return true;
        })->values();
    }

    /**
     * Whether $typed is $word or a typo of it: exact for words of ≤4
     * letters, otherwise same first letter and Levenshtein distance ≤1
     * (5–6 letters) or ≤2 (7+), like normalizeUnit().
     */
    private function isTypoOf(string $typed, string $word): bool
    {
        if ($typed === $word) {
            return true;
        }

        $length = mb_strlen($word);
        if ($length <= 4 || mb_substr($typed, 0, 1) !== mb_substr($word, 0, 1)) {
            return false;
        }

        return levenshtein($typed, $word) <= ($length <= 6 ? 1 : 2);
    }

    // ─── Clarification resolver ───────────────────────────────────────────────

    private function resolveClarification(string $body, WhatsAppSession $session): array
    {
        $pending = $session->pending_clarification ?? [];
        $cart = $session->cart ?? [];
        $added = [];
        $stillPending = [];

        $lowerBody = strtolower(trim($body));

        // Ignore pure stop-words so "yang kecil" → keywords = ["kecil"]
        $stopWords = array_merge(['itu', 'ini', 'pak', 'bu'], self::FILLER_WORDS, self::ORDER_VERBS);
        $keywords = array_values(array_filter(
            explode(' ', preg_replace('/[^a-zA-Z0-9\s]/u', ' ', $lowerBody)),
            fn ($w) => mb_strlen($w) >= 3 && ! in_array($w, $stopWords)
        ));

        // Check if customer typed a position number: "1", "2", "yang pertama",
        // etc. Only treated as a position pick when the WHOLE message is a
        // short selection reply — otherwise a lone digit anywhere inside an
        // unrelated longer message (e.g. "2" from "KOBOKAN 03 2 Lusin, ...")
        // would wrongly be read as "pelanggan memilih opsi ke-2" and silently
        // resolve every still-pending item using stale leftover qty/unit.
        $pickedIndex = null;
        if (mb_strlen(trim($body)) <= 20) {
            preg_match('/\b([1-9])\b/', $body, $numMatch);
            $pickedIndex = isset($numMatch[1]) ? ((int) $numMatch[1] - 1) : null;
        }

        $stockIssues = [];
        $addPicked = function (array $opt, array $item) use (&$cart, &$added, &$stockIssues): void {
            $product = Product::where('id', $opt['id'])->where('stock', '>', 0)->first();
            if (! $product) {
                return;
            }
            $unit = $this->normalizeUnit((string) $item['unit'], $product);
            $shortfall = $this->stockShortfallMessage($cart, $product, (float) $item['qty'], $unit, true);
            if ($shortfall !== null) {
                $stockIssues[] = $shortfall;

                return;
            }
            $cart = $this->addToCart($cart, $product, (float) $item['qty'], $unit, true);
            $added[] = $product->product_name;
        };

        foreach ($pending as $item) {
            $options = $item['options']; // [['id' => X, 'name' => 'Y'], ...]

            // Number pick takes priority
            if ($pickedIndex !== null && isset($options[$pickedIndex])) {
                $addPicked($options[$pickedIndex], $item);

                continue;
            }

            // Keyword matching — score each option by how many keywords appear in its name
            $scores = [];
            foreach ($options as $idx => $opt) {
                $optLower = strtolower($opt['name']);
                $score = 0;
                foreach ($keywords as $kw) {
                    if (str_contains($optLower, $kw)) {
                        $score++;
                    }
                }
                if ($score > 0) {
                    $scores[$idx] = $score;
                }
            }

            if (! empty($scores)) {
                arsort($scores);
                $topScore = reset($scores);
                $topMatches = array_keys(array_filter($scores, fn ($s) => $s === $topScore));

                if (count($topMatches) === 1) {
                    $addPicked($options[$topMatches[0]], $item);
                } else {
                    $stillPending[] = $item; // still ambiguous after reply
                }
            } else {
                $stillPending[] = $item; // no keyword matched — keep pending
            }
        }

        if (empty($added) && empty($stockIssues)) {
            // Nothing resolved — let normal intent detection handle this message
            return [false, ''];
        }

        $session->cart = $cart;
        $session->pending_clarification = empty($stillPending) ? null : array_values($stillPending);
        $this->rememberRefusedProducts($session);
        $session->save();

        $total = collect($cart)->sum('subtotal');
        $cartLines = collect($cart)->map(function ($i) {
            $qty = (fmod((float) $i['qty'], 1) === 0.0) ? (int) $i['qty'] : $i['qty'];
            $unit = ucfirst(strtolower((string) ($i['unit'] ?? '')));

            return "• {$i['product_name']} × {$qty} {$unit} — Rp".number_format($i['subtotal'], 0, ',', '.');
        })->join("\n");

        $reply = empty($added) ? implode("\n", $stockIssues) : '✅ Ditambahkan: *'.implode(', ', $added).'*';
        if (! empty($added) && ! empty($stockIssues)) {
            $reply .= "\n\n".implode("\n", $stockIssues);
        }
        if (! empty($cart)) {
            $reply .= "\n\n🛒 *Semua item di keranjang:*\n{$cartLines}";
            $reply .= "\n\n💰 *Total: Rp".number_format($total, 0, ',', '.').'*';
        }

        if (! empty($stillPending)) {
            foreach ($stillPending as $item) {
                $opts = collect($item['options'])->map(fn ($o) => "  • {$o['name']}")->join("\n");
                $reply .= "\n\n❓ *{$item['original']}* masih perlu diperjelas:\n{$opts}";
            }
        } else {
            $reply .= "\n\nKetik *selesai* untuk konfirmasi atau tambah produk lagi.";
        }

        return [true, $reply];
    }

    // ─── Bulk order mode ──────────────────────────────────────────────────────

    private function handleBulkOrder(array $bulkItems, WhatsAppSession $session): array
    {
        $cart = $session->cart ?? [];
        $matched = [];
        $clarify = [];
        $notFound = [];
        $stockIssues = [];
        $coveredNotes = [];
        $addedNames = [];
        $ambiguous = [];

        $pending = [];
        $nameless = [];

        foreach ($bulkItems as $item) {
            // "pesan"/"mau"/"aj"/"dong" are never (part of) a product name.
            $name = $this->stripFillerWords((string) ($item['item'] ?? ''));
            $qty = (float) ($item['qty'] ?? 1);
            $unit = $item['unit'] ?? 'buah';
            if ($name === '') {
                if (isset($item['qty'])) {
                    $nameless[] = ['qty' => $qty, 'unit' => $this->normalizeUnit((string) $unit)];
                }

                continue;
            }

            \Log::debug('WhatsApp bulk item extracted', ['name' => $name, 'qty' => $qty, 'unit' => $unit]);

            $found = $this->searchProduct($name);

            if ($found->count() === 1) {
                $product = $found->first();
                $unit = $this->normalizeUnit((string) $unit, $product);

                $shortfall = $this->stockShortfallMessage($cart, $product, $qty, $unit, true);
                if ($shortfall !== null) {
                    $stockIssues[] = $shortfall;

                    continue;
                }

                [$convertedQty, $saleUnit, , $subtotal] = $this->convertUnit($qty, $unit, $product);
                $cart = $this->addToCart($cart, $product, $qty, $unit, true); // replace, not accumulate

                // Display uses customer's original unit/qty (same-unit) or converted (different-unit)
                $customerUnitLower = strtolower(trim($unit));
                $saleUnitLower = strtolower(trim((string) ($product->sale_unit ?? '')));
                if ($customerUnitLower === $saleUnitLower || $saleUnitLower === '') {
                    $displayQty = $qty;
                    $displayUnit = ucfirst($customerUnitLower);
                } else {
                    $displayQty = (fmod($convertedQty, 1) === 0.0) ? (int) $convertedQty : $convertedQty;
                    $displayUnit = ucfirst($saleUnitLower);
                }
                $matched[] = "✅ {$product->product_name} × {$displayQty} {$displayUnit} — Rp"
                           .number_format($subtotal, 0, ',', '.');
                $addedNames[] = $product->product_name;

            } elseif ($found->count() > 1) {
                // Decided after the loop, so a specific item later in the
                // same message (e.g. "..., KOBOKAN 013 2 lusin") counts too.
                $ambiguous[] = ['name' => $name, 'qty' => $qty, 'unit' => $unit, 'found' => $found];
            } else {
                $notFound[] = "❌ {$name} — tidak ditemukan";
            }
        }

        foreach ($ambiguous as $amb) {
            // A generic item ("kobokan") whose word already appears in a
            // specific product added from this same message ("KOBOKAN 013")
            // is treated as that product — no clarification prompt.
            $generic = mb_strtolower(trim($amb['name']));
            $coveredBy = $generic === '' ? null : collect($addedNames)->first(
                fn ($addedName) => preg_match('/\b'.preg_quote($generic, '/').'\b/u', mb_strtolower($addedName)) === 1
            );
            if ($coveredBy !== null) {
                $coveredNotes[] = "ℹ️ *{$amb['name']}* dianggap sama dengan *{$coveredBy}* yang sudah ditambahkan. Ketik nama lengkapnya jika maksud Anda produk lain.";

                continue;
            }

            $options = $amb['found']->take(3)
                ->map(fn ($p) => ['id' => $p->id, 'name' => $p->product_name])
                ->values()->all();
            $optText = collect($options)->map(fn ($o) => "  • {$o['name']}")->join("\n");
            $clarify[] = "❓ *{$amb['name']}* ada beberapa pilihan:\n{$optText}\nBalas dengan pilihan Anda (contoh: \"yang kecil\", \"yang besar\", atau \"1\"/\"2\")";

            $pending[] = [
                'original' => $amb['name'],
                'options' => $options,
                'qty' => $amb['qty'],
                'unit' => $amb['unit'],
            ];
        }

        // Every item was just an order verb (e.g. GPT returned "pesan") —
        // explain how to order instead of an empty recap, session untouched.
        if (empty($matched) && empty($ambiguous) && empty($notFound) && empty($stockIssues)) {
            // Only a quantity was left (e.g. GPT extracted item "aj" from
            // "20 lusin aj") → same as a quantity-only reply: the product
            // last shown/refused, or ask which product.
            if (count($nameless) === 1) {
                return $this->handleQuantityOnly($nameless[0]['qty'], $nameless[0]['unit'], $session);
            }

            return [self::HOW_TO_ORDER_REPLY, collect()];
        }

        $session->cart = $cart;
        $session->pending_clarification = ! empty($pending) ? $pending : null;
        $this->rememberRefusedProducts($session);
        $session->save();

        $lines = ['📋 *Rekap Pesanan:*'];

        if (! empty($matched)) {
            $lines[] = "\n\n*Baru ditambahkan:*\n".implode("\n", $matched);
        }
        if (! empty($coveredNotes)) {
            $lines[] = "\n".implode("\n", $coveredNotes);
        }
        if (! empty($clarify)) {
            $lines[] = "\n\n*Perlu klarifikasi:*\n".implode("\n\n", $clarify);
        }
        if (! empty($notFound)) {
            $lines[] = "\n\n*Tidak ditemukan:*\n".implode("\n", $notFound);
        }
        if (! empty($stockIssues)) {
            $lines[] = "\n\n*Stok tidak cukup:*\n".implode("\n", $stockIssues);
        }

        if (! empty($cart)) {
            $total = collect($cart)->sum('subtotal');
            $cartLines = collect($cart)->map(function ($i) {
                $qty = (fmod((float) $i['qty'], 1) === 0.0) ? (int) $i['qty'] : $i['qty'];
                $unit = ucfirst(strtolower((string) ($i['unit'] ?? '')));

                return "• {$i['product_name']} × {$qty} {$unit} — Rp".number_format($i['subtotal'], 0, ',', '.');
            })->join("\n");

            $lines[] = "\n\n🛒 *Semua item di keranjang:*\n{$cartLines}";
            $lines[] = "\n\n💰 *Total: Rp".number_format($total, 0, ',', '.').'*';
            $lines[] = "\nKetik *selesai* untuk konfirmasi atau tambah produk lagi.";
        }

        return [implode('', $lines), collect()];
    }

    // ─── Create Sale + SaleDetails + decrement stock ──────────────────────────

    private function createOrder(WhatsAppSession $session): array
    {
        $cart = $session->cart ?? [];

        if (empty($cart)) {
            return ['Keranjang kosong. Silakan pilih produk terlebih dahulu.', collect()];
        }

        // Stock may have changed since items were added (other orders, an
        // old cart) — re-check before anything is saved.
        $stockProblems = $this->cartStockProblems($cart);
        if ($stockProblems !== []) {
            $session->step = 'chat';
            $this->rememberRefusedProducts($session);
            $session->save();

            return ["⚠️ Pesanan belum bisa dibuat karena stok tidak mencukupi:\n".implode("\n", $stockProblems)
                ."\n\nBalas jumlah yang baru (contoh: *".strtolower((string) $this->lastOfferedQty).'*), lalu ketik *selesai* untuk konfirmasi ulang.', collect()];
        }

        $sale = null;

        DB::transaction(function () use ($session, $cart, &$sale) {
            $customer = Customer::firstOrCreate(
                ['phone' => $session->phone_number],
                [
                    'customer_name' => $session->customer_name ?? 'Pelanggan WhatsApp',
                    'address' => $session->address ?? '',
                ]
            );

            // Keep customer info current
            $customer->update([
                'customer_name' => $session->customer_name ?? $customer->customer_name,
                'address' => $session->address ?? $customer->address,
            ]);

            $total = collect($cart)->sum('subtotal');

            $sale = Sale::create([
                'customer_id' => $customer->id,
                'user_id' => 1,
                'sale_date' => now()->toDateString(),
                'payment_method' => $session->payment_method ?? 'Tunai',
                'payment_status' => 'Belum Bayar',
                'total_amount' => $total,
                'is_new' => true,
                'notes' => 'Pesanan via WhatsApp ('.$session->phone_number.')',
            ]);

            foreach ($cart as $item) {
                SaleDetail::create([
                    'sale_id' => $sale->sale_id,
                    'product_id' => $item['product_id'],
                    'quantity' => $item['qty'],
                    'unit' => $item['unit'],
                    'price' => $item['price'],
                    'discount' => 0,
                    'subtotal' => $item['subtotal'],
                ]);
                // Stock is NOT decremented here — it's only decremented once the
                // owner clicks "Proses" on the dashboard (see SaleController::tandaiDiproses).
            }
        });

        $total = collect($cart)->sum('subtotal');
        $invoiceNo = str_pad($sale->sale_id, 6, '0', STR_PAD_LEFT);
        $itemList = collect($cart)
            ->map(function ($i) {
                $qty = (fmod((float) $i['qty'], 1) === 0.0) ? (int) $i['qty'] : $i['qty'];
                $unit = ucfirst(strtolower((string) ($i['unit'] ?? '')));

                return "- {$i['product_name']}: {$qty} {$unit}";
            })
            ->join("\n");

        $session->cart = [];
        $session->pending_clarification = null;
        $session->last_shown_products = null;
        $session->step = 'chat';
        $session->save();

        $transferInfo = '';
        $bankAccount = trim((string) config('services.shop.bank_account'));
        if (($session->payment_method ?? '') === 'Transfer Bank' && $bankAccount !== '') {
            $transferInfo = "\n\n💳 *Silakan transfer ke:*\n"
                          .'🏦 Bank '.config('services.shop.bank_name')."\n"
                          ."📋 No. Rekening: *{$bankAccount}*\n"
                          .'👤 Atas Nama: *'.config('services.shop.bank_account_name')."*\n\n"
                          .'Konfirmasi pembayaran dengan kirim bukti transfer ke nomor ini.';
        } elseif (($session->payment_method ?? '') === 'Transfer Bank') {
            // No account configured yet — never show a placeholder number.
            $transferInfo = "\n\n💳 Info rekening untuk transfer akan dikirimkan oleh admin kami. Mohon tunggu konfirmasinya ya 🙏";
        }

        $reply = "✅ *Pesanan Berhasil Dibuat!*\n\n"
               ."🧾 No. Invoice: *INV-{$invoiceNo}*\n"
               ."👤 Nama: {$session->customer_name}\n"
               ."📍 Alamat: {$session->address}\n"
               ."💳 Pembayaran: {$session->payment_method}\n\n"
               ."*Produk:*\n{$itemList}\n\n"
               .'💰 *Total: Rp'.number_format($total, 0, ',', '.')."*\n"
               .'📋 Status: Belum Bayar'
               .$transferInfo
               ."\n\nTerima kasih sudah berbelanja di Toko Sentosa! 🙏";

        return [$reply, collect()];
    }

    // ─── Unit conversion ──────────────────────────────────────────────────────

    /**
     * Convert customer qty in their unit to product sale_unit qty and price.
     * Returns [converted_qty, unit_used, price_per_unit, subtotal].
     */
    private function convertUnit(float $customerQty, string $customerUnit, Product $product): array
    {
        $customerUnit = $this->normalizeUnit($customerUnit, $product);
        $unitUsed = $product->sale_unit ?: $customerUnit;

        // sale_price is quoted per sale_unit, so the quantity multiplied
        // against it (and stored on SaleDetail) must stay in sale_unit
        // terms — not the true base/Buah quantity UnitConverter::toBaseUnit
        // now returns. Route through true base units then back out to
        // sale_unit terms so this stays correct regardless of which unit
        // the customer actually ordered in.
        $qtyInBase = UnitConverter::toBaseUnit($customerQty, $customerUnit, $product);
        $convertedQty = UnitConverter::fromBaseUnit($qtyInBase, $unitUsed, $product);

        $subtotal = (float) $product->sale_price * $convertedQty;

        return [$convertedQty, $unitUsed, (float) $product->sale_price, $subtotal];
    }

    /**
     * Customer's unit as a unit the converter knows. Stage 1 copies the unit
     * exactly as typed, and an unknown word converts as 1 Buah — so a typo
     * like "40 lisin" was checked against stock as 40 Buah. Abbreviations
     * and near-misses (1 typo for short words, 2 for longer) map to the
     * closest known unit; anything else is returned unchanged (= Buah).
     * Without a product (a bare "20 lsn" reply) only the standard units count.
     */
    private function normalizeUnit(string $unit, ?Product $product = null): string
    {
        $lower = strtolower(trim($unit));
        if ($lower === '') {
            return strtolower((string) ($product?->sale_unit ?: 'buah'));
        }
        $lower = self::UNIT_ALIASES[$lower] ?? $lower;

        $known = array_values(array_unique(array_filter(array_merge(
            array_keys(UnitConverter::UNIT_TO_BASE),
            ['goni', 'dus', 'karton'],
            [strtolower((string) $product?->sale_unit), strtolower((string) $product?->purchase_unit)],
        ))));
        if (in_array($lower, $known, true)) {
            return $lower;
        }

        $maxDistance = mb_strlen($lower) <= 5 ? 1 : 2;
        $closest = collect($known)
            ->map(fn ($candidate) => ['unit' => $candidate, 'distance' => levenshtein($lower, $candidate)])
            ->filter(fn ($c) => $c['distance'] <= $maxDistance)
            ->sortBy('distance')
            ->values();

        // Two equally close units (ambiguous typo) — don't guess.
        if ($closest->isEmpty() || ($closest->count() > 1 && $closest[0]['distance'] === $closest[1]['distance'])) {
            return $lower;
        }

        return $closest[0]['unit'];
    }

    // ─── Cart helper ──────────────────────────────────────────────────────────

    private function addToCart(array $cart, Product $product, float $qty, string $unit, bool $replace = false): array
    {
        [$convertedQty, $saleUnit, $price, $subtotal] = $this->convertUnit($qty, $unit, $product);

        foreach ($cart as &$item) {
            if ($item['product_id'] === $product->id) {
                if ($replace) {
                    $item['qty'] = $convertedQty;
                } else {
                    $item['qty'] += $convertedQty;
                }
                $item['unit'] = $saleUnit;
                $item['price'] = $price;
                $item['subtotal'] = $price * $item['qty'];

                return $cart;
            }
        }

        $cart[] = [
            'product_id' => $product->id,
            'product_name' => $product->product_name,
            'qty' => $convertedQty,
            'unit' => $saleUnit,
            'price' => $price,
            'subtotal' => $subtotal,
        ];

        return $cart;
    }

    /**
     * Friendly refusal when adding $qty $unit of $product would push the
     * cart past the product's stock (compared in base units/Buah), or null
     * when it fits. $replace mirrors addToCart(): true = the new qty
     * replaces the existing cart line, false = it is added on top.
     */
    private function stockShortfallMessage(array $cart, Product $product, float $qty, string $unit, bool $replace): ?string
    {
        $unit = $this->normalizeUnit($unit, $product);
        $existing = collect($cart)->firstWhere('product_id', $product->id);
        $existingBase = $existing && ! $replace
            ? UnitConverter::toBaseUnit((float) $existing['qty'], (string) $existing['unit'], $product)
            : 0.0;

        if ($existingBase + UnitConverter::toBaseUnit($qty, $unit, $product) <= (float) $product->stock) {
            return null;
        }

        $this->refusedProductIds[] = $product->id;

        $message = "⚠️ Maaf, stok *{$product->product_name}* hanya {$product->stock_for_customer}, jadi "
                 .$this->formatQtyUnit($qty, $unit).' belum bisa ditambahkan.';

        if ($existingBase > 0) {
            $message .= ' Di keranjang sudah ada '.$this->formatQtyUnit((float) $existing['qty'], (string) $existing['unit']).'.';
        }

        // Offer the whole available stock as the line's quantity — a bare
        // "30 lusin" reply sets the cart line to that amount.
        $offer = $this->maxOrderableQty($product);
        if ($offer !== null) {
            $message .= "\nMau pesan {$offer} saja? Balas *".strtolower($offer).'* untuk memesan sejumlah stok yang ada.';
        }

        return $message;
    }

    /**
     * One line per cart product whose total quantity (all its lines, in
     * Buah) is above its current stock; empty when the whole cart fits.
     *
     * @param  list<array<string, mixed>>  $cart
     * @return list<string>
     */
    private function cartStockProblems(array $cart): array
    {
        $problems = [];

        foreach (collect($cart)->groupBy('product_id') as $productId => $lines) {
            $product = Product::find($productId);
            $name = $product?->product_name ?? (string) $lines->first()['product_name'];

            if (! $product) {
                $problems[] = "• *{$name}*: produk sudah tidak tersedia.";

                continue;
            }

            $requestedBase = $lines->sum(fn ($line) => UnitConverter::toBaseUnit((float) $line['qty'], (string) $line['unit'], $product));
            if ($requestedBase <= (float) $product->stock) {
                continue;
            }

            $this->refusedProductIds[] = $product->id;
            $ordered = $lines->map(fn ($line) => $this->formatQtyUnit((float) $line['qty'], (string) $line['unit']))->join(' + ');
            $offer = $this->maxOrderableQty($product);
            $this->lastOfferedQty = $offer ?? $this->lastOfferedQty;

            $problems[] = "• *{$name}*: dipesan {$ordered}, stok hanya {$product->stock_for_customer}"
                        .($offer !== null ? " (maksimal {$offer})." : ' (stok habis).');
        }

        return $problems;
    }

    /**
     * After a stock refusal, the refused product(s) become the "last shown"
     * ones, so replying with just the offered quantity orders them.
     */
    private function rememberRefusedProducts(WhatsAppSession $session): void
    {
        if ($this->refusedProductIds !== []) {
            $ids = array_values(array_unique($this->refusedProductIds));
            $session->last_shown_products = $ids;
            $this->storeRefusedOffer($session->phone_number, $ids);
        }
    }

    private function refusedOfferCacheKey(string $phone): string
    {
        return 'whatsapp:refused-offer:'.$phone;
    }

    /**
     * Remember the refused products (and, after a confirmation question, the
     * quantity asked) so the next message can accept the offer. A cache
     * failure only loses this shortcut — the message itself still goes out.
     *
     * @param  list<int>  $productIds
     */
    private function storeRefusedOffer(string $phone, array $productIds, ?float $qty = null, ?string $unit = null): void
    {
        try {
            Cache::put($this->refusedOfferCacheKey($phone), ['product_ids' => $productIds, 'qty' => $qty, 'unit' => $unit], now()->addMinutes(self::REFUSED_OFFER_TTL_MINUTES));
        } catch (\Throwable $e) {
            Log::warning('WhatsApp refused offer not cached: '.$e->getMessage(), ['phone' => $phone]);
        }
    }

    /**
     * The pending stock-refusal offer for this phone, removed from the cache
     * so it never outlives the next message.
     *
     * @return array{product_ids: list<int>, qty: ?float, unit: ?string}|null
     */
    private function pullRefusedOffer(string $phone): ?array
    {
        try {
            $offer = Cache::get($this->refusedOfferCacheKey($phone));
            if ($offer !== null) {
                Cache::forget($this->refusedOfferCacheKey($phone));
            }
        } catch (\Throwable $e) {
            Log::warning('WhatsApp refused offer not read: '.$e->getMessage(), ['phone' => $phone]);

            return null;
        }

        return is_array($offer) && ! empty($offer['product_ids']) ? $offer : null;
    }

    // ─── Removing one item / cancelling the order ─────────────────────────────

    /**
     * Cancel the whole order when no product is named ("batal", "cancel").
     *
     * @var list<string>
     */
    private const CANCEL_ALL_WORDS = ['batal', 'batalkan', 'dibatalkan', 'cancel', 'cancelkan', 'cancell'];

    /**
     * "Remove" words: with a product name they remove that one cart item.
     *
     * @var list<string>
     */
    private const REMOVE_WORDS = ['hapus', 'hapuskan', 'buang', 'delete', 'remove'];

    /**
     * "tidak jadi" phrases: with a product name they remove that item;
     * alone it is unclear (the whole order or one item?), so the bot asks.
     *
     * @var list<string>
     */
    private const UNDECIDED_CANCEL_PHRASES = [
        'tidak jadi', 'tdk jadi', 'tak jadi', 'gak jadi', 'ga jadi', 'gk jadi', 'g jadi', 'nggak jadi', 'ngga jadi',
        'enggak jadi', 'engga jadi', 'tidak jd', 'tdk jd', 'gak jd', 'ga jd', 'gk jd', 'nggak jd', 'ngga jd',
        'gajadi', 'gakjadi', 'gkjadi',
        'tidak usah', 'tdk usah', 'gak usah', 'ga usah', 'gk usah', 'g usah', 'nggak usah', 'ngga usah', 'enggak usah',
        'gausah', 'gakusah', 'gkusah',
    ];

    /**
     * Words that mean "the whole order" ("hapus semua", "tidak jadi pesanannya").
     *
     * @var list<string>
     */
    private const WHOLE_ORDER_WORDS = ['semua', 'semuanya', 'seluruh', 'seluruhnya', 'pesanan', 'pesananku', 'pesanannya', 'orderan', 'orderannya'];

    /**
     * Words around a removal request that are never part of a product name.
     *
     * @var list<string>
     */
    private const REMOVAL_STOP_WORDS = [
        'itu', 'ini', 'saya', 'aku', 'sy', 'ku', 'gue', 'dulu', 'mohon', 'ingin', 'pengen', 'pengin', 'jadi', 'jd',
        'nya', 'barang', 'item', 'produk', 'sudah', 'udah', 'kayaknya', 'sepertinya', 'aja', 'dari', 'di', 'dr',
    ];

    public const UNDECIDED_CANCEL_REPLY = 'Batalkan seluruh pesanan, atau hanya barang tertentu? Ketik nama barangnya untuk menghapus satu barang, atau ketik *batal* untuk membatalkan semua.';

    private function cancelWholeOrder(WhatsAppSession $session): string
    {
        $session->cart = [];
        $session->pending_clarification = null;
        $session->last_shown_products = null;
        $session->step = 'chat';
        $session->save();

        return 'Pesanan dibatalkan. Ada yang bisa kami bantu lagi?';
    }

    /**
     * What a message asks to cancel, or null when it is no cancel/remove
     * request at all. "names" are the words left after the cancel words and
     * fillers — the product the customer refers to, if any.
     *
     * @return array{cancel_all: bool, whole_order: bool, names: list<string>}|null
     */
    private function parseCartRemoval(string $body): ?array
    {
        $clause = $this->analyzeClause($body);

        return $clause['cancel'] ? ['cancel_all' => $clause['cancel_all'], 'whole_order' => $clause['whole_order'], 'names' => $clause['names']] : null;
    }

    /**
     * One clause of a message ("basi tutup bulat 666 1 lusin", "baskom tidak
     * jd"): whether it cancels/removes, the first quantity + unit, whether it
     * says yes, and the remaining (product) words.
     *
     * @return array{text: string, cancel: bool, cancel_all: bool, whole_order: bool, approving: bool, qty: ?float, unit: ?string, names: list<string>}
     */
    private function analyzeClause(string $clause): array
    {
        $text = ' '.mb_strtolower(trim($clause)).' ';
        $text = preg_replace('/\b(dari|di|dr)\s+keranjang\b/u', ' ', $text);

        $undecided = false;
        foreach (self::UNDECIDED_CANCEL_PHRASES as $phrase) {
            $pattern = '/(?<![\p{L}\p{N}])'.str_replace(' ', '\s+', preg_quote($phrase, '/')).'(?![\p{L}\p{N}])/u';
            if (preg_match($pattern, $text) === 1) {
                $undecided = true;
                $text = preg_replace($pattern, ' ', $text);
            }
        }

        // "ga jadi 1 lusin": a quantity is never part of the product name.
        $qty = null;
        $unit = null;
        preg_match_all('/(?<![\p{L}\p{N}])(\d+(?:[.,]\d+)?)\s*(\p{L}+)/u', $text, $quantities, PREG_SET_ORDER);
        foreach ($quantities as $quantity) {
            // "baskom 123 kak": a filler is never a unit, even when it is one
            // letter away from one ("kak" ~ "pak").
            $isFiller = in_array($quantity[2], self::FILLER_WORDS, true) || in_array($quantity[2], self::REMOVAL_STOP_WORDS, true);
            $normalizedUnit = $this->normalizeUnit($quantity[2]);
            if (! $isFiller && in_array($normalizedUnit, self::QUANTITY_UNITS, true)) {
                $text = str_replace($quantity[0], ' ', $text);
                if ($qty === null) {
                    $qty = (float) str_replace(',', '.', $quantity[1]);
                    $unit = $normalizedUnit;
                }
            }
        }

        $cancelAll = false;
        $remove = false;
        $wholeOrder = false;
        $approving = false;
        $names = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (in_array($word, self::CANCEL_ALL_WORDS, true)) {
                $cancelAll = true;
            } elseif (in_array($word, self::REMOVE_WORDS, true)) {
                $remove = true;
            } elseif (in_array($word, self::WHOLE_ORDER_WORDS, true)) {
                $wholeOrder = true;
            } elseif (in_array($word, self::APPROVAL_WORDS, true)) {
                $approving = true;
            } elseif (! in_array($word, self::FILLER_WORDS, true) && ! in_array($word, self::ORDER_VERBS, true)
                && ! in_array($word, self::REMOVAL_STOP_WORDS, true) && ! in_array($word, self::OFFER_LINK_WORDS, true)) {
                $names[] = $word;
            }
        }

        return [
            'text' => trim($clause),
            'cancel' => $undecided || $cancelAll || $remove,
            'cancel_all' => $cancelAll,
            'whole_order' => $wholeOrder,
            'approving' => $approving,
            'qty' => $qty,
            'unit' => $unit,
            'names' => $names,
        ];
    }

    /**
     * Indexes of the cart items whose name contains every typed word (each
     * exact or a typo of a name word, see isTypoOf(): "konokan 013" →
     * "KOBOKAN 013"; numbers must match exactly).
     *
     * @param  list<string>  $names
     * @param  array<int, array<string, mixed>>  $cart
     * @return list<int>
     */
    private function cartItemsMatching(array $names, array $cart): array
    {
        if ($names === []) {
            return [];
        }

        $matches = [];
        foreach (array_values($cart) as $index => $item) {
            $itemWords = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower((string) $item['product_name']), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $allFound = collect($names)->every(
                fn (string $typed) => collect($itemWords)->contains(fn (string $word) => $this->isTypoOf($typed, $word))
            );
            if ($allFound) {
                $matches[] = $index;
            }
        }

        return $matches;
    }

    /**
     * A message split on commas, ";", new lines, "dan", "lalu" and "sama"
     * ("basi tutup bulat 666 1 lusin, baskom tidak jd" → two clauses). A
     * comma between digits ("1,5 lusin") is a decimal, not a separator.
     *
     * @return list<string>
     */
    private function splitClauses(string $body): array
    {
        $parts = preg_split('/\s*(?:;|\n|(?<!\d),|,(?!\d)|(?<![\p{L}\p{N}])(?:dan|lalu|sama)(?![\p{L}\p{N}]))\s*/u', trim($body)) ?: [];

        return array_values(array_filter(array_map('trim', $parts), fn (string $part) => preg_match('/[\p{L}\p{N}]/u', $part) === 1));
    }

    /**
     * The one offered (stock-refused) product every word of a clause points
     * to — offered products are matched before the cart, so "baskom" right
     * after an offer for "baskom 123" means that one, not BASKOM JERMAN 86
     * already in the cart.
     *
     * @param  list<string>  $names
     */
    private function offeredProductFor(array $names, Collection $offeredProducts): ?Product
    {
        if ($names === []) {
            return null;
        }

        $hits = $offeredProducts->filter(
            fn (Product $product) => collect($names)->every(fn (string $token) => $this->offerTokenMatchesProduct($token, $product))
        );

        return $hits->count() === 1 ? $hits->first() : null;
    }

    /**
     * Messages mixing several commands, or declining one offered product
     * (Priority 1c.3): every clause is handled on its own, so a cancel word
     * only applies to its own clause and product words are never joined
     * across clauses. Returns null for anything else (old flow unchanged:
     * "tidak jadi", "konokan 013 tidak jadi", "1 lusin", "ga jadi 1 lusin").
     *
     * @param  array{product_ids: list<int>, qty: ?float, unit: ?string}|null  $offer
     */
    private function handleMultiClauseMessage(string $body, ?array $offer, WhatsAppSession $session): ?string
    {
        $clauses = array_map(fn (string $clause) => $this->analyzeClause($clause), $this->splitClauses($body));
        if (! collect($clauses)->contains(fn (array $clause) => $clause['cancel'])) {
            return null;
        }

        $offerIds = array_map('intval', $offer['product_ids'] ?? []);
        $offeredProducts = $offerIds === [] ? collect() : Product::whereIn('id', $offerIds)->get()
            ->sortBy(fn (Product $p) => array_search($p->id, $offerIds))
            ->values();

        // One clause: only "decline one offered product" is new here.
        if (count($clauses) === 1 && $this->offeredProductFor($clauses[0]['names'], $offeredProducts) === null) {
            return null;
        }

        if ($this->isRemovalPending($session)) {
            $session->pending_clarification = null;
        }

        $cart = array_values($session->cart ?? []);
        $notes = [];
        $bulkItems = [];
        $handledOfferIds = [];
        $quantityOnlyClause = null;

        foreach ($clauses as $clause) {
            $offered = $this->offeredProductFor($clause['names'], $offeredProducts);

            if ($offered !== null && $clause['cancel']) {
                $handledOfferIds[] = $offered->id;
                $notes[] = "❌ {$offered->product_name} tidak jadi dipesan.";

                continue;
            }

            if ($offered !== null && ($clause['qty'] !== null || $clause['approving'])) {
                $handledOfferIds[] = $offered->id;
                $applied = $this->refusedOfferQuantity($offered, $clause['qty'] ?? $offer['qty'] ?? null, $clause['qty'] !== null ? $clause['unit'] : ($offer['unit'] ?? null));
                if ($applied === null) {
                    $notes[] = "Maaf kak, stok {$offered->product_name} sudah habis.";
                } else {
                    $bulkItems[] = ['item' => $offered->product_name] + $applied;
                }

                continue;
            }

            if ($clause['names'] === [] && ! $clause['cancel'] && $clause['qty'] !== null && $offeredProducts->isNotEmpty()) {
                // "1 lusin" next to other clauses: the offered products left.
                $quantityOnlyClause = $clause;

                continue;
            }

            if ($clause['cancel'] && $clause['names'] === [] && ($clause['cancel_all'] || $clause['whole_order'])) {
                $cart = [];
                $notes[] = 'Pesanan sebelumnya dibatalkan.';

                continue;
            }

            if ($clause['cancel'] && $clause['names'] !== []) {
                $matches = $this->cartItemsMatching($clause['names'], $cart);
                $named = implode(' ', $clause['names']);

                if (count($matches) === 1) {
                    $notes[] = "✅ {$cart[$matches[0]]['product_name']} dihapus dari keranjang.";
                    unset($cart[$matches[0]]);
                    $cart = array_values($cart);

                    continue;
                }
                if (count($matches) > 1) {
                    $options = implode(', ', array_map(fn (int $index) => $cart[$index]['product_name'], $matches));
                    $notes[] = "❓ Ada beberapa barang yang cocok dengan *{$named}*: {$options}. Ketik nama lengkapnya untuk menghapus.";

                    continue;
                }
                if (preg_match('/\d/', $named) === 1 || $this->searchProduct($named)->isNotEmpty()) {
                    $notes[] = "Barang *{$named}* tidak ada di keranjang.";

                    continue;
                }
            }

            if (! $clause['cancel'] && $clause['names'] !== [] && $clause['qty'] !== null) {
                $bulkItems[] = ['item' => implode(' ', $clause['names']), 'qty' => $clause['qty'], 'unit' => $clause['unit']];

                continue;
            }

            $notes[] = "❓ Bagian *{$clause['text']}* belum kami pahami. Mau ditambahkan atau dihapus? Sebutkan nama barang beserta jumlahnya, contoh: *TOPLES JUMBO 2 lusin*.";
        }

        if ($quantityOnlyClause !== null) {
            foreach ($offeredProducts->reject(fn (Product $p) => in_array($p->id, $handledOfferIds, true)) as $product) {
                $handledOfferIds[] = $product->id;
                if (($applied = $this->refusedOfferQuantity($product, $quantityOnlyClause['qty'], $quantityOnlyClause['unit'])) !== null) {
                    $bulkItems[] = ['item' => $product->product_name] + $applied;
                }
            }
        }

        $session->cart = $cart;
        if ($cart === []) {
            $session->step = 'chat';
        }
        $session->save();

        $reply = implode("\n", $notes);
        if ($bulkItems !== []) {
            // Same path as an accepted offer / bulk order: stock check, unit
            // conversion, usual recap (a quantity above stock is refused
            // again with a new offer).
            $reply = trim($reply."\n\n".$this->handleBulkOrder($bulkItems, $session)[0]);
        } elseif ($cart === []) {
            $reply .= "\n\nKeranjang sekarang kosong. Silakan sebutkan produk yang ingin dipesan.";
        } else {
            $reply .= "\n\n".$this->formatCartSummary($cart)."\n\n".$this->cartFooter($session);
        }

        // Offered products this message did not answer stay on offer.
        $stillOffered = $offeredProducts->reject(fn (Product $p) => in_array($p->id, $handledOfferIds, true));
        if ($stillOffered->isNotEmpty()) {
            $this->storeRefusedOffer($session->phone_number, array_values(array_unique(array_merge(
                $stillOffered->pluck('id')->all(),
                $this->refusedProductIds,
            ))), $offer['qty'] ?? null, $offer['unit'] ?? null);
            $reply .= "\n\nPenawaran untuk *".$stillOffered->pluck('product_name')->join(', ').'* masih berlaku — balas jumlahnya jika ingin memesan.';
        }

        return $reply;
    }

    private function isRemovalPending(WhatsAppSession $session): bool
    {
        return ($session->pending_clarification[0]['action'] ?? null) === 'remove';
    }

    /**
     * Footer under a cart recap, the same one the cart inquiry uses.
     */
    private function cartFooter(WhatsAppSession $session): string
    {
        return $session->step === 'confirm_order'
            ? 'Ketik *ya* untuk konfirmasi atau *batal* untuk membatalkan.'
            : 'Ketik *selesai* jika sudah selesai berbelanja.';
    }

    /**
     * Remove-one-item / cancel-order handling (Priority 1c.45). Returns the
     * reply, or null to let the rest of the flow handle the message.
     */
    private function handleCartRemoval(string $body, WhatsAppSession $session): ?string
    {
        $cart = array_values($session->cart ?? []);
        $parsed = $this->parseCartRemoval($body);
        $removalPending = $this->isRemovalPending($session);

        if ($cart === []) {
            if ($removalPending) {
                $session->pending_clarification = null;
                $session->save();
            }

            // Nothing to remove: an empty-cart "batal" keeps the old (GPT) path.
            return null;
        }

        if ($parsed === null) {
            // Not a cancel request — maybe the answer to "barang yang mana?".
            return $removalPending ? $this->resolveRemovalReply($body, $cart, $session) : null;
        }

        if ($parsed['names'] !== []) {
            $matches = $this->cartItemsMatching($parsed['names'], $cart);

            if (count($matches) === 1) {
                return $this->removeCartItem($matches[0], $cart, $session);
            }
            if (count($matches) > 1) {
                return $this->askWhichItemToRemove(implode(' ', $parsed['names']), $matches, $cart, $session);
            }

            // Named something that is not in the cart. Only treated as a
            // product when it looks like one; otherwise the words were just
            // chatter ("tidak jadi kayaknya") and handled as no name below.
            $named = implode(' ', $parsed['names']);
            if (preg_match('/\d/', $named) === 1 || $this->searchProduct($named)->isNotEmpty()) {
                if ($removalPending) {
                    $session->pending_clarification = null;
                    $session->save();
                }

                return "Barang *{$named}* tidak ada di keranjang.\n\n".$this->formatCartSummary($cart)."\n\n".$this->cartFooter($session);
            }
        }

        if ($parsed['cancel_all'] || $parsed['whole_order']) {
            return $this->cancelWholeOrder($session);
        }

        // "tidak jadi" / "hapus" alone: whole order or one item? Ask, and
        // read the next reply as a product name (or "batal").
        $session->pending_clarification = [[
            'action' => 'remove',
            'original' => trim($body),
            'options' => collect($cart)->map(fn ($item) => ['id' => $item['product_id'], 'name' => $item['product_name']])->all(),
        ]];
        $session->save();

        return self::UNDECIDED_CANCEL_REPLY."\n\n".$this->formatCartSummary($cart);
    }

    /**
     * The reply after "Barang yang mana?": a number (from the listed
     * options) or a product name. Anything else ends the question and goes
     * through the normal flow.
     *
     * @param  array<int, array<string, mixed>>  $cart
     */
    private function resolveRemovalReply(string $body, array $cart, WhatsAppSession $session): ?string
    {
        $options = $session->pending_clarification[0]['options'] ?? [];
        $optionIds = array_map(fn ($option) => (int) $option['id'], $options);
        $candidates = array_values(array_filter(
            array_keys($cart),
            fn (int $index) => in_array((int) $cart[$index]['product_id'], $optionIds, true)
        ));

        $matches = [];
        if (preg_match('/^\s*(\d{1,2})\s*$/', $body, $number) === 1) {
            $picked = $optionIds[(int) $number[1] - 1] ?? null;
            $matches = array_values(array_filter($candidates, fn (int $index) => (int) $cart[$index]['product_id'] === $picked));
        } else {
            $names = $this->parseCartRemoval('hapus '.$body)['names'] ?? [];
            $candidateCart = array_map(fn (int $index) => $cart[$index], $candidates);
            $matches = array_map(fn (int $position) => $candidates[$position], $this->cartItemsMatching($names, $candidateCart));
        }

        if (count($matches) === 1) {
            return $this->removeCartItem($matches[0], $cart, $session);
        }
        if (count($matches) > 1) {
            return $this->askWhichItemToRemove(trim($body), $matches, $cart, $session);
        }

        $session->pending_clarification = null;
        $session->save();

        return null;
    }

    /**
     * @param  list<int>  $matches
     * @param  array<int, array<string, mixed>>  $cart
     */
    private function askWhichItemToRemove(string $typed, array $matches, array $cart, WhatsAppSession $session): string
    {
        $options = array_map(fn (int $index) => ['id' => $cart[$index]['product_id'], 'name' => $cart[$index]['product_name']], $matches);

        $session->pending_clarification = [['action' => 'remove', 'original' => $typed, 'options' => $options]];
        $session->save();

        $list = collect($options)->values()->map(fn ($option, $i) => ($i + 1).". {$option['name']}")->join("\n");

        return "Ada beberapa barang di keranjang yang cocok dengan *{$typed}*:\n{$list}\n\nBarang yang mana yang ingin dihapus? Balas dengan nomornya (contoh: *1*) atau nama lengkapnya.";
    }

    /**
     * @param  array<int, array<string, mixed>>  $cart
     */
    private function removeCartItem(int $index, array $cart, WhatsAppSession $session): string
    {
        $removedName = $cart[$index]['product_name'];
        unset($cart[$index]);
        $cart = array_values($cart);

        $session->cart = $cart;
        if ($this->isRemovalPending($session)) {
            $session->pending_clarification = null;
        }

        if ($cart === []) {
            $session->pending_clarification = null;
            $session->step = 'chat';
            $session->save();

            return "✅ {$removedName} dihapus dari keranjang.\n\nKeranjang sekarang kosong. Silakan sebutkan produk yang ingin dipesan.";
        }

        $session->save();

        return "✅ {$removedName} dihapus dari keranjang.\n\n".$this->formatCartSummary($cart)."\n\n".$this->cartFooter($session);
    }

    /**
     * Reply to a stock-refusal offer, or null when the message isn't one (no
     * "ya"/quantity, a "tidak", several quantities, or only other product
     * names) so the normal flow handles it.
     *
     * @param  array{product_ids: list<int>, qty: ?float, unit: ?string}  $offer
     */
    private function handleRefusedOfferReply(string $body, array $offer, WhatsAppSession $session): ?string
    {
        $ids = array_map('intval', $offer['product_ids']);
        $products = Product::whereIn('id', $ids)->get()
            ->sortBy(fn ($p) => array_search($p->id, $ids))
            ->values();
        $parsed = $this->parseRefusedOfferReply($body);

        // A reply that names products must also say "ya"/"boleh"/"mau"…, so
        // "tambah my bottle 120 buah" stays a normal (adding) order.
        if ($products->isEmpty() || $parsed === null || ! ($parsed['agreeing'] || ($parsed['qty'] !== null && $parsed['names'] === []))) {
            return null;
        }

        $qty = $parsed['qty'] ?? $offer['qty'];
        $unit = $parsed['qty'] !== null ? $parsed['unit'] : $offer['unit'];

        $matchedIds = [];
        $unmatched = [];
        foreach ($parsed['names'] as $token) {
            $hits = $products->filter(fn (Product $p) => $this->offerTokenMatchesProduct($token, $p))->pluck('id')->all();
            if ($hits === []) {
                $unmatched[] = $token;
            }
            $matchedIds = array_merge($matchedIds, $hits);
        }

        // Only other product names ("mau ember 2 lusin") → a new order, unless
        // the reply opened with an explicit "ya"/"oke" → ask, don't guess.
        if ($parsed['names'] !== [] && $matchedIds === [] && ! $parsed['approved']) {
            return null;
        }

        if ($unmatched !== []) {
            $this->storeRefusedOffer($session->phone_number, $ids, $qty, $unit);
            $lines = $products->map(function (Product $p) use ($qty, $unit) {
                $applied = $this->refusedOfferQuantity($p, $qty, $unit);

                return "• *{$p->product_name}*".($applied !== null ? ' × '.$this->formatQtyUnit($applied['qty'], $applied['unit']) : ' (stok habis)');
            })->join("\n");

            return "Maaf kak, saya belum yakin produk yang dimaksud. Apakah maksudnya produk yang tadi stoknya kurang ini?\n{$lines}\n\n"
                .'Balas *ya* untuk menambahkannya ke keranjang, atau ketik nama produk lengkap beserta jumlahnya jika maksud Anda produk lain.';
        }

        $targets = $matchedIds === [] ? $products : $products->whereIn('id', array_unique($matchedIds))->values();

        // Same path as a quantity-only reply (handleQuantityOnly()): unit
        // conversion, stock check (a quantity above stock is refused again
        // with a new offer), cart line replaced, usual recap.
        $items = $targets
            ->map(fn (Product $p) => ($applied = $this->refusedOfferQuantity($p, $qty, $unit)) === null ? null : ['item' => $p->product_name] + $applied)
            ->filter()
            ->values()->all();

        if ($items === []) {
            return 'Maaf kak, stok produk tersebut sudah habis. Ada produk lain yang ingin dipesan?';
        }

        return $this->handleBulkOrder($items, $session)[0];
    }

    /**
     * Reads an offer reply: whether it agrees ("ya", "boleh", "mau", …),
     * whether it opens with an explicit yes (before any product word), the
     * single quantity + unit if any, and the remaining (product) words.
     * Null for a "tidak"/"batal" reply or one with several quantities.
     *
     * @return array{agreeing: bool, approved: bool, qty: ?float, unit: ?string, names: list<string>}|null
     */
    private function parseRefusedOfferReply(string $body): ?array
    {
        $text = mb_strtolower(trim($body));

        $quantities = [];
        preg_match_all('/(?<![\p{L}\p{N}])(\d+(?:[.,]\d+)?)\s*(\p{L}+)/u', $text, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $unit = $this->normalizeUnit($match[2]);
            if (in_array($unit, self::QUANTITY_UNITS, true)) {
                $quantities[] = ['text' => $match[0], 'qty' => (float) str_replace(',', '.', $match[1]), 'unit' => $unit];
            }
        }

        if (count($quantities) > 1) {
            return null;
        }
        if ($quantities !== []) {
            $text = str_replace($quantities[0]['text'], ' ', $text);
        }

        $agreeing = false;
        $approved = false;
        $names = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (in_array($word, self::NEGATION_WORDS, true)) {
                return null;
            }
            if (in_array($word, self::APPROVAL_WORDS, true)) {
                $agreeing = true;
                $approved = $approved || ($word !== 'mau' && $names === []);

                continue;
            }
            if (in_array($word, self::FILLER_WORDS, true) || in_array($word, self::ORDER_VERBS, true) || in_array($word, self::OFFER_LINK_WORDS, true)) {
                continue;
            }
            $names[] = $word;
        }

        return [
            'agreeing' => $agreeing,
            'approved' => $approved,
            'qty' => $quantities[0]['qty'] ?? null,
            'unit' => $quantities[0]['unit'] ?? null,
            'names' => $names,
        ];
    }

    /**
     * Whether a word from an offer reply names this (refused) product. Looser
     * than isTypoOf() — "bsi rurup" → BASI TUTUP BULAT — which is only safe
     * because it is checked against the one or few products just refused:
     * numbers exact, ≤4-letter words 1 typo, longer words 2 typos or a
     * prefix of at least 3 letters.
     */
    private function offerTokenMatchesProduct(string $token, Product $product): bool
    {
        $nameWords = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($product->product_name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        foreach ($nameWords as $word) {
            if ($token === $word) {
                return true;
            }
            if (ctype_digit($token) || ctype_digit($word) || mb_strlen($token) < 3 || mb_strlen($word) < 3) {
                continue;
            }
            if (str_starts_with($word, $token) || levenshtein($token, $word) <= (mb_strlen($word) <= 4 ? 1 : 2)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The quantity to order for an accepted offer: the one asked (still
     * stock-checked by handleBulkOrder()), or the offered whole stock when
     * the reply was only "ya". Null when the product is out of stock.
     *
     * @return array{qty: float, unit: string}|null
     */
    private function refusedOfferQuantity(Product $product, ?float $qty, ?string $unit): ?array
    {
        $max = $this->maxOrderableQuantity($product);
        if ($max === null) {
            return null;
        }

        if ($qty === null || $qty <= 0) {
            return ['qty' => $max['qty'], 'unit' => $this->normalizeUnit($max['unit'], $product)];
        }

        return ['qty' => $qty, 'unit' => $this->normalizeUnit((string) ($unit ?? $product->sale_unit), $product)];
    }

    /**
     * The whole stock as an order quantity: whole sale units when there is
     * at least one ("30 Lusin"), otherwise the loose pieces ("10 buah").
     */
    private function maxOrderableQty(Product $product): ?string
    {
        $max = $this->maxOrderableQuantity($product);

        return $max === null ? null : $this->formatQtyUnit($max['qty'], $max['unit']);
    }

    /**
     * @return array{qty: float, unit: string}|null
     */
    private function maxOrderableQuantity(Product $product): ?array
    {
        $stock = (float) $product->stock;
        $factor = UnitConverter::toBaseUnit(1, (string) ($product->sale_unit ?: 'Buah'), $product);

        if ($stock <= 0 || $factor <= 0) {
            return null;
        }

        $wholeUnits = floor(round($stock / $factor, 6));
        if ($wholeUnits >= 1) {
            return ['qty' => $wholeUnits, 'unit' => (string) ($product->sale_unit ?: 'Buah')];
        }

        return ['qty' => $stock, 'unit' => 'buah'];
    }

    private function formatQtyUnit(float $qty, string $unit): string
    {
        $qtyText = fmod($qty, 1) === 0.0 ? (string) (int) $qty : str_replace('.', ',', rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.'));

        return $qtyText.' '.ucfirst(strtolower($unit));
    }

    private function formatCartSummary(array $cart): string
    {
        $total = collect($cart)->sum('subtotal');
        $itemList = collect($cart)
            ->map(function ($i) {
                $qty = (fmod((float) $i['qty'], 1) === 0.0) ? (int) $i['qty'] : $i['qty'];
                $unit = ucfirst(strtolower((string) ($i['unit'] ?? '')));

                return "- {$i['product_name']}: {$qty} {$unit} — Rp".number_format($i['subtotal'], 0, ',', '.');
            })
            ->join("\n");

        return "🛒 *Ringkasan Pesanan:*\n{$itemList}\n\n💰 *Total: Rp".number_format($total, 0, ',', '.').'*';
    }

    // ─── Send helpers ─────────────────────────────────────────────────────────

    /**
     * Whether the provider accepted the message (Twilio throws on failure,
     * so reaching the end counts as sent).
     */
    private function sendMessage(string $to, string $body, ?string $mediaUrl = null): bool
    {
        $provider = env('WHATSAPP_PROVIDER', 'twilio');

        if ($provider === 'fonnte') {
            return $this->sendViaFonnte($to, $body, $mediaUrl);
        }
        if ($provider === 'meta') {
            return $this->sendViaMeta($to, $body, $mediaUrl);
        }

        $this->sendViaTwilio($to, $body, $mediaUrl);

        return true;
    }

    private function sendViaFonnte(string $to, string $body, ?string $mediaUrl = null): bool
    {
        // Fonnte's "target" is the bare number (62xxx), no whatsapp:/+ prefix —
        // same normalized $to format every provider's send method receives.
        $target = preg_replace('/^whatsapp:\+?/', '', $to);

        $payload = [
            'target' => $target,
            'message' => $body,
        ];

        if ($mediaUrl) {
            $payload['url'] = $mediaUrl;
        }

        try {
            $response = Http::asForm()
                ->withHeaders(['Authorization' => config('services.fonnte.token')])
                ->timeout(15)
                ->connectTimeout(10)
                // One retry after a transient network/timeout failure only —
                // never retries on a 4xx/5xx response from Fonnte itself.
                ->retry(2, 500, fn ($e) => $e instanceof ConnectionException)
                ->post('https://api.fonnte.com/send', $payload);

            // Fonnte also answers HTTP 200 with {"status": false, "reason": …}
            // when it did not send (device disconnected, invalid target…).
            if (! $response->successful() || $response->json('status') === false) {
                Log::error('Fonnte send failed', [
                    'to' => $target,
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                return false;
            }

            return true;
        } catch (ConnectionException $e) {
            Log::error('Fonnte send failed: connection error after retry', [
                'to' => $target,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    private function sendViaTwilio(string $to, string $body, ?string $mediaUrl = null): void
    {
        $twilio = new Client(env('TWILIO_SID'), env('TWILIO_TOKEN'));
        $from = env('TWILIO_WHATSAPP_FROM');

        // Split long messages at newlines to stay under Twilio's 1600-char limit
        if (strlen($body) > 1500 && ! $mediaUrl) {
            foreach ($this->splitMessage($body) as $chunk) {
                $twilio->messages->create($to, ['from' => $from, 'body' => $chunk]);
            }

            return;
        }

        $params = ['from' => $from, 'body' => $body];

        if ($mediaUrl) {
            $params['mediaUrl'] = [$mediaUrl];
        }

        $twilio->messages->create($to, $params);
    }

    private function splitMessage(string $body, int $limit = 1500): array
    {
        $lines = explode("\n", $body);
        $chunks = [];
        $current = '';

        foreach ($lines as $line) {
            $candidate = $current === '' ? $line : $current."\n".$line;

            if (strlen($candidate) > $limit) {
                if ($current !== '') {
                    $chunks[] = $current;
                }
                // Single line longer than limit — hard-cut it
                $current = strlen($line) > $limit
                    ? substr($line, 0, $limit)
                    : $line;
            } else {
                $current = $candidate;
            }
        }

        if ($current !== '') {
            $chunks[] = $current;
        }

        return $chunks ?: [$body];
    }

    private function sendViaMeta(string $to, string $body, ?string $mediaUrl = null): bool
    {
        $phone = preg_replace('/^whatsapp:\+?/', '', $to);
        $phoneNumberId = env('META_PHONE_NUMBER_ID');
        $accessToken = env('META_ACCESS_TOKEN');

        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $phone,
        ];

        if ($mediaUrl) {
            $payload['type'] = 'image';
            $payload['image'] = ['link' => $mediaUrl, 'caption' => $body];
        } else {
            $payload['type'] = 'text';
            $payload['text'] = ['body' => $body];
        }

        return Http::withToken($accessToken)
            ->post("https://graph.facebook.com/v18.0/{$phoneNumberId}/messages", $payload)
            ->successful();
    }

    // ─── Incoming message parsers ─────────────────────────────────────────────

    private function parseIncoming(Request $request): array
    {
        if ($request->input('object') === 'whatsapp_business_account') {
            return $this->parseMetaIncoming($request);
        }
        if ($request->has('sender') || $request->has('device')) {
            return $this->parseFonnteIncoming($request);
        }

        return $this->parseTwilioIncoming($request);
    }

    // Fonnte's WhatsApp buttons stopped working platform-wide when WhatsApp
    // changed how it verifies button senders (May 2023) — Fonnte no longer
    // maintains the feature. The webhook still always sends a "text" field,
    // but for an ordinary (non-button) message it's just this literal
    // sentinel, never the customer's actual message.
    private const FONNTE_NON_BUTTON_TEXT = 'non-button message';

    // For a voice note, photo, sticker etc. Fonnte doesn't leave "message"
    // empty — it sends this literal sentinel instead (seen in production logs).
    private const FONNTE_NON_TEXT_MESSAGE = 'non-text message';

    private function parseFonnteIncoming(Request $request): array
    {
        $sender = $request->input('sender');

        if (! $sender) {
            return [null, ''];
        }

        // Normalize to the same 'whatsapp:+62xxx' shape every other provider's
        // parser produces, so WhatsAppSession lookups stay provider-agnostic.
        $digits = preg_replace('/\D/', '', (string) $sender);
        $from = 'whatsapp:+'.$digits;

        // "text" only carries real content for an actual button/list reply —
        // otherwise it's always the "non-button message" placeholder, so it
        // must be ignored in that case and "message" used instead.
        $text = trim((string) $request->input('text', ''));
        $isRealButton = $text !== '' && strtolower($text) !== self::FONNTE_NON_BUTTON_TEXT;
        $body = $isRealButton ? $text : trim((string) $request->input('message', ''));

        // Voice note/photo/sticker: "message" is the placeholder, not content.
        if (strtolower($body) === self::FONNTE_NON_TEXT_MESSAGE) {
            $body = '';
        }

        if (trim((string) $body) !== '') {
            return [$from, (string) $body];
        }

        // Non-text message (voice note, photo, sticker…). The exact media
        // field names aren't confirmed yet, so the raw payload is logged to
        // pin them down.
        Log::info('Fonnte media payload', ['payload' => $request->except(['token'])]);

        $audioUrl = $this->findFonnteAudioUrl($request);
        if ($audioUrl === null) {
            // A photo may be a transfer receipt for a pending order; anything
            // else (sticker, document…) keeps the generic unsupported reply.
            $imageUrl = $this->findFonnteImageUrl($request);
            if ($imageUrl !== null && $this->handleTransferProof($from, $imageUrl)) {
                return [null, ''];
            }

            return [$from, ''];
        }

        $transcribed = $this->transcribeFonnteVoiceNote($audioUrl, $this->fonnteMediaExtension($request, $audioUrl));
        if ($transcribed === null) {
            $this->sendMessage($from, self::VOICE_NOTE_FAILED_REPLY);

            return [null, ''];
        }

        Log::info('[Voice Note Fonnte] Transcribed', ['from' => $from, 'text' => $transcribed]);

        return [$from, self::VOICE_NOTE_PREFIX.$transcribed];
    }

    /**
     * First http(s) URL in one of the Fonnte media fields, provided it isn't
     * clearly a non-audio file (photo, sticker, document). A URL with no
     * recognizable extension is still tried as audio.
     */
    private function findFonnteAudioUrl(Request $request): ?string
    {
        // An explicit non-audio type wins over the "no extension = try as
        // audio" fallback below, so a photo is never sent to Whisper.
        if (in_array(strtolower(trim((string) $request->input('type', ''))), ['image', 'sticker', 'video', 'document'], true)) {
            return null;
        }

        // A file named "Screenshot ….png" is a photo even when its URL has no extension.
        if (in_array(strtolower(pathinfo(trim((string) $request->input('filename', '')), PATHINFO_EXTENSION)), self::IMAGE_EXTENSIONS, true)) {
            return null;
        }

        foreach (self::FONNTE_MEDIA_FIELDS as $field) {
            $value = $request->input($field);
            if (! is_string($value) || ! str_contains($value, 'http')) {
                continue;
            }

            $extension = $this->fonnteMediaExtension($request, $value);

            return ($extension === null || in_array($extension, self::AUDIO_EXTENSIONS, true)) ? $value : null;
        }

        return null;
    }

    /**
     * Reference of a photo: the first http(s) URL in the Fonnte media fields
     * when Fonnte's "type" field says "image", or — no type, or a "document"
     * (a screenshot sent as a file) — the file is a photo format going by the
     * "extension" field, the URL or the "filename" field. Without any URL
     * the file name is the reference. Null for anything else.
     */
    private function findFonnteImageUrl(Request $request): ?string
    {
        $type = strtolower(trim((string) $request->input('type', '')));
        if (! in_array($type, ['', 'image', 'document'], true)) {
            return null;
        }

        $url = collect(self::FONNTE_MEDIA_FIELDS)
            ->map(fn (string $field) => $request->input($field))
            ->first(fn ($value) => is_string($value) && str_contains($value, 'http'));
        $filename = trim((string) $request->input('filename', ''));

        $extension = $url !== null ? $this->fonnteMediaExtension($request, $url) : null;
        if ($extension === null && $filename !== '') {
            $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION)) ?: null;
        }
        if ($extension === null) {
            $extension = strtolower(ltrim(trim((string) $request->input('extension', '')), '.')) ?: null;
        }

        $isImage = $type === 'image' || in_array($extension, self::IMAGE_EXTENSIONS, true);
        if (! $isImage) {
            return null;
        }

        if ($url !== null) {
            return $url;
        }

        return $filename !== '' ? 'fonnte-file:'.$filename : null;
    }

    /**
     * Treats a photo as a transfer receipt when the sender has an unpaid
     * bank-transfer order: appends a timestamped line to that sale's notes,
     * acknowledges the customer and optionally pings the owner. The image
     * itself is never downloaded or read. Returns false (caller falls back
     * to the generic reply) when no such order exists.
     *
     * Idempotent per image URL, so a duplicated webhook adds nothing twice.
     */
    private function handleTransferProof(string $from, string $imageUrl): bool
    {
        // Customers from the chatbot store "whatsapp:+62…"; ones typed in by
        // staff may use "+62…", "62…" or "08…".
        $digits = preg_replace('/\D/', '', $from);
        $phoneVariants = [$from, '+'.$digits, $digits, '0'.substr($digits, 2)];

        $sale = Sale::whereIn('customer_id', Customer::whereIn('phone', $phoneVariants)->select('id'))
            ->where('payment_status', 'Belum Bayar')
            // "Transfer Bank" from the chatbot, "Transfer" from the toko/admin forms.
            ->whereIn('payment_method', ['Transfer Bank', 'Transfer'])
            ->latest('sale_id')
            ->first();

        if (! $sale) {
            return false;
        }

        $invoiceNo = 'INV-'.str_pad((string) $sale->sale_id, 6, '0', STR_PAD_LEFT);
        Log::info('Transfer proof image received', ['from' => $from, 'sale_id' => $sale->sale_id, 'invoice' => $invoiceNo, 'image_url' => $imageUrl]);

        $proofKey = 'whatsapp:transfer-proof:'.sha1($imageUrl);
        if (! Cache::add($proofKey, $sale->sale_id, now()->addDays(30))) {
            // Already noted (and the owner already pinged): nothing is
            // recorded again, but the customer still gets the confirmation.
            Log::info('Transfer proof already recorded, ignoring duplicate', ['from' => $from, 'sale_id' => $sale->sale_id]);
            $this->sendMessage($from, self::TRANSFER_PROOF_REPLY);

            return true;
        }

        $line = 'Bukti transfer dikirim '.now()->toWib()->format('d/m/Y H:i').' WIB';
        $sale->notes = $sale->notes ? $sale->notes."\n".$line : $line;
        try {
            $sale->save();
        } catch (\Throwable $e) {
            // Let a webhook retry record it instead of treating it as a duplicate.
            Cache::forget($proofKey);

            throw $e;
        }

        // The note on the sale (shown on the dashboard) is the record; the
        // owner's WhatsApp ping is best-effort and never changes the reply.
        $owner = trim((string) config('services.shop.owner_whatsapp'));
        if ($owner === '') {
            Log::warning('Transfer proof: owner not notified, SHOP_OWNER_WHATSAPP is empty', ['from' => $from, 'sale_id' => $sale->sale_id]);
        } elseif (! $this->sendMessage($owner, "Bukti transfer masuk dari {$digits} untuk invoice {$invoiceNo}.")) {
            Log::warning('Transfer proof: owner notification failed', ['from' => $from, 'sale_id' => $sale->sale_id]);
        }

        $this->sendMessage($from, self::TRANSFER_PROOF_REPLY);

        return true;
    }

    /**
     * Lower-case media extension, from Fonnte's "extension" field or else the URL path.
     */
    private function fonnteMediaExtension(Request $request, string $url): ?string
    {
        $extension = strtolower(ltrim(trim((string) $request->input('extension', '')), '.'));
        if ($extension === '') {
            $extension = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
        }

        return $extension === '' ? null : $extension;
    }

    /**
     * Download a Fonnte voice note (public URL — no auth, unlike Twilio's
     * media) and transcribe it with Whisper. Returns null on any failure.
     */
    private function transcribeFonnteVoiceNote(string $url, ?string $extension = null): ?string
    {
        $fileExtension = in_array($extension, self::WHISPER_FILE_EXTENSIONS, true) ? $extension : 'ogg';
        $tempPath = storage_path('app/temp/voice_fonnte_'.uniqid().'.'.$fileExtension);
        $handle = null;

        try {
            // Not Storage::makeDirectory(): the local disk root is
            // storage/app/private, but the file is written to storage/app/temp.
            File::ensureDirectoryExists(dirname($tempPath));

            $response = Http::timeout(30)->get($url);

            if (! $response->successful()) {
                Log::error('Fonnte voice note download failed', ['url' => $url, 'status' => $response->status()]);

                return null;
            }

            file_put_contents($tempPath, $response->body());
            $handle = fopen($tempPath, 'r');

            $result = OpenAI::audio()->transcribe([
                'model' => 'whisper-1',
                'file' => $handle,
                'language' => 'id',
            ]);

            $text = trim((string) $result->text);
            if ($text === '') {
                Log::error('Fonnte Whisper transcription empty', ['url' => $url]);

                return null;
            }

            return $text;
        } catch (\Throwable $e) {
            Log::error('Fonnte Whisper transcription failed', ['url' => $url, 'error' => $e->getMessage()]);

            return null;
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
            if (file_exists($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    /**
     * Whisper ends short utterances with punctuation ("Ya.", "Transfer!"),
     * which would break exact matches like isConfirmation(). Trailing
     * question marks are kept since isLikelyNonInput() relies on them.
     */
    private function normalizeVoiceTranscript(string $text): string
    {
        return rtrim(trim($text), " \t\n\r\0\x0B.,!");
    }

    private function parseTwilioIncoming(Request $request): array
    {
        $from = $request->input('From');
        $body = $request->input('Body', '');
        $mediaUrl = $request->input('MediaUrl0');
        $mediaType = $request->input('MediaContentType0', '');

        if ($mediaUrl && (str_contains($mediaType, 'audio') || str_contains($mediaType, 'ogg'))) {
            $transcribed = $this->transcribeVoiceNote($mediaUrl);

            if ($transcribed === null) {
                $this->sendMessage($from, 'Maaf, kami tidak dapat memproses pesan suara Anda. Silakan kirim pesan teks.');

                return [null, ''];
            }

            Log::info('[Voice Note] Transcribed', ['from' => $from, 'text' => $transcribed]);
            $body = '[Voice Note] '.$transcribed;
        }

        return [$from, $body];
    }

    private function parseMetaIncoming(Request $request): array
    {
        $value = $request->input('entry.0.changes.0.value', []);
        $message = data_get($value, 'messages.0');

        if (! $message) {
            return [null, ''];
        }

        $from = 'whatsapp:+'.$message['from'];
        $type = $message['type'] ?? 'text';
        $body = '';

        if ($type === 'text') {
            $body = data_get($message, 'text.body', '');
        } elseif ($type === 'audio') {
            $mediaId = data_get($message, 'audio.id');
            $transcribed = $mediaId ? $this->transcribeMetaVoiceNote($mediaId) : null;

            if ($transcribed === null) {
                $this->sendMessage($from, 'Maaf, kami tidak dapat memproses pesan suara Anda. Silakan kirim pesan teks.');

                return [null, ''];
            }

            Log::info('[Voice Note Meta] Transcribed', ['from' => $from, 'text' => $transcribed]);
            $body = '[Voice Note] '.$transcribed;
        }

        return [$from, $body];
    }

    private function transcribeMetaVoiceNote(string $mediaId): ?string
    {
        try {
            Storage::makeDirectory('temp');
            $tempPath = storage_path('app/temp/voice_'.uniqid().'.ogg');
            $accessToken = env('META_ACCESS_TOKEN');

            $urlResponse = Http::withToken($accessToken)
                ->get("https://graph.facebook.com/v18.0/{$mediaId}");

            if (! $urlResponse->successful()) {
                Log::error('Meta media URL fetch failed', ['media_id' => $mediaId]);

                return null;
            }

            $audioResponse = Http::withToken($accessToken)->get($urlResponse->json('url'));

            if (! $audioResponse->successful()) {
                Log::error('Meta audio download failed', ['media_id' => $mediaId]);

                return null;
            }

            file_put_contents($tempPath, $audioResponse->body());

            $result = OpenAI::audio()->transcribe([
                'model' => 'whisper-1',
                'file' => fopen($tempPath, 'r'),
                'language' => 'id',
            ]);

            @unlink($tempPath);

            return trim($result->text);

        } catch (\Throwable $e) {
            Log::error('Meta Whisper transcription failed', ['error' => $e->getMessage()]);
            if (isset($tempPath) && file_exists($tempPath)) {
                @unlink($tempPath);
            }

            return null;
        }
    }
}
