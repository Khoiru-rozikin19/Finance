<?php

namespace App\Services;

use App\Models\User;
use App\Models\WhatsappSetting;
use Illuminate\Support\Facades\Http;

class AiParserService
{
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
        if (! $setting->ai_enabled || empty($setting->ai_api_key) || $setting->ai_provider === 'none') {
            return null;
        }

        $walletsPrompt = $user->wallets()
            ->where('is_active', true)
            ->get()
            ->map(fn ($w) => "- id={$w->id}, name=\"{$w->name}\", aliases=".implode(',', $w->aliases ?? []).', server='.($w->is_server_balance ? 'yes' : 'no'))
            ->implode("\n");

        $categoriesPrompt = $user->categories()
            ->get()
            ->map(fn ($c) => "- id={$c->id}, name=\"{$c->name}\", scope={$c->scope}, type={$c->type}")
            ->implode("\n");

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

        if ($setting->ai_provider === 'gemini') {
            return $this->callGemini($setting, $systemInstruction, $text, $imageBase64, $mimeType);
        }

        if ($setting->ai_provider === 'groq') {
            if ($imageBase64 !== null) {
                return null;
            }

            return $this->callGroq($setting, $systemInstruction, $text);
        }

        return null;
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
        $model = $setting->ai_model ?: 'gemini-2.5-flash';
        $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent";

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

        $response = Http::timeout(20)
            ->withHeaders(['x-goog-api-key' => $setting->ai_api_key])
            ->post($endpoint, [
                'contents' => [['parts' => $parts]],
                'generationConfig' => [
                    'responseMimeType' => 'application/json',
                    'temperature' => 0.1,
                ],
            ]);

        if (! $response->successful()) {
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

        $response = Http::timeout(20)
            ->withToken((string) $setting->ai_api_key)
            ->post('https://api.groq.com/openai/v1/chat/completions', [
                'model' => $model,
                'temperature' => 0.1,
                'response_format' => ['type' => 'json_object'],
                'messages' => [
                    ['role' => 'system', 'content' => $instruction],
                    ['role' => 'user', 'content' => $text],
                ],
            ]);

        if (! $response->successful()) {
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

        if (! is_array($decoded) || isset($decoded['error'])) {
            return null;
        }

        if (empty($decoded['amount']) || (int) $decoded['amount'] <= 0) {
            return null;
        }

        return $decoded;
    }
}
