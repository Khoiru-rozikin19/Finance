<?php

namespace App\Services;

use App\Models\Transaction;
use App\Models\User;
use App\Models\WhatsappSetting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Throwable;

class AiParserService
{
    private ?string $lastError = null;

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    /**
     * Classify and process natural Indonesian messages or receipt images via Gemini / Groq.
     * Returns either:
     *  - ['intent' => 'transaction', 'payload' => [...]]
     *  - ['intent' => 'reply', 'reply' => '...']
     *
     * @return array<string, mixed>|null
     */
    public function parse(
        User $user,
        WhatsappSetting $setting,
        string $text,
        ?string $imageBase64 = null,
        string $mimeType = 'image/jpeg'
    ): ?array {
        $this->lastError = null;

        if (! $setting->ai_enabled) {
            $this->lastError = 'AI belum diaktifkan.';

            return null;
        }

        if (empty($setting->ai_api_key) || $setting->ai_provider === 'none') {
            $this->lastError = 'API Key atau provider AI belum diisi.';

            return null;
        }

        $wallets = $user->wallets()->where('is_active', true)->get();
        if ($wallets->isEmpty()) {
            $this->lastError = 'Belum ada dompet aktif di database.';

            return null;
        }

        $walletsPrompt = $wallets
            ->map(fn ($w) => "- id={$w->id}, name=\"{$w->name}\", saldo=Rp ".number_format($w->balance, 0, ',', '.').', aliases='.implode(',', $w->aliases ?? []).', server='.($w->is_server_balance ? 'yes' : 'no'))
            ->implode("\n");

        $categoriesPrompt = $user->categories()
            ->get()
            ->map(fn ($c) => "- id={$c->id}, name=\"{$c->name}\", scope={$c->scope}, type={$c->type}")
            ->implode("\n");

        $financeContextPrompt = $this->buildFinanceContextSummary($user);
        $defaultWalletId = ($wallets->firstWhere('type', 'cash') ?? $wallets->first())->id;

        $systemInstruction = <<<PROMPT
Kamu adalah *FinBot AI*, asisten keuangan pribadi, pembukuan konter pulsa, sekaligus asisten chatbot serbaguna milik {$user->name} di WhatsApp.

Analisis pesan user (dan foto struk jika ada), lalu kembalikan HANYA JSON valid (tanpa markdown codefence):

1. Jika pesan adalah CATATAN TRANSAKSI BARU yang benar-benar terjadi (atau foto struk belanja/pembayaran):
{
  "intent": "transaction",
  "scope": "pribadi" | "konter",
  "type": "sale" | "expense" | "income" | "transfer",
  "title": "ringkasan transaksi singkat max 60 karakter",
  "amount": integer rupiah positif (harga jual untuk sale, nominal utama untuk lainnya),
  "cost_amount": integer rupiah >= 0 (khusus type "sale" konter jika ada modal server; selain itu 0),
  "wallet_id": integer dari daftar dompet di bawah,
  "target_wallet_id": integer atau null (wajib untuk "transfer"; opsional dompet server untuk "sale"),
  "category_id": integer atau null dari daftar kategori di bawah
}
Catatan pembeda ruang & saldo:
- Bayar listrik rumah/makan/belanja pribadi => scope "pribadi", type "expense".
- Penjualan pulsa/token dari server => scope "konter", type "sale", wallet_id = dompet penerima bayar, target_wallet_id = dompet server modal.
- Jual saldo e-wallet/bank ke pelanggan atau tarik tunai (misal "jual dana 15k masuk ke cash untung 3k" atau "pelanggan isi dana 15rb bayar tunai 18rb") => scope "konter", type "sale", wallet_id = dompet PENERIMA uang (misal Cash), target_wallet_id = dompet ASAL MODAL yang berkurang (misal DANA), amount = 18000 (total diterima), cost_amount = 15000 (modal keluar).

2. Jika pesan adalah PERTANYAAN TENTANG LAPORAN/DATA KEUANGAN atau OBROLAN/PERTANYAAN UMUM (seperti bertanya ke Gemini):
{
  "intent": "reply",
  "reply": "jawaban bahasa Indonesia yang ramah, ringkas, akurat sesuai DATA KEUANGAN USER di bawah (jika bertanya soal keuangan), atau jawab layaknya asisten Gemini yang membantu (jika pertanyaan umum). Gunakan format WhatsApp (*tebal*, baris rapi, hindari heading ###)."
}

Daftar Dompet Aktif:
{$walletsPrompt}

Daftar Kategori:
{$categoriesPrompt}

{$financeContextPrompt}
PROMPT;

        $decoded = null;
        if ($setting->ai_provider === 'gemini') {
            $decoded = $this->callGemini($setting, $systemInstruction, $text, $imageBase64, $mimeType);
        } elseif ($setting->ai_provider === 'groq') {
            if ($imageBase64 !== null) {
                $this->lastError = 'Groq tidak mendukung foto struk; pilih provider Google Gemini.';

                return null;
            }
            $decoded = $this->callGroq($setting, $systemInstruction, $text);
        }

        if ($decoded === null) {
            return null;
        }

        $intent = (string) ($decoded['intent'] ?? '');

        if ($intent === 'reply' || (! empty($decoded['reply']) && empty($decoded['amount']))) {
            $replyText = trim((string) ($decoded['reply'] ?? ''));
            if ($replyText === '') {
                $this->lastError = 'AI tidak mengembalikan isi jawaban.';

                return null;
            }

            return [
                'intent' => 'reply',
                'reply' => $replyText,
            ];
        }

        if (empty($decoded['amount']) || (int) $decoded['amount'] <= 0) {
            $this->lastError = 'AI tidak menemukan nominal transaksi maupun balasan chat.';

            return null;
        }

        // Normalize transaction payload safely
        $scope = in_array($decoded['scope'] ?? '', ['pribadi', 'konter'], true) ? $decoded['scope'] : 'pribadi';
        $type = in_array($decoded['type'] ?? '', ['sale', 'expense', 'income', 'transfer'], true) ? $decoded['type'] : 'expense';
        $walletId = (int) ($decoded['wallet_id'] ?? 0);
        if (! $wallets->contains('id', $walletId)) {
            $walletId = $defaultWalletId;
        }

        $targetWalletId = ! empty($decoded['target_wallet_id']) ? (int) $decoded['target_wallet_id'] : null;
        if ($targetWalletId && ! $wallets->contains('id', $targetWalletId)) {
            $targetWalletId = null;
        }

        $categoryId = ! empty($decoded['category_id']) ? (int) $decoded['category_id'] : null;
        if ($categoryId && ! $user->categories()->whereKey($categoryId)->exists()) {
            $categoryId = null;
        }

        return [
            'intent' => 'transaction',
            'payload' => [
                'scope' => $scope,
                'type' => $type,
                'title' => mb_substr(trim((string) ($decoded['title'] ?? 'Transaksi WA AI')), 0, 120),
                'amount' => (int) $decoded['amount'],
                'cost_amount' => $type === 'sale' ? max(0, (int) ($decoded['cost_amount'] ?? 0)) : 0,
                'wallet_id' => $walletId,
                'target_wallet_id' => $targetWalletId,
                'category_id' => $categoryId,
            ],
        ];
    }

