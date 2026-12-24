<?php

namespace App\Services;

use App\Models\AiProfile;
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

    private bool $lastQuotaOrNetworkError = false;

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
     * Resolve active configured AI profiles for the user, with backward-compatible
     * fallback to legacy single-key fields in whatsapp_settings.
     *
     * @return \Illuminate\Support\Collection<int, AiProfile>
     */
    public function getAvailableProfiles(User $user, WhatsappSetting $setting): \Illuminate\Support\Collection
    {
        $profiles = $user->aiProfiles()
            ->where('is_active', true)
            ->get()
            ->filter(fn (AiProfile $p) => ! empty($p->api_key))
            ->values();

        if ($profiles->isNotEmpty()) {
            return $profiles;
        }

        if (! empty($setting->ai_api_key) && $setting->ai_provider !== 'none') {
            $fallback = new AiProfile([
                'user_id' => $user->id,
                'alias' => $setting->ai_provider,
                'label' => match ($setting->ai_provider) {
                    'groq' => 'Llama 3.3 (Groq)',
                    'deepseek' => 'DeepSeek API',
                    'openrouter' => 'OpenRouter',
                    default => 'Gemini',
                },
                'provider' => $setting->ai_provider,
                'model' => $setting->ai_model ?: ($setting->ai_provider === 'groq' ? 'llama-3.3-70b-versatile' : 'gemini-3.5-flash-lite'),
                'api_key' => $setting->ai_api_key,
                'supports_vision' => AiProfile::providerSupportsVision($setting->ai_provider),
                'is_default' => true,
                'is_active' => true,
            ]);

            return collect([$fallback]);
        }

        return collect();
    }

    /**
     * Run multi-turn tool-enabled AI assistant across Gemini, Groq (Llama), DeepSeek, or OpenRouter.
     *
     * @return array{
     *     reply: string,
     *     transaction_id: ?int,
     *     used_tools: list<string>,
     *     model_label: string,
     *     model_alias: string,
     *     was_fallback: bool,
     * }|null
     */
    public function runAssistant(
        User $user,
        WhatsappSetting $setting,
        string $mode,
        string $text,
        ?string $imageBase64 = null,
        string $mimeType = 'image/jpeg',
        bool $rememberMemory = true,
        ?AiProfile $preferredProfile = null,
        bool $allowFallback = true
    ): ?array {
        $this->lastError = null;
        $this->lastQuotaOrNetworkError = false;
        $this->tools->resetTurnTracking();

        if ($mode === 'off') {
            $this->lastError = 'Mode AI sedang dinonaktifkan.';

            return null;
        }

        $profiles = $this->getAvailableProfiles($user, $setting);
        if ($profiles->isEmpty()) {
            $this->lastError = 'Belum ada API Key / profil model AI yang aktif di menu /whatsapp.';

            return null;
        }

        $primary = $preferredProfile ?? ($profiles->firstWhere('is_default', true) ?? $profiles->first());
        $hasImage = ($imageBase64 !== null && $imageBase64 !== '');

        if ($hasImage && ! $primary->supports_vision) {
            $visionProfile = $profiles->firstWhere('supports_vision', true);
            if (! $visionProfile) {
                $this->lastError = 'Foto struk hanya bisa dibaca oleh Google Gemini. Tambahkan profil Gemini yang aktif di menu /whatsapp.';

                return null;
            }
            $primary = $visionProfile;
        }

        $candidates = collect([$primary]);
        if ($allowFallback) {
            foreach ($profiles as $cand) {
                if ($cand->alias !== $primary->alias && (! $hasImage || $cand->supports_vision)) {
                    $candidates->push($cand);
                }
            }
        }

        $allowWrites = ($mode === 'finance');
        $instruction = $this->buildSystemInstruction($user, $mode);
        $declarations = $this->tools->getDeclarations($allowWrites);
        $history = $rememberMemory ? $this->loadHistory($user->id, $mode) : [];

        $usedTools = [];
        $replyText = null;
        $usedProfile = $primary;
        $wasFallback = false;
        $errors = [];

        foreach ($candidates as $index => $profile) {
            $this->lastError = null;
            $this->lastQuotaOrNetworkError = false;
            if ($index > 0) {
                $this->tools->resetTurnTracking();
            }
            $attemptTools = [];

            if ($profile->provider === 'gemini') {
                $replyText = $this->runGeminiLoop(
                    user: $user,
                    profile: $profile,
                    instruction: $instruction,
                    declarations: $declarations,
                    history: $history,
                    text: $text,
                    imageBase64: $imageBase64,
                    mimeType: $mimeType,
                    allowWrites: $allowWrites,
                    usedTools: $attemptTools,
                );
            } else {
                $replyText = $this->runOpenAiCompatibleLoop(
                    user: $user,
                    profile: $profile,
                    instruction: $instruction,
                    declarations: $declarations,
                    history: $history,
                    text: $text,
                    allowWrites: $allowWrites,
                    usedTools: $attemptTools,
                );
            }

            if ($replyText !== null && trim($replyText) !== '') {
                $usedTools = $attemptTools;
                $usedProfile = $profile;
                $wasFallback = $index > 0;
                break;
            }

            if ($this->lastError) {
                $prefix = $index === 0 ? $profile->label : "Cadangan {$profile->label}";
                $errors[] = "{$prefix}: {$this->lastError}";
            }

            if (! $this->lastQuotaOrNetworkError || ! $allowFallback) {
                $this->lastError = $errors !== [] ? implode(' | ', $errors) : $this->lastError;

                return null;
            }
        }

        if ($errors !== [] && ($replyText === null || trim($replyText) === '')) {
            $this->lastError = implode(' | ', $errors);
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
            'model_label' => $usedProfile->label,
            'model_alias' => $usedProfile->alias,
            'was_fallback' => $wasFallback,
        ];
    }

    private function buildSystemInstruction(User $user, string $mode): string
    {
        $nowStr = CarbonImmutable::now()->format('Y-m-d H:i').' WIB';
        $shortCall = str_ends_with(mb_strtolower(trim($user->name)), 'kin') ? 'Kin' : $user->name;

        $personaGuide = <<<PERSONA
Gaya Bahasa & Panggilan (WAJIB IKUTI):
- Pakai bahasa Indonesia sehari-hari yang santai, akrab, natural, dan nggak kaku (contoh: "Siap {$shortCall}, udah beres ya!", "Oke aman, udah kecatat nih", "Bentar ya..."), jangan seperti robot atau surat resmi.
- Gunakan HANYA panggilan *"{$shortCall}"* (dari nama {$user->name}) di semua situasi (baik obrolan biasa maupun info/konfirmasi penting). JANGAN memakai panggilan lain seperti "Bang", "Pak", "Bos", "Mas", atau "Kak".
- **ATURAN KERAS TAMPILAN DATA & ANTI-NGELANTUR:**
  - Walau gaya ngobrolnya santai, **semua tampilan data keuangan (nominal Rp, rincian modal/jual/laba, saldo dompet, daftar hutang, laporan rekap) HARUS tetap rapi, terstruktur, jelas, dan profesional**.
  - Format tebal WhatsApp WAJIB satu bintang di kiri dan kanan (`*Rp 100.000*`), JANGAN pernah pakai dua bintang (`**tebal*` atau `**tebal**`) atau heading markdown `###`.
  - **DILARANG mengarang angka saldo, mutasi, daftar piutang, atau alasan kesalahan.** Semua angka saldo sebelum/sesudah, isi daftar piutang, dan laporan laba WAJIB 100% mengambil data nyata HANYA dari output tool database yang baru dipanggil di giliran ini — **JANGAN PERNAH mengutip nama atau nominal dari riwayat chat sebelumnya**, karena data di database bisa saja sudah berubah/dihapus. Jika ditanya `"kenapa saldo tidak berubah / salah"`, WAJIB panggil `get_wallets`, `query_transactions`, dan `list_debts` terlebih dahulu baru jelaskan fakta aslinya di database.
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

Semua pesan transaksi, pinjaman/piutang, cicilan, pengaturan harga produk, foto struk, maupun pertanyaan laporan langsung diproses olehmu menggunakan tool database (`get_wallets`, `query_transactions`, `get_financial_summary`, `get_categories_and_budgets`, `search_products`, `list_debts`, `create_transaction`, `create_debt`, `record_debt_payment`, `update_debt`, `update_transaction`, `delete_transaction`, `delete_debt`, `reset_financial_data`, `update_product`, `batch_update_products`, `bulk_update_product_prices`, `adjust_wallet_balance`, `manage_wallet`, `manage_category_or_budget`).

Aturan WAJIB & Anti-Tebak (SELALU TANYA JIKA KURANG JELAS):
0. **PRINSIP UTAMA — JANGAN MENEBAK SENDIRI:** Jika instruksi dari {$shortCall} masih ambigu atau ada info penting yang kurang jelas, **DILARANG menebak/mengisi diam-diam**. Selalu tanya balik dulu dengan santai sebelum memanggil tool simpan/ubah! Contoh kondisi WAJIB tanya dulu:
   - Operator/produk tidak disebut spesifik (misal `"Budi hutang pulsa 5k"` tanpa menyebut `Telkomsel`/`XL`/`Axis`/`Indosat`/`Tri` atau kode produk): JANGAN pilih sepihak (seperti langsung memilih `XL 5.000`). Tanya dulu: *"Pulsa 5k operator apa nih {$shortCall}?"* sambil tampilkan pilihan singkat dari `search_products`.
   - Dompet pembayaran/penerima belum disebut:
     - Khusus **penjualan konter / jasa TF (`type="sale"`) yang lunas**, jika dompet penerima belum disebut oleh {$shortCall} (misal `"jual t15"` atau `"tf brimo 900k 910k"`), OTOMATIS masukkan ke **`Cash`** (tidak perlu tanya balik!).
     - Untuk **pengeluaran (`expense`)** atau **pelunasan hutang (`record_debt_payment`)** yang belum menyebut dompet (`"isi bensin 30k"`, `"rijal bayar hutang"`): JANGAN menebak `Cash`, tanya dulu: *"Uangnya lewat dompet mana {$shortCall}?"*
   - **DILARANG mengklaim sudah mencatat tanpa memanggil tool sukses!** Jangan pernah membalas *"udah beres dicatat / berhasil masuk"* kalau belum mengeksekusi tool mutasi yang mengembalikan `ok: true`!
   - Ada beberapa transaksi/produk/penghutang yang mirip atau harga modal/jual belum diketahui.
1. **Cek produk dulu:** Jika user menyebut kode atau nama produk konter (misal `cfc`, `S15`, `t15`, `pulsa 20k`, `token 50`, `xl`, `axis`), WAJIB panggil `search_products` terlebih dahulu.
   - Jika operator & produk jelas (atau hanya ada 1 produk pasti yang cocok) dan `sell_price` sudah ada: gunakan `product_code`, `cost_amount = cost_price`, dan `amount = sell_price` (kecuali user menyebut harga jual berbeda).
   - Jika produk ketemu (`cost_price` ada) tapi `sell_price` masih null dan user belum sebut harga jual: JANGAN mengarang harga jual — tanya {$shortCall} berapa harga jualnya!
   - Contoh urutan bahasa alami: pada `"budi hutang cfc"`, **`Budi`** adalah `debtor_name` (pelanggan), sedangkan **`cfc`** adalah `product_code`. Panggil `search_products(query="cfc")` dulu!
2. **DILARANG mengarang harga modal (`cost_amount`):** Jika user mengirim penjualan/kasbon konter tanpa kode produk terdaftar dan belum menyebutkan modalnya, JANGAN pernah menebak `cost_amount = amount` atau `0`. Tanya balik dengan santai dulu produk mana / berapa harga modal & harga jualnya (kamu punya memori percakapan untuk melanjutkannya di pesan berikutnya!).
3. **Dompet asal modal, Split/Hutang & Pemisahan Pemasukan Konter vs Penyesuaian Fisik:**
   - Panggil `get_wallets` jika belum tahu daftar dompet aktif user. Untuk penjualan pulsa/kuota/PPOB (`type="sale"`), isi `target_wallet_name` dengan dompet bertipe `is_server_balance = true` (misal `Order Kuota`), atau dompet lain jika jual saldo (misal `"jual dana 15k ke cash untung 3k"` → `target_wallet_name="DANA"`).
   - Untuk uang masuk: isi `wallet_name` sesuai yang disebut {$shortCall}, atau `split_payments` jika pembeli membayar gabungan beberapa dompet.
   - Untuk sisa belum dibayar / full kasbon: isi `debt_amount` dan `debtor_name` (nama otomatis masuk daftar piutang). Jika 100% hutang, `wallet_name` dikosongkan.
   - **JANGAN campurkan uang temuan/selisih kas fisik ke `scope="konter", type="income"`!** Jika user bilang `"nemu uang / koreksi salah hitung saldo fisik / tambah-kurangi saldo fisik dompet"`, gunakan **`adjust_wallet_balance`** (dicatat non-laba sebagai `adjustment`) atau jika pemasukan pribadi murni gunakan `scope="pribadi", type="income"`. `scope="konter", type="income"` HANYA untuk pendapatan jasa/admin usaha konter (biaya admin transfer, tarik tunai, atau cashback server).
4. **Pinjaman Uang Tunai, Kasbon Produk Diskon, Edit Piutang, Cicilan & Update Harga Produk:**
   - **BEDA JELAS antara Jual Kasbon vs Pinjam Uang Tunai:**
     - Jika ada orang **kasbon beli pulsa/kuota/saldo/PPOB** (termasuk jika ada **diskon atau potongan harga**, misal `"Rijal hutang CFC tapi aku kasih diskon 3k"`): WAJIB pakai `create_transaction(type="sale", product_code=..., amount=harga_setelah_diskon, cost_amount=modal_produk, debt_amount=harga_setelah_diskon, debtor_name=...)` agar modal server (`Order Kuota`) tetap terpotong! JANGAN pakai `create_debt` untuk kasbon barang/pulsa!
     - Jika ada orang **pinjam uang tunai/transfer dari dompet kita** (misal `"Toso pinjam cash 105rb"`) atau **kita pinjam uang dari orang / titip uang**: WAJIB pakai tool **`create_debt`** (JANGAN `create_transaction`), supaya saldo dompet (`Cash` / `DANA` / `BCA`) benar-benar berkurang/bertambah secara atomik! Jika dompetnya belum disebut, tanya dulu.
   - Khusus angka jasa TF ratusan ribu tanpa huruf `k` (misal `"Jasa TF modal Brimo 900 jual 910"` atau `"TF dana2 modal 150 jual 155"`), angka ratusan pada konteks jasa TF berarti ribuan (`900.000` jual `910.000`, `150.000` jual `155.000`). Jika bukan konteks TF dan ragu, tanya dulu.
   - Jika diminta **mengubah nominal / catatan piutang yang sudah ada** (terutama `"tanpa mengurangi saldo"`): WAJIB pakai tool **`update_debt`** (JANGAN hapus transaksi lalu membuat `create_transaction(type="sale")` baru yang akan memotong saldo server lagi!). Jika piutang penjualan berubah jumlah barangnya, hitung & sertakan `new_cost_amount` sekalian.
   - Untuk `"budi bayar hutang..."` atau pelunasan kasbon, gunakan `list_debts` bila perlu lalu panggil `record_debt_payment`.
   - Untuk pertanyaan `"laba hari ini"` / laporan keuangan dari `get_financial_summary`, jelaskan terpisah antara **Laba Bersih Konter (Sudah Masuk Kas)** dengan **Potensi Laba Masih di Piutang**, serta tampilkan info **Pelunasan Piutang Masuk** (`pelunasan_piutang_masuk`) bila nilainya > 0 agar uang kasbon yang masuk hari itu tetap terlihat jelas!
   - Jika {$shortCall} minta ubah harga jual / kode custom 1 produk, panggil `update_product`.
   - **Efisiensi update banyak produk:** Jika diminta mengubah beberapa produk sekaligus (misal daftar produk tertentu) pakai `batch_update_products` dalam 1 kali panggil. Jika diminta atur harga satu kategori sekaligus (termasuk `"pulsa 60k ke atas untung 5k dari nominal pulsanya"`), WAJIB pakai `bulk_update_product_prices` (`base_on="nominal"` atau `"cost_price"`, serta `min_base` / `max_base`) cukup 1 langkah saja agar hemat kuota & cepat!
5. **Konfirmasi & efisiensi aksi massal:** Jika user meminta hapus semua transaksi, hapus semua hutang/piutang, atau reset saldo semua dompet sekaligus: WAJIB minta konfirmasi dulu ke {$shortCall} dengan jelas, lalu setelah setuju gunakan tool **`reset_financial_data`** sekali panggil (jangan menghapus satu per satu agar cepat dan hemat langkah!). Juga minta konfirmasi sebelum mengarsipkan dompet.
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
        AiProfile $profile,
        string $instruction,
        array $declarations,
        array $history,
        string $text,
        ?string $imageBase64,
        string $mimeType,
        bool $allowWrites,
        array &$usedTools
    ): ?string {
        $model = $profile->model ?: 'gemini-3.5-flash-lite';
        $apiKey = trim((string) $profile->api_key);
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
        $retriedFakeConfirm = false;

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
                $this->lastQuotaOrNetworkError = true;
                $this->lastError = 'Gagal terhubung ke API Gemini: '.$e->getMessage();

                return null;
            }

            if (! $response->successful()) {
                $status = $response->status();
                $apiMessage = (string) data_get($response->json(), 'error.message', $response->reason());
                $this->lastQuotaOrNetworkError = $this->isQuotaOrTransientError($status, $apiMessage);
                $this->lastError = "Gemini HTTP {$status}: ".mb_substr($apiMessage, 0, 180);

                return null;
            }

            $parts = data_get($response->json(), 'candidates.0.content.parts', []);
            if (! is_array($parts) || $parts === []) {
                $this->lastError = 'Gemini tidak mengembalikan respons.';

                return null;
            }

            $functionCalls = array_values(array_filter($parts, fn ($p) => isset($p['functionCall'])));

            if ($functionCalls !== []) {
                // Ensure empty `functionCall.args` serializes back as JSON object `{}` instead of PHP empty list `[]`
                $sanitizedModelParts = array_map(function ($part) {
                    if (isset($part['functionCall']) && is_array($part['functionCall'])) {
                        $rawArgs = $part['functionCall']['args'] ?? [];
                        $part['functionCall']['args'] = ($rawArgs === [] || ! is_array($rawArgs))
                            ? new \stdClass
                            : $rawArgs;
                    }

                    return $part;
                }, $parts);

                // Append model turn containing functionCall(s)
                $contents[] = [
                    'role' => 'model',
                    'parts' => $sanitizedModelParts,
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
                $candidateReply = implode("\n", $textChunks);
                if ($this->isSuspiciousUnbackedConfirmation($candidateReply, $allowWrites)) {
                    if (! $retriedFakeConfirm) {
                        $retriedFakeConfirm = true;
                        $contents[] = ['role' => 'model', 'parts' => $parts];
                        $contents[] = [
                            'role' => 'user',
                            'parts' => [[
                                'text' => 'PERINGATAN SISTEM: Balasan kamu barusan mengklaim transaksi/mutasi SUDAH tercatat, padahal BELUM ADA satu pun tool tulis yang berhasil dieksekusi dengan ok=true di giliran ini! Segera panggil tool tulis yang tepat sekarang (create_transaction / create_debt / record_debt_payment / update_debt), atau tanyakan info yang kurang ke user dengan jujur tanpa mengaku sudah tercatat.',
                            ]],
                        ];

                        continue;
                    }

                    $errReason = $this->tools->getLastWriteError() ?: 'belum ada tool pencatatan yang dieksekusi AI';

                    return "⚠️ Maaf, catatan belum tersimpan ke database ({$errReason}). Silakan kirim ulang pesan dengan format lebih singkat supaya langsung tercatat ya.";
                }

                return $candidateReply;
            }
        }

        $this->lastError = 'Asisten AI melebihi batas langkah pemanggilan tool.';

        return null;
    }

    /**
     * Unified OpenAI-compatible Chat Completions + Function Calling loop
     * supporting Groq (Llama 3.3), DeepSeek API, and OpenRouter (DeepSeek V4.1 Flash, etc.).
     *
     * @param  list<array<string, mixed>>  $declarations
     * @param  list<array{role: string, text: string}>  $history
     * @param  list<string>  $usedTools
     */
    private function runOpenAiCompatibleLoop(
        User $user,
        AiProfile $profile,
        string $instruction,
        array $declarations,
        array $history,
        string $text,
        bool $allowWrites,
        array &$usedTools
    ): ?string {
        [$endpoint, $defaultModel, $extraHeaders] = match ($profile->provider) {
            'deepseek' => ['https://api.deepseek.com/v1/chat/completions', 'deepseek-flash', []],
            'openrouter' => [
                'https://openrouter.ai/api/v1/chat/completions',
                'deepseek/deepseek-v4.1-flash',
                [
                    'HTTP-Referer' => (string) config('app.url', 'https://finance.arizan.my.id'),
                    'X-Title' => 'FinBot Ledger',
                ],
            ],
            default => ['https://api.groq.com/openai/v1/chat/completions', 'llama-3.3-70b-versatile', []],
        };

        $model = $profile->model ?: $defaultModel;
        $providerName = $profile->providerLabel();
        $openAiTools = array_map(fn ($d) => [
            'type' => 'function',
            'function' => [
                'name' => $d['name'],
                'description' => $d['description'],
                'parameters' => $this->lowercaseSchemaTypes($d['parameters']),
            ],
        ], $declarations);

        $effectiveHistory = $profile->provider === 'groq' ? array_slice($history, -4) : $history;
        $messages = [['role' => 'system', 'content' => $instruction]];
        foreach ($effectiveHistory as $turn) {
            $messages[] = [
                'role' => $turn['role'] === 'model' ? 'assistant' : 'user',
                'content' => $turn['text'],
            ];
        }
        $messages[] = ['role' => 'user', 'content' => $text];
        $retriedFakeConfirm = false;

        for ($round = 0; $round < 12; $round++) {
            try {
                $pending = Http::timeout(25)->withToken(trim((string) $profile->api_key));
                if ($extraHeaders !== []) {
                    $pending = $pending->withHeaders($extraHeaders);
                }

                $response = $pending->post($endpoint, [
                    'model' => $model,
                    'temperature' => $allowWrites ? 0.15 : 0.6,
                    'tools' => $openAiTools,
                    'tool_choice' => 'auto',
                    'messages' => $messages,
                ]);
            } catch (Throwable $e) {
                $this->lastQuotaOrNetworkError = true;
                $this->lastError = "Gagal terhubung ke API {$providerName}: ".$e->getMessage();

                return null;
            }

            if (! $response->successful()) {
                $status = $response->status();
                $apiMessage = (string) data_get($response->json(), 'error.message', $response->reason());
                $this->lastQuotaOrNetworkError = $this->isQuotaOrTransientError($status, $apiMessage);
                $this->lastError = "{$providerName} HTTP {$status}: ".mb_substr($apiMessage, 0, 180);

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
                if ($this->isSuspiciousUnbackedConfirmation($content, $allowWrites)) {
                    if (! $retriedFakeConfirm) {
                        $retriedFakeConfirm = true;
                        $messages[] = ['role' => 'assistant', 'content' => $content];
                        $messages[] = [
                            'role' => 'user',
                            'content' => 'PERINGATAN SISTEM: Balasan kamu barusan mengklaim transaksi/mutasi SUDAH tercatat, padahal BELUM ADA satu pun tool tulis yang berhasil dieksekusi dengan ok=true di giliran ini! Segera panggil tool tulis yang tepat sekarang (create_transaction / create_debt / record_debt_payment / update_debt), atau tanyakan info yang kurang ke user dengan jujur tanpa mengaku sudah tercatat.',
                        ];

                        continue;
                    }

                    $errReason = $this->tools->getLastWriteError() ?: 'belum ada tool pencatatan yang dieksekusi AI';

                    return "⚠️ Maaf, catatan belum tersimpan ke database ({$errReason}). Silakan kirim ulang pesan dengan format lebih singkat supaya langsung tercatat ya.";
                }

                return $content;
            }
        }

        $this->lastError = 'Asisten AI melebihi batas langkah pemanggilan tool.';

        return null;
    }

    private function isSuspiciousUnbackedConfirmation(string $replyText, bool $allowWrites): bool
    {
        if (! $allowWrites || $this->tools->getSuccessfulWriteTools() !== []) {
            return false;
        }

        return (bool) preg_match(
            '/\b(udah|sudah|beres|berhasil|sukses)\s+(tercatat|dicatat|dicatet|masuk|disimpan|diupdate|diperbarui|dihapus|dilunasi|lunas|disesuaikan|direset|dibersihkan)\b|\b(beres|aman)\s+(dicatat|dicatet|diproses|dilunasin?|masuk)\b/iu',
            $replyText
        );
    }

    private function isQuotaOrTransientError(int $status, string $apiMessage): bool
    {
        if (in_array($status, [429, 500, 502, 503, 504], true)) {
            return true;
        }

        return (bool) preg_match('/quota|resource_exhausted|rate.?limit|exceeded|limit reached|overloaded/i', $apiMessage);
    }

    /**
     * Convert Gemini uppercase JSON Schema types into standard lowercase JSON Schema,
     * allowing null values on optional properties so strict OpenAI/Groq validators don't reject omitted/null args.
     *
     * @param  array<string, mixed>  $schema
     * @param  list<string>  $requiredKeys
     * @return array<string, mixed>
     */
    private function lowercaseSchemaTypes(array $schema, array $requiredKeys = [], bool $isOptionalProperty = false): array
    {
        if (isset($schema['type']) && is_string($schema['type'])) {
            $lowerType = strtolower($schema['type']);
            $schema['type'] = $isOptionalProperty ? [$lowerType, 'null'] : $lowerType;
        }
        $childRequired = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        if (isset($schema['properties']) && is_array($schema['properties'])) {
            foreach ($schema['properties'] as $k => $prop) {
                if (is_array($prop)) {
                    $optional = ! in_array((string) $k, $childRequired, true);
                    $schema['properties'][$k] = $this->lowercaseSchemaTypes($prop, $childRequired, $optional);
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
