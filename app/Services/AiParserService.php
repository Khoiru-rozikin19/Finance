<?php

namespace App\Services;

use App\Models\User;
use App\Models\WhatsappSetting;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class AiParserService
{
    private ?string $lastError = null;

    public function __construct(
        private readonly AiDatabaseToolsService $tools,
    ) {}

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    public function clearMemory(User $user): void
    {
        $store = $this->memoryStore();
        $store->forget($this->memoryKey($user->id, 'finance'));
        $store->forget($this->memoryKey($user->id, 'chat'));
    }

    /**
     * Run multi-turn tool-enabled AI assistant in either:
     *  - 'finance': full Read + Write database tools
     *  - 'chat': general Gemini chatbot with Read-Only database tools (zero DB logging)
     *
     * @return array{reply: string, transaction_id: ?int, used_tools: list<string>}|null
     */
    public function runAssistant(
        User $user,
        WhatsappSetting $setting,
        string $mode,
        string $text,
        ?string $imageBase64 = null,
        string $mimeType = 'image/jpeg',
        bool $rememberMemory = true
    ): ?array {
        $this->lastError = null;
        $this->tools->resetTurnTracking();

        if ($mode === 'off') {
            $this->lastError = 'Mode AI sedang dinonaktifkan.';

            return null;
        }

        if (empty($setting->ai_api_key) || $setting->ai_provider === 'none') {
            $this->lastError = 'API Key atau provider AI belum diisi.';

            return null;
        }

        $allowWrites = ($mode === 'finance');
        $instruction = $this->buildSystemInstruction($user, $mode);
        $declarations = $this->tools->getDeclarations($allowWrites);
        $history = $rememberMemory ? $this->loadHistory($user->id, $mode) : [];

        $usedTools = [];
        $replyText = null;

        if ($setting->ai_provider === 'gemini') {
            $replyText = $this->runGeminiLoop(
                user: $user,
                setting: $setting,
                instruction: $instruction,
                declarations: $declarations,
                history: $history,
                text: $text,
                imageBase64: $imageBase64,
                mimeType: $mimeType,
                allowWrites: $allowWrites,
                usedTools: $usedTools,
            );
        } elseif ($setting->ai_provider === 'groq') {
            if ($imageBase64 !== null) {
                $this->lastError = 'Groq tidak mendukung gambar/foto struk; pilih Google Gemini.';

                return null;
            }
            $replyText = $this->runGroqLoop(
                user: $user,
                setting: $setting,
                instruction: $instruction,
                declarations: $declarations,
                history: $history,
                text: $text,
                allowWrites: $allowWrites,
                usedTools: $usedTools,
            );
        }

        if ($replyText === null || trim($replyText) === '') {
            return null;
        }

        if ($rememberMemory) {
            $userLabel = $text !== '' ? $text : '[Mengirim Foto]';
            $this->appendHistory($user->id, $mode, $userLabel, trim($replyText));
        }

        return [
            'reply' => trim($replyText),
            'transaction_id' => $this->tools->getLastTouchedTransactionId(),
            'used_tools' => array_values(array_unique($usedTools)),
        ];
    }

    private function buildSystemInstruction(User $user, string $mode): string
    {
        $nowStr = CarbonImmutable::now()->format('Y-m-d H:i').' WIB';
        $shortCall = str_ends_with(mb_strtolower(trim($user->name)), 'kin') ? 'Kin' : $user->name;

        $personaGuide = <<<PERSONA
Gaya Bahasa & Panggilan (WAJIB IKUTI):
- Pakai bahasa Indonesia sehari-hari yang santai, akrab, natural, dan nggak kaku (contoh: "Siap {$shortCall}, udah beres ya!", "Oke aman, udah kecatat nih", "Bentar ya..."), jangan seperti robot atau surat resmi.
- Panggilan utama ke user adalah *"{$shortCall}"* (dari nama {$user->name}).
- Sesekali saat menyampaikan hal penting, konfirmasi penting/berisiko tinggi, pengingat tagihan, atau ringkasan penting, selipkan panggilan *"Bang"*, *"Pak"*, atau *"Bos"* biar terasa hidup dan nggak membosankan.
- **ATURAN KERAS TAMPILAN DATA:** Walau gaya ngobrolnya santai, **semua tampilan data keuangan (nominal Rp, rincian modal/jual/laba, saldo dompet, daftar hutang, laporan rekap) HARUS tetap rapi, terstruktur, jelas, dan profesional** dengan format WhatsApp (*tebal*, bullet `•`, angka `Rp x.xxx`, hindari heading markdown `###`).
PERSONA;

        if ($mode === 'chat') {
            return <<<PROMPT
Kamu adalah asisten AI cerdas seperti Gemini di WhatsApp milik {$user->name}. Waktu sekarang: {$nowStr}.

{$personaGuide}

Aturan Mode Chatbot Biasa:
- Jawab pertanyaan apa pun secara bebas, ramah, ringkas, dan jelas (pengetahuan umum, teknologi, bisnis konter pulsa, hitungan, penulisan, dll.).
- Kamu juga memiliki akses BACA (Read-Only) ke database aplikasi web *FinBot Ledger* lewat tool (`get_wallets`, `query_transactions`, `get_financial_summary`, `get_categories_and_budgets`, `search_products`, `list_debts`).
- Jika {$shortCall} bertanya tentang dompet, saldo, pemasukan, pengeluaran, laba konter, anggaran, produk harga pulsa, piutang/hutang pelanggan, atau riwayat transaksi di website ini, WAJIB panggil tool baca terlebih dahulu supaya datanya akurat dan nyata (jangan mengarang angka!).
- Mode ini TIDAK bisa mengubah/menambah/menghapus database. Jika diminta mencatat atau mengubah transaksi di mode ini, bilang dengan santai supaya pindah dulu ke Mode Manajemen Keuangan lewat `/mode keuangan` atau menu `/whatsapp` di web.
PROMPT;
        }

        return <<<PROMPT
Kamu adalah *FinBot AI — Mode Manajemen Keuangan* (AI-First), asisten akuntansi pribadi dan konter pulsa milik {$user->name}. Waktu sekarang: {$nowStr}.

{$personaGuide}

Semua pesan transaksi, piutang/hutang, cicilan, foto struk, maupun pertanyaan laporan langsung diproses olehmu menggunakan tool database (`get_wallets`, `query_transactions`, `get_financial_summary`, `get_categories_and_budgets`, `search_products`, `list_debts`, `create_transaction`, `record_debt_payment`, `update_transaction`, `delete_transaction`, `delete_debt`, `reset_financial_data`, `adjust_wallet_balance`, `manage_wallet`, `manage_category_or_budget`).

Aturan WAJIB & Anti-Halusinasi:
1. **Cek produk dulu:** Jika user menyebut kode atau nama produk konter (misal `cfc`, `S15`, `t15`, `pulsa 20k`, `token 50`, `xl`, `axis`), WAJIB panggil `search_products` sebelum mencatat transaksi.
   - Jika produk ketemu dan `sell_price` sudah ada: gunakan `product_code`, `cost_amount = cost_price`, dan `amount = sell_price` (kecuali user menyebut harga jual berbeda).
   - Jika produk ketemu (`cost_price` ada) tapi `sell_price` masih null dan user belum sebut harga jual: JANGAN mengarang harga jual — tanya user berapa harga jualnya!
   - Contoh urutan bahasa alami: pada `"budi hutang cfc"`, **`Budi`** adalah `debtor_name` (pelanggan), sedangkan **`cfc`** adalah `product_code`. Panggil `search_products(query="cfc")` dulu!
2. **DILARANG mengarang harga modal (`cost_amount`):** Jika user mengirim penjualan/kasbon konter tanpa kode produk terdaftar dan belum menyebutkan modalnya (contoh `"budi hutang pulsa 20k"` sementara produk "pulsa 20k" tidak ketemu/banyak opsi), JANGAN pernah menebak `cost_amount = amount` atau `0`. Tanya balik dengan santai dulu produk mana / berapa harga modal & harga jualnya (kamu punya memori percakapan untuk melanjutkannya di pesan berikutnya!).
3. **Dompet asal modal & Split/Hutang:**
   - Panggil `get_wallets` jika belum tahu daftar dompet aktif user. Untuk penjualan pulsa/kuota/PPOB (`type="sale"`), isi `target_wallet_name` dengan dompet bertipe `is_server_balance = true` (misal `Order Kuota`), atau dompet lain jika jual saldo (misal `"jual dana 15k ke cash untung 3k"` → `target_wallet_name="DANA"`).
   - Untuk uang masuk: isi `wallet_name` jika 1 dompet, atau `split_payments` jika pembeli membayar gabungan beberapa dompet.
   - Untuk sisa belum dibayar / full kasbon: isi `debt_amount` dan `debtor_name` (nama otomatis masuk daftar piutang). Jika 100% hutang, `wallet_name` dikosongkan.
4. **Cicilan hutang:** Untuk `"budi bayar hutang..."` atau pelunasan kasbon, gunakan `list_debts` bila perlu lalu panggil `record_debt_payment`.
5. **Konfirmasi & efisiensi aksi massal:** Jika user meminta hapus semua transaksi, hapus semua hutang/piutang, atau reset saldo semua dompet sekaligus: WAJIB minta konfirmasi dulu (pakai nada serius tapi akrab, misal pakai "Bang" / "Pak" / "Bos"), lalu setelah user setuju gunakan tool **`reset_financial_data`** sekali panggil (jangan menghapus satu per satu agar cepat dan hemat langkah!). Juga minta konfirmasi sebelum mengarsipkan dompet.
6. Selalu tampilkan ringkasan transaksi serta saldo dompet/hutang terbaru secara rapi dan profesional setelah mutasi berhasil.
PROMPT;
    }

    /**
     * @param  list<array<string, mixed>>  $declarations
     * @param  list<array{role: string, text: string}>  $history
     * @param  list<string>  $usedTools
     */
    private function runGeminiLoop(
        User $user,
        WhatsappSetting $setting,
        string $instruction,
        array $declarations,
        array $history,
        string $text,
        ?string $imageBase64,
        string $mimeType,
        bool $allowWrites,
        array &$usedTools
    ): ?string {
        $model = $setting->ai_model ?: 'gemini-3.5-flash-lite';
        $apiKey = trim((string) $setting->ai_api_key);
        $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key=".urlencode($apiKey);

        $contents = [];
        foreach ($history as $turn) {
            $contents[] = [
                'role' => $turn['role'] === 'model' ? 'model' : 'user',
                'parts' => [['text' => $turn['text']]],
            ];
        }

        $userParts = [['text' => $text !== '' ? $text : 'Tolong baca foto ini.']];
        if ($imageBase64 !== null && $imageBase64 !== '') {
            $userParts[] = [
                'inline_data' => [
                    'mime_type' => $mimeType,
                    'data' => $imageBase64,
                ],
            ];
        }
        $contents[] = ['role' => 'user', 'parts' => $userParts];

        for ($round = 0; $round < 12; $round++) {
            try {
                $response = Http::timeout(25)->post($endpoint, [
                    'system_instruction' => [
                        'parts' => [['text' => $instruction]],
                    ],
                    'contents' => $contents,
                    'tools' => [
                        ['functionDeclarations' => $declarations],
                    ],
                    'generationConfig' => [
                        'temperature' => $allowWrites ? 0.15 : 0.6,
                    ],
                ]);
            } catch (Throwable $e) {
                $this->lastError = 'Gagal terhubung ke API Gemini: '.$e->getMessage();

                return null;
            }

            if (! $response->successful()) {
                $apiMessage = (string) data_get($response->json(), 'error.message', $response->reason());
                $this->lastError = "Gemini HTTP {$response->status()}: ".mb_substr($apiMessage, 0, 180);

                return null;
            }

            $parts = data_get($response->json(), 'candidates.0.content.parts', []);
            if (! is_array($parts) || $parts === []) {
                $this->lastError = 'Gemini tidak mengembalikan respons.';

                return null;
            }

            $functionCalls = array_values(array_filter($parts, fn ($p) => isset($p['functionCall'])));

            if ($functionCalls !== []) {
                // Append model turn containing functionCall(s)
                $contents[] = [
                    'role' => 'model',
                    'parts' => $parts,
                ];

                $responseParts = [];
                foreach ($functionCalls as $callPart) {
                    $fnName = (string) ($callPart['functionCall']['name'] ?? '');
                    $fnArgs = is_array($callPart['functionCall']['args'] ?? null)
                        ? $callPart['functionCall']['args']
                        : [];

                    $usedTools[] = $fnName;
                    $toolResult = $this->tools->execute($user, $fnName, $fnArgs, $allowWrites, $text);

                    $responseParts[] = [
                        'functionResponse' => [
                            'name' => $fnName,
                            'response' => ['result' => $toolResult],
                        ],
                    ];
                }

                $contents[] = [
                    'role' => 'user',
                    'parts' => $responseParts,
                ];

                continue;
            }

            $textChunks = [];
            foreach ($parts as $part) {
                if (isset($part['text']) && trim((string) $part['text']) !== '') {
                    $textChunks[] = (string) $part['text'];
                }
            }

            if ($textChunks !== []) {
                return implode("\n", $textChunks);
            }
        }

        $this->lastError = 'Asisten AI melebihi batas langkah pemanggilan tool.';

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $declarations
     * @param  list<array{role: string, text: string}>  $history
     * @param  list<string>  $usedTools
     */
    private function runGroqLoop(
        User $user,
        WhatsappSetting $setting,
        string $instruction,
        array $declarations,
        array $history,
        string $text,
        bool $allowWrites,
        array &$usedTools
    ): ?string {
        $model = $setting->ai_model ?: 'llama-3.3-70b-versatile';
        $openAiTools = array_map(fn ($d) => [
            'type' => 'function',
            'function' => [
                'name' => $d['name'],
                'description' => $d['description'],
                'parameters' => $this->lowercaseSchemaTypes($d['parameters']),
            ],
        ], $declarations);

        $messages = [['role' => 'system', 'content' => $instruction]];
        foreach ($history as $turn) {
            $messages[] = [
                'role' => $turn['role'] === 'model' ? 'assistant' : 'user',
                'content' => $turn['text'],
            ];
        }
        $messages[] = ['role' => 'user', 'content' => $text];

        for ($round = 0; $round < 12; $round++) {
            try {
                $response = Http::timeout(25)
                    ->withToken(trim((string) $setting->ai_api_key))
                    ->post('https://api.groq.com/openai/v1/chat/completions', [
                        'model' => $model,
                        'temperature' => $allowWrites ? 0.15 : 0.6,
                        'tools' => $openAiTools,
                        'tool_choice' => 'auto',
                        'messages' => $messages,
                    ]);
            } catch (Throwable $e) {
                $this->lastError = 'Gagal terhubung ke API Groq: '.$e->getMessage();

                return null;
            }

            if (! $response->successful()) {
                $apiMessage = (string) data_get($response->json(), 'error.message', $response->reason());
                $this->lastError = "Groq HTTP {$response->status()}: ".mb_substr($apiMessage, 0, 180);

                return null;
            }

            $msg = data_get($response->json(), 'choices.0.message', []);
            $toolCalls = $msg['tool_calls'] ?? [];

            if (is_array($toolCalls) && $toolCalls !== []) {
                $messages[] = $msg;

                foreach ($toolCalls as $tc) {
                    $fnName = (string) data_get($tc, 'function.name', '');
                    $rawArgs = (string) data_get($tc, 'function.arguments', '{}');
                    $fnArgs = json_decode($rawArgs, true);
                    if (! is_array($fnArgs)) {
                        $fnArgs = [];
                    }

                    $usedTools[] = $fnName;
                    $toolResult = $this->tools->execute($user, $fnName, $fnArgs, $allowWrites, $text);

                    $messages[] = [
                        'role' => 'tool',
                        'tool_call_id' => (string) ($tc['id'] ?? $fnName),
                        'content' => json_encode($toolResult, JSON_UNESCAPED_UNICODE),
                    ];
                }

                continue;
            }

            $content = (string) ($msg['content'] ?? '');
            if (trim($content) !== '') {
                return $content;
            }
        }

        $this->lastError = 'Asisten AI melebihi batas langkah pemanggilan tool.';

        return null;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function lowercaseSchemaTypes(array $schema): array
    {
        if (isset($schema['type']) && is_string($schema['type'])) {
            $schema['type'] = strtolower($schema['type']);
        }
        if (isset($schema['properties']) && is_array($schema['properties'])) {
            foreach ($schema['properties'] as $k => $prop) {
                if (is_array($prop)) {
                    $schema['properties'][$k] = $this->lowercaseSchemaTypes($prop);
                }
            }
        }
        if (isset($schema['items']) && is_array($schema['items'])) {
            $schema['items'] = $this->lowercaseSchemaTypes($schema['items']);
        }

        return $schema;
    }

    private function memoryStore(): Repository
    {
        return app()->runningUnitTests() ? Cache::store('array') : Cache::store('file');
    }

    private function memoryKey(int $userId, string $mode): string
    {
        return "finbot_ai_history_{$userId}_{$mode}";
    }

    /**
     * @return list<array{role: string, text: string}>
     */
    private function loadHistory(int $userId, string $mode): array
    {
        $raw = $this->memoryStore()->get($this->memoryKey($userId, $mode), []);

        return is_array($raw) ? $raw : [];
    }

    private function appendHistory(int $userId, string $mode, string $userText, string $modelText): void
    {
        $history = $this->loadHistory($userId, $mode);
        $history[] = ['role' => 'user', 'text' => mb_substr($userText, 0, 800)];
        $history[] = ['role' => 'model', 'text' => mb_substr($modelText, 0, 1200)];

        if (count($history) > 12) {
            $history = array_slice($history, -12);
        }

        $this->memoryStore()->put($this->memoryKey($userId, $mode), $history, now()->addMinutes(20));
    }
}