    private function buildFinanceContextSummary(User $user): string
    {
        $now = CarbonImmutable::now();
        $todayStart = $now->startOfDay();
        $monthStart = $now->startOfMonth();

        $monthTx = $user->transactions()
            ->with(['category', 'wallet'])
            ->where('transacted_at', '>=', $monthStart)
            ->latest('transacted_at')
            ->get();

        $todayTx = $monthTx->filter(fn (Transaction $t) => $t->transacted_at->greaterThanOrEqualTo($todayStart));

        $todayOmzet = (int) $todayTx->where('scope', 'konter')->whereIn('type', ['sale', 'income'])->sum('amount');
        $todayProfit = (int) $todayTx->where('type', 'sale')->sum(fn (Transaction $t) => $t->profitAmount())
            + (int) $todayTx->where('scope', 'konter')->where('type', 'income')->sum('amount')
            - (int) $todayTx->where('scope', 'konter')->where('type', 'expense')->sum('amount');
        $todayPribadi = (int) $todayTx->where('scope', 'pribadi')->where('type', 'expense')->sum('amount');

        $monthOmzet = (int) $monthTx->where('scope', 'konter')->whereIn('type', ['sale', 'income'])->sum('amount');
        $monthProfit = (int) $monthTx->where('type', 'sale')->sum(fn (Transaction $t) => $t->profitAmount())
            + (int) $monthTx->where('scope', 'konter')->where('type', 'income')->sum('amount')
            - (int) $monthTx->where('scope', 'konter')->where('type', 'expense')->sum('amount');
        $monthPribadi = (int) $monthTx->where('scope', 'pribadi')->where('type', 'expense')->sum('amount');

        $topExpenses = $monthTx->where('type', 'expense')
            ->groupBy(fn (Transaction $t) => $t->category?->name ?? 'Lainnya')
            ->map(fn ($items) => (int) $items->sum('amount'))
            ->sortDesc()
            ->take(5)
            ->map(fn ($amt, $cat) => "- {$cat}: Rp ".number_format($amt, 0, ',', '.'))
            ->implode("\n");

        $budgetsText = $user->budgets()
            ->with('category')
            ->where('month', $now->format('Y-m'))
            ->get()
            ->map(function ($b) use ($monthTx) {
                $spent = (int) $monthTx->where('type', 'expense')->where('category_id', $b->category_id)->sum('amount');
                $name = $b->category?->name ?? '-';

                return "- {$name}: terpakai Rp ".number_format($spent, 0, ',', '.').' / batas Rp '.number_format($b->limit_amount, 0, ',', '.');
            })
            ->implode("\n");

        $recentText = $monthTx->take(10)
            ->map(fn (Transaction $t) => '- ['.$t->transacted_at->format('d/m H:i')."] ({$t->scope}/{$t->type}) {$t->title}: Rp ".number_format($t->amount, 0, ',', '.').($t->type === 'sale' ? ' modal '.number_format($t->cost_amount, 0, ',', '.') : '').' ['.($t->wallet?->name ?? '-').']')
            ->implode("\n");

        return <<<CTX
DATA KEUANGAN USER SAAT INI ({$now->format('d M Y H:i')} WIB):
Hari ini: Omzet Konter Rp {$this->fmt($todayOmzet)} | Laba Bersih Konter Rp {$this->fmt($todayProfit)} | Pengeluaran Pribadi Rp {$this->fmt($todayPribadi)}
Bulan {$now->translatedFormat('F Y')}: Omzet Konter Rp {$this->fmt($monthOmzet)} | Laba Bersih Konter Rp {$this->fmt($monthProfit)} | Pengeluaran Pribadi Rp {$this->fmt($monthPribadi)}

Pengeluaran Terbesar Bulan Ini:
{$topExpenses}

Status Anggaran Bulan Ini:
{$budgetsText}

10 Transaksi Terakhir:
{$recentText}
CTX;
    }

