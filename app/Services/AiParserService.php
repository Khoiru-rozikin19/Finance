<?php

namespace App\Services;

use App\Models\User;
use App\Models\WhatsappSetting;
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
     * Parse natural Indonesian text or a receipt image using configured cloud AI (Gemini or Groq).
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
            ->map(fn ($w) => "- id={$w->id}, name=\"{$w->name}\", aliases=".implode(',', $w->aliases ?? []).', server='.($w->is_server_balance ? 'yes' : 'no'))
            ->implode("\n");

        $categoriesPrompt = $user->categories()
            ->get()
            ->map(fn ($c) => "- id={$c->id}, name=\"{$c->name}\", scope={$c->scope}, type={$c->type}")
            ->implode("\n");

        $defaultWalletId = ($wallets->firstWhere('type', 'cash') ?? $wallets->first())->id;

        $systemInstruction = <<<PROMPT
Kamu adalah parser transaksi keuangan pribadi & usaha konter pulsa berbahasa Indonesia.
Kembalikan HANYA JSON valid (tanpa markdown codefence) dengan struktur:
{
  "scope": "pribadi" | "konter",
  "type": "sale" | "expense" | "income" | "transfer",
  "title": "ringkasan transaksi singkat max 60 karakter",
  "amount": integer rupiah positif (harga jual untuk sale, nominal utama untuk lainnya),
  "cost_amount": integer rupiah >= 0 (khusus untuk type "sale", misal modal server pulsa; selain itu 0),
  "wallet_id": integer dari daftar dompet di bawah,
  "target_wallet_id": integer atau null (wajib untuk "transfer"; opsional dompet server untuk "sale"),
  "category_id": integer atau null dari daftar kategori di bawah
}
Jika pesan bukan transaksi keuangan dan tidak mengandung nominal yang jelas, kembalikan {"error": "not_a_transaction"}.

Daftar Dompet Aktif:
{$walletsPrompt}

Daftar Kategori:
{$categoriesPrompt}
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

        // Normalize fields safely so downstream LedgerService never fails on minor AI formatting quirks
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
            'scope' => $scope,
            'type' => $type,
            'title' => mb_substr(trim((string) ($decoded['title'] ?? 'Transaksi WA AI')), 0, 120),
            'amount' => (int) $decoded['amount'],
            'cost_amount' => $type === 'sale' ? max(0, (int) ($decoded['cost_amount'] ?? 0)) : 0,
            'wallet_id' => $walletId,
            'target_wallet_id' => $targetWalletId,
            'category_id' => $categoryId,
        ];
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
            ['text' => $instruction."\n\nPesan/Keterangan user: ".($text !== '' ? $text : 'Baca foto struk ini')],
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
                    'temperature' => 0.1,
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
        $decoded = $this->decodeJsonPayload($rawText);

        if ($decoded === null && $this->lastError === null) {
            $this->lastError = 'Gemini tidak menemukan nominal transaksi yang valid.';
        }

        return $decoded;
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
                    'temperature' => 0.1,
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

        if (empty($decoded['amount']) || (int) $decoded['amount'] <= 0) {
            return null;
        }

        return $decoded;
    }
}