    private function fmt(int $amount): string
    {
        return number_format($amount, 0, ',', '.');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function callGemini(
        WhatsappSetting $setting,
        string $instruction,
        string $text,
        ?string $imageBase64,
        string $mimeType
    ): ?array {
        $model = $setting->ai_model ?: 'gemini-3.5-flash-lite';
        $apiKey = trim((string) $setting->ai_api_key);
        $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key=".urlencode($apiKey);

        $parts = [
            ['text' => $instruction."\n\nPesan user: ".($text !== '' ? $text : 'Baca foto struk ini')],
        ];

        if ($imageBase64 !== null && $imageBase64 !== '') {
            $parts[] = [
                'inline_data' => [
                    'mime_type' => $mimeType,
                    'data' => $imageBase64,
                ],
            ];
        }

        try {
            $response = Http::timeout(25)->post($endpoint, [
                'contents' => [['parts' => $parts]],
                'generationConfig' => [
                    'responseMimeType' => 'application/json',
                    'temperature' => 0.3,
                ],
            ]);
        } catch (Throwable $e) {
            $this->lastError = 'Gagal terhubung ke API Gemini: '.$e->getMessage();

            return null;
        }

        if (! $response->successful()) {
            $apiMessage = (string) data_get($response->json(), 'error.message', $response->reason());
            $this->lastError = "Gemini HTTP {$response->status()}: ".mb_substr($apiMessage, 0, 160);

            return null;
        }

        $rawText = (string) data_get($response->json(), 'candidates.0.content.parts.0.text', '');

        return $this->decodeJsonPayload($rawText);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function callGroq(WhatsappSetting $setting, string $instruction, string $text): ?array
    {
        $model = $setting->ai_model ?: 'llama-3.3-70b-versatile';

        try {
            $response = Http::timeout(20)
                ->withToken(trim((string) $setting->ai_api_key))
                ->post('https://api.groq.com/openai/v1/chat/completions', [
                    'model' => $model,
                    'temperature' => 0.3,
                    'response_format' => ['type' => 'json_object'],
                    'messages' => [
                        ['role' => 'system', 'content' => $instruction],
                        ['role' => 'user', 'content' => $text],
                    ],
                ]);
        } catch (Throwable $e) {
            $this->lastError = 'Gagal terhubung ke API Groq: '.$e->getMessage();

            return null;
        }

        if (! $response->successful()) {
            $apiMessage = (string) data_get($response->json(), 'error.message', $response->reason());
            $this->lastError = "Groq HTTP {$response->status()}: ".mb_substr($apiMessage, 0, 160);

            return null;
        }

        $rawText = (string) data_get($response->json(), 'choices.0.message.content', '');

        return $this->decodeJsonPayload($rawText);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeJsonPayload(string $raw): ?array
    {
        $cleaned = trim($raw);
        $cleaned = preg_replace('/^```(?:json)?\s*|\s*```$/m', '', $cleaned) ?? $cleaned;
        $decoded = json_decode(trim($cleaned), true);

        if (! is_array($decoded)) {
            $this->lastError = 'Respons AI bukan JSON valid.';

            return null;
        }

        if (isset($decoded[0]) && is_array($decoded[0])) {
            $decoded = $decoded[0];
        }

        if (isset($decoded['error'])) {
            return null;
        }

        return $decoded;
    }
}
