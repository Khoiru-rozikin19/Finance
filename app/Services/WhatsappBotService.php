<?php

namespace App\Services;

use App\Models\AiProfile;
use App\Models\Category;
use App\Models\Debt;
use App\Models\OrderReminder;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WaLog;
use App\Models\WhatsappSetting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class WhatsappBotService
{
    private ?string $ruleRejectionMessage = null;

    public function __construct(
        private readonly LedgerService $ledger,
        private readonly AiParserService $aiParser,
        private readonly DebtService $debts,
        private readonly ProductImportService $products,
        private readonly OrderReminderService $orderReminders,
    ) {}

    /**
     * Handle an incoming WhatsApp message (real webhook or web test simulator).
     *
     * @return array{status: string, reply: string, transaction?: Transaction|null, log?: WaLog}
     */
    public function handleIncomingMessage(
        User $user,
        string $senderNumber,
        string $rawText,
        ?string $imageBase64 = null,
        string $mimeType = 'image/jpeg',
        bool $dryRun = false
    ): array {
        $this->ruleRejectionMessage = null;
        $text = trim($rawText);
        $setting = $user->whatsappSetting()->firstOrCreate(['user_id' => $user->id]);

        if ($text === '' && ($imageBase64 === null || $imageBase64 === '')) {
            return [
                'status' => 'ignored',
                'reply' => 'Pesan kosong. Ketik "menu" untuk melihat panduan.',
            ];
        }

        // 0. Mode switching, AI profile switching (/ai), & memory reset commands
        if ($imageBase64 === null) {
            $modeReply = $this->tryHandleModeCommand($user, $setting, $text, $dryRun);
            if ($modeReply !== null) {
                return [
                    'status' => 'command',
                    'reply' => $modeReply,
                    'transaction' => null,
                ];
            }

            // 0a. Pure order reminder commands ("pesanan, ...", "pesanan <nama> selesai", "pesanan")
            $orderReply = $this->tryHandleOrderReminderCommand($user, $senderNumber, $text, $dryRun);
            if ($orderReply !== null) {
                return [
                    'status' => 'command',
                    'reply' => $orderReply,
                    'transaction' => null,
                ];
            }
        }

        // 0b. Per-message @alias override (e.g. "@llama budi hutang cfc" or "@deepseek analisa minggu ini")
        $availableProfiles = $this->aiParser->getAvailableProfiles($user, $setting);
        [$forcedProfile, $effectiveText] = $this->extractForcedAiProfile($text, $availableProfiles);

        $aiMode = $setting->effectiveAiMode();
        $aiReady = ($aiMode === 'finance') && $availableProfiles->isNotEmpty();

        // In Mode Chatbot Biasa ('chat'), skip rule-parser & skip DB logging (wa_logs),
        // giving AI read-only DB access + free general chat!
        if ($aiMode === 'chat') {
            $aiResult = $this->aiParser->runAssistant(
                user: $user,
                setting: $setting,
                mode: 'chat',
                text: $effectiveText,
                imageBase64: $imageBase64,
                mimeType: $mimeType,
                rememberMemory: ! $dryRun,
                preferredProfile: $forcedProfile,
                allowFallback: $forcedProfile === null
            );

            if ($aiResult === null) {
                $err = $this->aiParser->getLastError() ?: 'AI Chatbot belum bisa merespons saat ini.';

                return [
                    'status' => 'failed',
                    'reply' => "❌ {$err}",
                    'transaction' => null,
                ];
            }

            return [
                'status' => 'chat',
                'reply' => $this->appendModelAttribution($aiResult, $forcedProfile !== null),
                'transaction' => null,
            ];
        }

        // 1. Instant deterministic commands (only when not explicitly prefixed by @alias)
        if ($imageBase64 === null && $forcedProfile === null) {
            $commandReply = $this->tryHandleCommand($user, $setting, $text, $dryRun, allowRuleDebtPay: ! $aiReady);
            if ($commandReply !== null) {
                return [
                    'status' => 'command',
                    'reply' => $commandReply,
                    'transaction' => null,
                ];
            }
        }

        // 1b. Hybrid Fast-Path for concise repetitive konter shorthands (runs in finance mode when no image & no @alias)
        if ($imageBase64 === null && $forcedProfile === null && $aiMode === 'finance') {
            $fastResult = $this->tryHandleFastPath($user, $setting, $senderNumber, $text, $dryRun);
            if ($fastResult !== null) {
                return $fastResult;
            }
        }

        // 2. When AI-First ('finance' mode + profile ready) or explicit @alias is used, skip regex rules!
        //    Rule-based parser only runs when AI is off/unconfigured and no @alias was invoked.
        $source = 'wa_rule';
        $payload = (! $aiReady && $forcedProfile === null && $imageBase64 === null)
            ? $this->parseWithRules($user, $setting, $text)
            : null;

        if ($payload !== null) {
            if ($dryRun) {
                $walletName = ! empty($payload['wallet_id'])
                    ? (Wallet::where('user_id', $user->id)->find($payload['wallet_id'])?->name ?? '-')
                    : (! empty($payload['debtor_name']) ? 'Hutang '.$payload['debtor_name'] : '-');
                $catName = ! empty($payload['category_id'])
                    ? (Category::where('user_id', $user->id)->find($payload['category_id'])?->name ?? '-')
                    : '-';

                return [
                    'status' => 'preview',
                    'reply' => $this->formatPreviewReply($payload, $walletName, $catName, $source, $user),
                    'payload' => $payload,
                ];
            }

            $payload['source'] = $source;
            $payload['raw_message'] = $text;
            $tx = $this->ledger->recordTransaction($user, $payload);

            $log = WaLog::create([
                'user_id' => $user->id,
                'sender_number' => $senderNumber,
                'message_type' => 'text',
                'raw_message' => $payload['raw_message'],
                'parsed_payload' => $payload,
                'status' => 'processed',
                'transaction_id' => $tx->id,
            ]);

            return [
                'status' => 'processed',
                'reply' => $this->formatSuccessReply($tx),
                'transaction' => $tx,
                'log' => $log,
            ];
        }

        // 3. Mode Manajemen Keuangan AI (or explicit @alias summon)
        $aiError = null;
        if ($aiMode === 'finance' || $forcedProfile !== null) {
            $effectiveMode = $dryRun ? 'chat' : 'finance';
            $aiResult = $this->aiParser->runAssistant(
                user: $user,
                setting: $setting,
                mode: $effectiveMode,
                text: $effectiveText,
                imageBase64: $imageBase64,
                mimeType: $mimeType,
                rememberMemory: ! $dryRun,
                preferredProfile: $forcedProfile,
                allowFallback: $forcedProfile === null
            );

            if ($aiResult !== null) {
                $touchedTxId = $aiResult['transaction_id'] ?? null;
                $tx = $touchedTxId ? Transaction::where('user_id', $user->id)->find($touchedTxId) : null;
                $usedWrite = collect($aiResult['used_tools'] ?? [])->intersect([
                    'create_transaction',
                    'create_debt',
                    'record_debt_payment',
                    'update_debt',
                    'update_transaction',
                    'delete_transaction',
                    'delete_debt',
                    'reset_financial_data',
                    'update_product',
                    'batch_update_products',
                    'bulk_update_product_prices',
                    'adjust_wallet_balance',
                    'manage_wallet',
                    'manage_category_or_budget',
                ])->isNotEmpty();

                $logStatus = ($tx !== null || $usedWrite) ? 'processed' : 'chat';
                $replyWithModel = $this->appendModelAttribution($aiResult, $forcedProfile !== null);
                $log = null;

                if (! $dryRun) {
                    $log = WaLog::create([
                        'user_id' => $user->id,
                        'sender_number' => $senderNumber,
                        'message_type' => $imageBase64 !== null ? 'image' : 'text',
                        'raw_message' => $text !== '' ? $text : '[Foto]',
                        'parsed_payload' => [
                            'mode' => 'finance',
                            'model' => $aiResult['model_alias'],
                            'tools' => $aiResult['used_tools'] ?? [],
                            'reply' => $replyWithModel,
                        ],
                        'status' => $logStatus,
                        'transaction_id' => $tx?->id,
                    ]);
                }

                return [
                    'status' => $logStatus,
                    'reply' => $replyWithModel,
                    'transaction' => $tx,
                    'log' => $log,
                ];
            }

            $aiError = $this->aiParser->getLastError();
        }

        $errorMsg = $aiError
            ?: $this->ruleRejectionMessage
            ?: ($imageBase64 !== null
                ? 'Foto struk belum bisa dibaca (aktifkan Mode Manajemen Keuangan AI di menu Bot WhatsApp).'
                : 'Nominal atau format transaksi belum dikenali. Contoh: "makan 20rb cash" atau "jual pulsa modal 14875 jual 17000 cash".');

        $log = null;
        if (! $dryRun) {
            $log = WaLog::create([
                'user_id' => $user->id,
                'sender_number' => $senderNumber,
                'message_type' => $imageBase64 !== null ? 'image' : 'text',
                'raw_message' => $text !== '' ? $text : '[Foto Struk]',
                'parsed_payload' => null,
                'status' => 'failed',
                'error_message' => $errorMsg,
            ]);
        }

        return [
            'status' => 'failed',
            'reply' => "❌ {$errorMsg}",
            'transaction' => null,
            'log' => $log,
        ];
    }

    private function tryHandleModeCommand(User $user, WhatsappSetting $setting, string $text, bool $dryRun): ?string
    {
        $lower = mb_strtolower(trim($text));

        if (in_array($lower, ['/reset', 'reset chat'], true)) {
            if (! $dryRun) {
                $this->aiParser->clearMemory($user);
            }

            return '🧹 Memori percakapan AI sementara sudah direset.';
        }

        if (preg_match('/^\/?kode\s+produk(?:\s+(.+))?$/iu', $lower, $m) || in_array($lower, ['/produk', 'daftar produk'], true)) {
            $filter = trim((string) ($m[1] ?? ''));
            $productsQuery = $user->products()
                ->where('is_active', true)
                ->orderByRaw('COALESCE(category_group, \'\') ASC')
                ->orderByRaw('CASE WHEN custom_code IS NOT NULL AND custom_code != \'\' THEN 0 ELSE 1 END ASC')
                ->orderBy('cost_price')
                ->orderBy('name');

            if ($filter !== '') {
                $like = '%'.$filter.'%';
                $productsQuery->where(function ($q) use ($like): void {
                    $q->where('server_code', 'like', $like)
                        ->orWhere('custom_code', 'like', $like)
                        ->orWhere('category_group', 'like', $like)
                        ->orWhere('name', 'like', $like);
                });
            }

            $products = $productsQuery->get();

            if ($products->isEmpty()) {
                return $filter !== ''
                    ? "📦 Tidak ada produk aktif yang cocok dengan \"*{$filter}*\"."
                    : '📦 Belum ada produk aktif terdaftar. Tambahkan atau impor daftar harga di menu *Produk & Harga* di website.';
            }

            $header = $filter !== ''
                ? "🏷️ *Daftar Produk (Filter: \"{$filter}\")* ({$products->count()} produk)"
                : "🏷️ *Daftar Lengkap Produk & Harga* ({$products->count()} produk)";

            $lines = [$header];

            foreach ($products->groupBy(fn (Product $p) => trim((string) ($p->category_group ?: 'Lainnya'))) as $groupName => $items) {
                $lines[] = '';
                $lines[] = "📁 *{$groupName}* ({$items->count()})";
                foreach ($items as $p) {
                    $codeLabel = ($p->custom_code && $p->custom_code !== $p->server_code)
                        ? "`{$p->custom_code}` (`{$p->server_code}`)"
                        : "`{$p->server_code}`";
                    $modalText = 'Rp '.number_format($p->cost_price, 0, ',', '.');
                    $sellText = $p->sell_price !== null
                        ? 'Rp '.number_format($p->sell_price, 0, ',', '.')
                        : '_belum diset_';
                    $lines[] = "• {$codeLabel} · {$p->name} — Modal {$modalText} | Jual {$sellText}";
                }
            }

            $lines[] = '';
            $lines[] = '_Cara pakai: `jual <kode>`, `kasbon <nama> <kode>`, atau `<nama> ambil <kode>`._';
            if ($filter === '') {
                $lines[] = '_Filter cepat: ketik `/kode produk xl` atau `/kode produk tsel`._';
            }

            return implode("\n", $lines);
        }

        if (preg_match('/^\/?kode\s+kategori$/iu', $lower) || in_array($lower, ['/kategori', 'daftar kategori'], true)) {
            $categories = $user->categories()
                ->orderBy('scope')
                ->orderBy('type')
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get();

            if ($categories->isEmpty()) {
                return '🗂️ Belum ada kategori terdaftar.';
            }

            $typeLabels = [
                'sale' => 'Penjualan',
                'income' => 'Pemasukan',
                'expense' => 'Pengeluaran',
                'transfer' => 'Transfer/Kulak',
                'adjustment' => 'Penyesuaian',
            ];

            $lines = ["🗂️ *Daftar Lengkap Kategori* ({$categories->count()} kategori)"];

            foreach ($categories->groupBy('scope') as $scope => $items) {
                $scopeTitle = $scope === 'konter' ? '🏪 *RUANG KONTER*' : '🏠 *RUANG PRIBADI*';
                $lines[] = '';
                $lines[] = $scopeTitle;
                foreach ($items as $cat) {
                    $typeLabel = $typeLabels[$cat->type] ?? ucfirst((string) $cat->type);
                    $lines[] = "• *{$cat->name}* `[{$typeLabel}]`";
                    $kws = collect($cat->keywords ?? [])
                        ->map(fn ($k) => trim((string) $k))
                        ->filter()
                        ->map(fn (string $k) => "`{$k}`")
                        ->implode(', ');
                    if ($kws !== '') {
                        $lines[] = "  Kata kunci: {$kws}";
                    }
                }
            }

            $lines[] = '';
            $lines[] = '_Kata kunci dipakai otomatis saat mencatat transaksi lewat Fast-Path maupun AI._';

            return implode("\n", $lines);
        }

        if (in_array($lower, ['/kode', 'kode', '/fast', '/shortcut'], true)) {
            $wallets = $user->wallets()->where('is_active', true)->get();
            $walletHints = $wallets->map(function (Wallet $w): string {
                $aliases = collect($w->aliases ?? [])->filter()->implode(', ');
                if ($w->type === 'cash' && $aliases === '') {
                    $aliases = 'c, cash';
                }

                return $aliases !== '' ? "*{$w->name}* (`{$aliases}`)" : "*{$w->name}*";
            })->implode(' · ');

            $customProds = $user->products()
                ->whereNotNull('custom_code')
                ->where('custom_code', '!=', '')
                ->limit(10)
                ->get()
                ->map(fn (Product $p) => "`{$p->custom_code}`")
                ->implode(', ');

            $lines = [
                '⚡ *Daftar Kode Fast-Path FinBot (Instan)*',
            ];

            if ($walletHints !== '') {
                $lines[] = '';
                $lines[] = '💳 *Alias Dompet:*';
                $lines[] = $walletHints;
            }

            if ($customProds !== '') {
                $lines[] = '🏷️ *Kode Produk Custom:* '.$customProds;
            }

            $lines = array_merge($lines, [
                '',
                '*1. Jualan & Jasa TF* _(default masuk Cash)_',
                '• `jual cfc` · `jual cfc d2` · `jual cfc 15k d2`',
                '• `jual ok 23150, 25k` · `jual ok 23150, 25k d2`',
                '• `jual d1 15k, 18k` · `tf b 900 910` · `js d2 150k 155k`',
                '_(Bisa kirim banyak baris sekaligus dalam 1 chat!)_',
                '',
                '*2. Kasbon & Pinjam Saldo* _(bisa singkat `kb`)_',
                '• Produk kode: `kasbon rijal cfc` · `kasbon rijal cfc 15k`',
                '• Produk bebas/OK: `kasbon rijal ok 23150, 25k`',
                '• Pakai DP: `kasbon nopa cfc dp 10` · `kasbon andra ok 23150, 25k dp 10k d2`',
                '• Pinjam tanpa laba: `kasbon rina c 20k` · `kasbon edo d2 50`',
                '',
                '*3. Pelunasan & Cicilan* _(Piutang & Hutang/Titipan · default Cash)_',
                '• Lunas penuh: `eca lunas` · `eca lunas d1` · `mbak maryam lunas, ok`',
                '• Titipan jadi produk: `mbak maryam lunas akrab69`',
                '• Cicil: `dimas cicil 50` · `dimas cicil 50k d2` · `dimas bayar 28rb b`',
                '',
                '*4. Titip Saldo/Uang & Ambil dari Titipan* _(Hutang Kita, non-laba saat titip)_',
                '• Catat titip: `nopa titip d1 200k` · `nopa titip 200k`',
                '• Ambil produk/transfer: `sarman ambil akrab69` · `sarman ambil ok 23150, 25k` · `sarman ambil d2 200k, 205k`',
                '• Jika titipan kurang: tambah dompet/kasbon di belakang (`sarman ambil b 150k, 155k cash` · `... kasbon`)',
                '',
                '*5. Pemasukan Jasa & Pengeluaran* _(default Cash)_',
                '• Jasa murni (masuk omzet & laba): `masuk c 20k` · `masuk d2 15 hapus iklan`',
                '• Keluar: `beli jajan 5k` · `beli jajan 5k d1` · `bayar wifi 300k`',
                '• Singkat: `jajan 5k` · `makan 15 d1` · `ngopi 10` · `parkir 2`',
                '',
                '*6. Ubah Saldo Tanpa Laba* _(non-omzet & non-pengeluaran)_',
                '• Tambah saldo: `tambah d2 1050k` · `tambah saldo c 500k` · `tambah 1050k d2`',
                '• Kurang saldo: `kurang c 50k` · `kurangi d2 20k salah hitung`',
                '• Cocokkan fisik: `opname c 7444k` · `set saldo d2 1137580`',
                '',
                '*7. Pindah Saldo & Cek Cepat*',
                '• Pindah: `pindah 32k c ke d2` · `tf c b 6.8jt`',
                '• Cek: `saldo` · `kasbon` · `rekap` · `rekap bulan ini` · `batal`',
                '• Daftar lengkap: `/kode produk` · `kode kategori` _(filter: `/kode produk xl`)_',
                '• Kontrol AI: `/ai` · `/mode keuangan` · `/mode chat` · `/reset`',
                '',
                '*8. Pengingat Pesanan* _(Non-keuangan, notif per jam)_',
                '• Tambah: `pesanan, Mbak Maryam, paket akrab69 titip uang, 7wib`',
                '• Selesai: `pesanan mbak maryam selesai` · Lihat: `pesanan`',
            ]);

            return implode("\n", $lines);
        }

        if (in_array($lower, ['/ai', 'cek ai', 'daftar ai'], true)) {
            $profiles = $this->aiParser->getAvailableProfiles($user, $setting);
            if ($profiles->isEmpty()) {
                return '❌ Belum ada profil model AI aktif. Tambahkan API Key Gemini, Groq (Llama), atau DeepSeek di web `/whatsapp`.';
            }

            $lines = ['🧠 *Daftar Model AI Aktif*'];
            foreach ($profiles as $p) {
                $star = $p->is_default ? ' ★ _(Aktif)_' : '';
                $vision = $p->supports_vision ? ' · 📷' : '';
                $lines[] = "• `@{$p->alias}` — *{$p->label}* (`{$p->model}`){$vision}{$star}";
            }
            $lines[] = '';
            $lines[] = 'Ganti default: `/ai <nama>` (contoh: `/ai llama`)';
            $lines[] = 'Suruh 1x saja: `@<nama> pesanmu` (contoh: `@deepseek analisa laba`)';

            return implode("\n", $lines);
        }

        if (preg_match('/^\/ai\s+([a-z0-9._-]+)$/i', trim($text), $aiMatch)) {
            $reqAlias = mb_strtolower($aiMatch[1]);
            $profiles = $user->aiProfiles()->where('is_active', true)->get();
            $target = $profiles->first(fn (AiProfile $p) => mb_strtolower($p->alias) === $reqAlias)
                ?? $profiles->first(fn (AiProfile $p) => mb_strtolower($p->provider) === $reqAlias);

            if (! $target) {
                $avail = $profiles->pluck('alias')->map(fn ($a) => "`{$a}`")->implode(', ');

                return "❌ Profil AI `{$reqAlias}` belum terdaftar.".($avail !== '' ? " Pilihan tersedia: {$avail}." : ' Tambah dulu di menu `/whatsapp`.');
            }

            if (empty($target->api_key)) {
                return "❌ API Key untuk *{$target->label}* masih kosong. Isi dulu di menu `/whatsapp`.";
            }

            if (! $dryRun) {
                $user->aiProfiles()->update(['is_default' => false]);
                $target->update(['is_default' => true]);
                $settingUpdates = [
                    'ai_provider' => $target->provider,
                    'ai_model' => $target->model,
                    'ai_api_key' => $target->api_key,
                ];
                if ($setting->effectiveAiMode() === 'off') {
                    $settingUpdates['ai_mode'] = 'finance';
                    $settingUpdates['ai_enabled'] = true;
                }
                $setting->update($settingUpdates);
                $this->aiParser->clearMemory($user);
            }

            return "✅ Model AI utama sekarang beralih ke *{$target->label}* (`{$target->model}`). Kamu tetap bisa memanggil model lain kapan saja pakai `@nama`.";
        }

        if (in_array($lower, ['/mode', 'cek mode'], true)) {
            $label = match ($setting->effectiveAiMode()) {
                'finance' => 'Mode Manajemen Keuangan (AI-First · Baca + Ubah DB)',
                'chat' => 'Mode Chatbot Biasa (Gemini/AI + Baca DB, Tanpa Log)',
                default => 'Nonaktif (Hanya Rule Parser)',
            };
            $activeProfile = $this->aiParser->getAvailableProfiles($user, $setting)->firstWhere('is_default', true);
            $modelInfo = $activeProfile ? "\n🧠 *Model Utama:* {$activeProfile->label} (`@{$activeProfile->alias}`)" : '';

            return implode("\n", [
                "🤖 *Mode AI Aktif:* {$label}{$modelInfo}",
                'Ganti mode & model kapan saja:',
                '• `/mode keuangan` · `/mode chat` · `/mode off`',
                '• `/ai` (lihat 3 model) · `/ai llama` · `/reset`',
            ]);
        }

        if (in_array($lower, ['/mode keuangan', '/mode finance'], true)) {
            if ($this->aiParser->getAvailableProfiles($user, $setting)->isEmpty()) {
                return '❌ Provider / API Key AI belum diatur di web `/whatsapp`.';
            }
            if (! $dryRun) {
                $setting->update(['ai_mode' => 'finance', 'ai_enabled' => true]);
                $this->aiParser->clearMemory($user);
            }

            return '✅ Beralih ke *Mode Manajemen Keuangan*. AI sekarang bisa mencatat, mengedit, menghapus, dan menganalisis database keuanganmu.';
        }

        if (in_array($lower, ['/mode chat', '/mode chatbot'], true)) {
            if ($this->aiParser->getAvailableProfiles($user, $setting)->isEmpty()) {
                return '❌ Provider / API Key AI belum diatur di web `/whatsapp`.';
            }
            if (! $dryRun) {
                $setting->update(['ai_mode' => 'chat', 'ai_enabled' => true]);
                $this->aiParser->clearMemory($user);
            }

            return '💬 Beralih ke *Mode Chatbot Biasa*. Kamu bebas bertanya apa saja seperti di aplikasi Gemini (tetap bisa cek isi data web, tanpa mencatat log DB).';
        }

        if ($lower === '/mode off') {
            if (! $dryRun) {
                $setting->update(['ai_mode' => 'off', 'ai_enabled' => false]);
            }

            return '⛔ Kedua mode AI dimatikan. Bot sekarang hanya memakai Rule Parser cepat & perintah standar (`saldo`, `rekap`, `hutang`).';
        }

        return null;
    }

    /**
     * Detect per-message "@alias <prompt>" override against user's configured AI profiles.
     *
     * @param  Collection<int, AiProfile>  $profiles
     * @return array{0: ?AiProfile, 1: string}
     */
    private function extractForcedAiProfile(string $text, Collection $profiles): array
    {
        if ($profiles->isEmpty()) {
            return [null, $text];
        }

        if (preg_match('/^@([a-z0-9._-]+)(?:\s+(.*)|$)$/isu', $text, $m)) {
            $token = mb_strtolower($m[1]);
            $matched = $profiles->first(fn (AiProfile $p) => mb_strtolower($p->alias) === $token)
                ?? $profiles->first(fn (AiProfile $p) => mb_strtolower($p->provider) === $token);

            if ($matched) {
                $remainder = trim((string) ($m[2] ?? ''));

                return [$matched, $remainder !== '' ? $remainder : $text];
            }
        }

        return [null, $text];
    }

    /**
     * Append a discreet model badge when user called @alias or automatic 429 fallback ran.
     *
     * @param  array<string, mixed>  $aiResult
     */
    private function appendModelAttribution(array $aiResult, bool $wasForced): string
    {
        $reply = (string) ($aiResult['reply'] ?? '');

        if (! empty($aiResult['was_fallback']) || $wasForced) {
            return $reply."\n\n_Dijawab oleh {$aiResult['model_label']} (@{$aiResult['model_alias']})_";
        }

        return $reply;
    }

    /**
     * Find user authorized for a given WhatsApp phone number.
     */
    public function resolveUserByPhone(string $rawPhone): ?User
    {
        $normalized = self::normalizePhone($rawPhone);
        if ($normalized === '') {
            return null;
        }

        $users = User::with('whatsappSetting')->get();

        foreach ($users as $user) {
            $primary = self::normalizePhone((string) $user->whatsapp_number);
            if ($primary !== '' && $primary === $normalized) {
                return $user;
            }

            $allowed = collect($user->whatsappSetting?->allowed_numbers ?? [])
                ->map(fn ($num) => self::normalizePhone((string) $num))
                ->filter()
                ->all();

            if (in_array($normalized, $allowed, true)) {
                return $user;
            }
        }

        return null;
    }

    public static function normalizePhone(string $raw): string
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if ($digits === '') {
            return '';
        }
        if (str_starts_with($digits, '0')) {
            return '62'.substr($digits, 1);
        }
        if (str_starts_with($digits, '8')) {
            return '62'.$digits;
        }

        return $digits;
    }

    private function tryHandleCommand(User $user, WhatsappSetting $setting, string $text, bool $dryRun, bool $allowRuleDebtPay = true): ?string
    {
        $lower = mb_strtolower(trim($text));

        if (in_array($lower, ['menu', 'help', 'bantuan', 'format', '?'], true)) {
            return implode("\n", [
                '📒 *Panduan Bot FinBot Ledger*',
                '',
                '• *Jual Pakai Kode Produk:*',
                '  `jual S15 cash` atau `jual t15 hutang dimas`',
                '• *Jual Manual (Laba = Jual - Modal):*',
                '  `jual pulsa modal 20500 masuk ke dana 23000`',
                '  `jual dana 15k masuk ke cash untung 3k`',
                '• *Bayar Campuran + Hutang:*',
                '  `jual pulsa modal 50250 jual 53000 cash 15rb dana 10rb hutang dimas`',
                '• *Hutang & Cicilan:*',
                '  `cek hutang` · `dimas bayar hutang 28rb ke bca`',
                '• *Kulak / Pengeluaran / Laporan:*',
                '  `kulak server 1jt bca` · `makan 20rb cash`',
                '  `saldo` · `rekap` · `untung` · `batal`',
                '• *Mode AI & Kode Cepat:*',
                '  `/kode` · `/ai` · `/mode keuangan` · `/mode chat` · `/reset`',
            ]);
        }

        if (in_array($lower, ['saldo', 'cek saldo'], true)) {
            $wallets = $user->wallets()->where('is_active', true)->get();
            if ($wallets->isEmpty()) {
                return 'Belum ada dompet aktif.';
            }

            $lines = ['💳 *Saldo Dompet Bersama*'];
            foreach ($wallets as $w) {
                $tag = $w->is_server_balance ? ' [Server]' : '';
                $lines[] = "• {$w->name}{$tag}: Rp ".number_format($w->balance, 0, ',', '.');
            }
            $lines[] = '--------------------';
            $lines[] = '*Total Saldo Nyata:* Rp '.number_format((int) $wallets->sum('balance'), 0, ',', '.');

            $openReceivable = (int) $user->debts()->where('type', 'receivable')->whereIn('status', ['unpaid', 'partial'])->sum('remaining_amount');
            if ($openReceivable > 0) {
                $lines[] = '📒 Piutang Pelanggan (Terpisah): Rp '.number_format($openReceivable, 0, ',', '.');
            }

            return implode("\n", $lines);
        }

        if (in_array($lower, ['cek hutang', 'daftar hutang', 'hutang', 'piutang', 'cek piutang', 'kasbon', 'cek kasbon', 'daftar kasbon'], true)) {
            $openDebts = $user->debts()
                ->whereIn('status', ['unpaid', 'partial'])
                ->where('remaining_amount', '>', 0)
                ->orderByDesc('remaining_amount')
                ->orderBy('created_at')
                ->get();

            if ($openDebts->isEmpty()) {
                return '✅ Tidak ada catatan hutang atau piutang yang belum lunas saat ini.';
            }

            $receivables = $openDebts->where('type', 'receivable');
            $payables = $openDebts->where('type', 'payable');
            $lines = ['📒 *Daftar Hutang & Piutang Aktif*'];

            if ($receivables->isNotEmpty()) {
                $lines[] = '';
                $lines[] = '*A. Piutang Pelanggan (Belum Dibayar):*';
                $no = 1;
                foreach ($receivables->groupBy('normalized_name') as $group) {
                    $name = $group->first()->debtor_name;
                    $sum = (int) $group->sum('remaining_amount');
                    $cnt = $group->count();
                    $noteTag = $cnt > 1 ? " ({$cnt} catatan)" : '';
                    $lines[] = "{$no}. *{$name}*: Rp ".number_format($sum, 0, ',', '.').$noteTag;
                    $no++;
                }
                $lines[] = '--------------------';
                $lines[] = 'Total Piutang: *Rp '.number_format((int) $receivables->sum('remaining_amount'), 0, ',', '.').'*';
            }

            if ($payables->isNotEmpty()) {
                $lines[] = '';
                $lines[] = '*B. Hutang Kita / Titipan Orang:*';
                $no = 1;
                foreach ($payables->groupBy('normalized_name') as $group) {
                    $name = $group->first()->debtor_name;
                    $sum = (int) $group->sum('remaining_amount');
                    $cnt = $group->count();
                    $noteTag = $cnt > 1 ? " ({$cnt} catatan)" : '';
                    $lines[] = "{$no}. *{$name}*: Rp ".number_format($sum, 0, ',', '.').$noteTag;
                    $no++;
                }
                $lines[] = '--------------------';
                $lines[] = 'Total Hutang Kita: *Rp '.number_format((int) $payables->sum('remaining_amount'), 0, ',', '.').'*';
            }

            $lines[] = '';
            $lines[] = '_Pelunasan cepat:_ `nama lunas c` atau `nama bayar 20rb cash`';

            return implode("\n", $lines);
        }

        // Debt payment commands (rule fallback when AI is off):
        if ($allowRuleDebtPay) {
            $debtPayReply = $this->tryHandleDebtPaymentCommand($user, $lower, $dryRun);
            if ($debtPayReply !== null) {
                return $debtPayReply;
            }
        }

        if (in_array($lower, ['rekap', 'hari ini', 'rekap hari ini', 'untung', 'untung hari ini', 'laba'], true)) {
            $todayStart = CarbonImmutable::now()->startOfDay();
            $todayTx = $user->transactions()->with('debt')->where('transacted_at', '>=', $todayStart)->get();

            $omzet = (int) $todayTx->where('scope', 'konter')->whereIn('type', ['sale', 'income'])->sum('amount');
            $grossProfit = (int) $todayTx->where('type', 'sale')->sum(fn (Transaction $t) => $t->realizedProfitAmount());
            $pendingProfit = (int) $todayTx->where('type', 'sale')->sum(fn (Transaction $t) => $t->pendingDebtProfitAmount());
            $konterIncome = (int) $todayTx->where('scope', 'konter')->where('type', 'income')->sum('amount');
            $konterExpense = (int) $todayTx->where('scope', 'konter')->where('type', 'expense')->sum('amount');
            $netProfit = $grossProfit + $konterIncome - $konterExpense;
            $pribadiExpense = (int) $todayTx->where('scope', 'pribadi')->where('type', 'expense')->sum('amount');
            $receivablePaidToday = (int) $user->debtPayments()
                ->where('paid_at', '>=', $todayStart)
                ->whereHas('debt', fn ($q) => $q->where('type', 'receivable'))
                ->sum('amount');

            $lines = [
                '📊 *Rekap Hari Ini ('.CarbonImmutable::now()->format('d M Y').')*',
                "• Total transaksi: {$todayTx->count()}x",
                '• Omzet Konter: Rp '.number_format($omzet, 0, ',', '.'),
                '• Laba Bersih Konter (Masuk Kas): '.($netProfit >= 0 ? '+' : '-').'Rp '.number_format(abs($netProfit), 0, ',', '.'),
            ];
            if ($pendingProfit > 0) {
                $lines[] = '• Potensi Laba di Piutang: +Rp '.number_format($pendingProfit, 0, ',', '.').' (belum dibayar)';
            }
            if ($receivablePaidToday > 0) {
                $lines[] = '• Pelunasan Piutang Masuk Hari Ini: +Rp '.number_format($receivablePaidToday, 0, ',', '.');
            }
            $lines[] = '• Pengeluaran Pribadi: Rp '.number_format($pribadiExpense, 0, ',', '.');

            return implode("\n", $lines);
        }

        if (in_array($lower, ['untung bulan ini', 'rekap bulan ini', 'bulan ini'], true)) {
            $monthStart = CarbonImmutable::now()->startOfMonth();
            $monthTx = $user->transactions()->with('debt')->where('transacted_at', '>=', $monthStart)->get();

            $omzet = (int) $monthTx->where('scope', 'konter')->whereIn('type', ['sale', 'income'])->sum('amount');
            $grossProfit = (int) $monthTx->where('type', 'sale')->sum(fn (Transaction $t) => $t->realizedProfitAmount());
            $pendingProfit = (int) $monthTx->where('type', 'sale')->sum(fn (Transaction $t) => $t->pendingDebtProfitAmount());
            $konterIncome = (int) $monthTx->where('scope', 'konter')->where('type', 'income')->sum('amount');
            $konterExpense = (int) $monthTx->where('scope', 'konter')->where('type', 'expense')->sum('amount');
            $netProfit = $grossProfit + $konterIncome - $konterExpense;
            $pribadiExpense = (int) $monthTx->where('scope', 'pribadi')->where('type', 'expense')->sum('amount');
            $receivablePaidMonth = (int) $user->debtPayments()
                ->where('paid_at', '>=', $monthStart)
                ->whereHas('debt', fn ($q) => $q->where('type', 'receivable'))
                ->sum('amount');

            $lines = [
                '📈 *Rekap Bulan '.CarbonImmutable::now()->translatedFormat('F Y').'*',
                '• Omzet Konter: Rp '.number_format($omzet, 0, ',', '.'),
                '• Laba Bersih Konter (Masuk Kas): '.($netProfit >= 0 ? '+' : '-').'Rp '.number_format(abs($netProfit), 0, ',', '.'),
            ];
            if ($pendingProfit > 0) {
                $lines[] = '• Potensi Laba di Piutang: +Rp '.number_format($pendingProfit, 0, ',', '.').' (belum dibayar)';
            }
            if ($receivablePaidMonth > 0) {
                $lines[] = '• Pelunasan Piutang Masuk: +Rp '.number_format($receivablePaidMonth, 0, ',', '.');
            }
            $lines[] = '• Pengeluaran Pribadi: Rp '.number_format($pribadiExpense, 0, ',', '.');

            return implode("\n", $lines);
        }

        if (in_array($lower, ['batal', 'hapus terakhir', 'undo'], true)) {
            if ($dryRun) {
                return 'Mode simulasi: perintah `batal` akan menghapus transaksi WA terakhir (< 15 menit).';
            }

            $lastTx = $user->transactions()
                ->where('source', 'like', 'wa_%')
                ->where('created_at', '>=', now()->subMinutes(15))
                ->latest('id')
                ->first();

            if (! $lastTx) {
                return 'Tidak ada transaksi WA dalam 15 menit terakhir yang bisa dibatalkan.';
            }

            $title = $lastTx->title;
            $amt = number_format($lastTx->amount, 0, ',', '.');
            $this->ledger->deleteTransaction($user, $lastTx);

            return "↩️ Transaksi *{$title}* (Rp {$amt}) dibatalkan dan saldo dompet telah dikembalikan.";
        }

        return null;
    }

    private function tryHandleDebtPaymentCommand(User $user, string $lower, bool $dryRun): ?string
    {
        $debtorRaw = '';
        $amountNum = '';
        $amountUnit = '';
        $walletHint = '';

        if (preg_match('/^([a-z0-9][a-z0-9\s]{0,35}?)\s+(?:bayar|lunas(?:i|in)?|cicil|nyicil)\s+(?:hutang|piutang)(.*)$/u', $lower, $m)) {
            $debtorRaw = trim($m[1]);
            $tail = trim($m[2]);
        } elseif (preg_match('/^(?:bayar|lunas(?:i|in)?|cicil)\s+(?:hutang|piutang)\s+([a-z0-9][a-z0-9\s]{0,35}?)(?:\s+(\d+(?:[.,]\d+)?\s*(?:jt|juta|rb|ribu|k)?.*))?$/u', $lower, $m)) {
            $debtorRaw = trim($m[1]);
            $tail = trim($m[2] ?? '');
            // Trim wallet words out of debtorRaw if amount omitted
            $debtorRaw = trim((string) preg_replace('/\b(?:ke|masuk(?:\s+ke)?|via|di)\s+.*$/u', '', $debtorRaw));
        } else {
            return null;
        }

        $wallets = $user->wallets()->where('is_active', true)->get();
        $nonServerWallets = $wallets->where('is_server_balance', false)->values();
        $defaultWallet = $nonServerWallets->first(fn (Wallet $w) => $w->type === 'cash') ?? $nonServerWallets->first() ?? $wallets->first();

        [$detectedWallet] = $this->detectWallets($lower, $wallets);
        $targetWallet = $detectedWallet ?? $defaultWallet;

        $amount = 0;
        if (isset($tail) && preg_match('/(\d+(?:[.,]\d+)?)\s*(jt|juta|rb|ribu|k)?\b/u', $tail, $am)) {
            $amount = $this->parseAmountToken($am[1], $am[2] ?? '');
        } elseif (str_contains($lower, 'lunas')) {
            $norm = DebtService::normalizeName($debtorRaw);
            $amount = (int) $user->debts()
                ->where('normalized_name', $norm)
                ->where('type', 'receivable')
                ->whereIn('status', ['unpaid', 'partial'])
                ->sum('remaining_amount');
        }

        if ($amount <= 0) {
            return "❌ Sebutkan nominal pembayaran hutang {$debtorRaw} (atau ketik *{$debtorRaw} lunasi hutang*).";
        }

        if ($dryRun) {
            return "🔍 *Preview Bayar Hutang:* {$debtorRaw} bayar Rp ".number_format($amount, 0, ',', '.').' → '.($targetWallet?->name ?? 'Kas');
        }

        try {
            $res = $this->debts->recordPaymentByName($user, $debtorRaw, $amount, $targetWallet, 'receivable', "WA: {$lower}");
        } catch (InvalidArgumentException $e) {
            return '❌ '.$e->getMessage();
        }

        $lines = [
            '✅ *Pembayaran Hutang Tercatat!*',
            "• Penghutang: *{$res['debtor_name']}*",
            '• Dibayar: Rp '.number_format($res['paid_now'], 0, ',', '.').($res['wallet_name'] ? " → *{$res['wallet_name']}*" : ''),
            '• Sisa Hutang: '.($res['remaining_after'] === 0 ? '*LUNAS*' : 'Rp '.number_format($res['remaining_after'], 0, ',', '.')),
        ];

        if ($targetWallet) {
            $targetWallet->refresh();
            $lines[] = "• Saldo {$targetWallet->name}: Rp ".number_format($targetWallet->balance, 0, ',', '.');
        }

        return implode("\n", $lines);
    }

    /**
     * Rule-based parser using dynamic user wallets, products & categories from DB.
     *
     * @return array<string, mixed>|null
     */
    private function parseWithRules(User $user, WhatsappSetting $setting, string $text): ?array
    {
        $lower = mb_strtolower($text);

        // Guard: skip rule parser for conversational questions so AI handles Q&A/chat safely
        if (str_contains($lower, '?')
            || preg_match('/^(apa|apakah|bagaimana|gimana|kenapa|mengapa|berapa|siapa|kapan|mana|tolong|jelaskan|kasih|coba|hitungin|menurutmu|halo|hai|hi|pagi|siang|sore|malam)\b/u', $lower)
            || preg_match('/\b(dong|nih|ya\??|sih|gimana|berapa|bagaimana|kenapa|tolong|saran|tips)\b/u', $lower)) {
            return null;
        }

        $wallets = $user->wallets()->where('is_active', true)->get();
        $categories = $user->categories()->get();

        if ($wallets->isEmpty()) {
            return null;
        }

        $serverWallet = $setting->defaultServerWallet
            ?? $wallets->firstWhere('is_server_balance', true);

        $nonServerWallets = $wallets->where('is_server_balance', false)->values();
        $defaultWallet = $nonServerWallets->first(fn (Wallet $w) => $w->type === 'cash')
            ?? $nonServerWallets->first()
            ?? $wallets->first();

        [$sourceWallet, $destWallet] = $this->detectWallets($lower, $wallets);

        // 0. Check Konter Sale / Tarik Tunai / Product Code Sale / Split-Payment & Debt
        $salePayload = $this->tryParseUnifiedSale($user, $text, $lower, $wallets, $categories, $serverWallet, $defaultWallet, $nonServerWallets);
        if ($salePayload !== null) {
            return $salePayload;
        }
        // If sale parser set an explicit validation rejection (e.g. "jual pulsa modal 15200 masuk ke hutang dimas" missing jual price),
        // STOP before falling through to regular expense/income!
        if ($this->ruleRejectionMessage !== null) {
            return null;
        }

        if ($fastAdj = $this->parseBalanceAdjustmentLine($text, $wallets, $defaultWallet)) {
            if ($fastAdj['kind'] === 'transaction') {
                return $fastAdj['payload'];
            }
        }

        // 1. Check Transfer / Kulak Saldo Server
        if (preg_match('/\b(kulak|deposit|isi\s?server|tf|transfer|top\s?up|pindah)\b/u', $lower)) {
            $amount = $this->extractSingleAmount($lower);
            if ($amount <= 0) {
                return null;
            }

            $fromWallet = $sourceWallet ?? $defaultWallet;
            $toWallet = $destWallet;

            $isKulak = (bool) preg_match('/\b(kulak|deposit|isi\s?server|chip|pulsa|mitra|digipos)\b/u', $lower);

            if ($isKulak && $fromWallet->is_server_balance && $toWallet && ! $toWallet->is_server_balance) {
                [$fromWallet, $toWallet] = [$toWallet, $fromWallet];
            } elseif ($isKulak && $fromWallet->is_server_balance && $toWallet === null) {
                $toWallet = $fromWallet;
                $fromWallet = $defaultWallet;
            } elseif ($toWallet === null && $serverWallet && preg_match('/\b(server|chip|deposit|pulsa|kulak|mitra|digipos)\b/u', $lower)) {
                $toWallet = $serverWallet;
            }

            if ($toWallet === null || $toWallet->id === $fromWallet->id) {
                return null;
            }

            $transferCat = $categories->firstWhere('type', 'transfer');

            return [
                'scope' => $toWallet->is_server_balance ? 'konter' : ($transferCat?->scope ?? 'pribadi'),
                'type' => 'transfer',
                'title' => $this->cleanTitle($text, $wallets),
                'amount' => $amount,
                'cost_amount' => 0,
                'wallet_id' => $fromWallet->id,
                'target_wallet_id' => $toWallet->id,
                'category_id' => $transferCat?->id,
            ];
        }

        // 2. Standard single-amount income / expense
        $amount = $this->extractSingleAmount($lower);
        if ($amount <= 0) {
            return null;
        }

        $matchedCategory = $this->matchCategory($lower, $categories);
        $type = $matchedCategory?->type ?? 'expense';
        $scope = $matchedCategory?->scope ?? 'pribadi';

        if (preg_match('/\b(admin|tarik\s?tunai|jasa|gaji|bonus|omzet|pendapatan|terima)\b/u', $lower)) {
            $type = 'income';
            if (preg_match('/\b(admin|tarik|jasa|konter|omzet)\b/u', $lower)) {
                $scope = 'konter';
            }
        } elseif (preg_match('/\b(konter|wifi konter|listrik konter|nota|plastik)\b/u', $lower)) {
            $type = 'expense';
            $scope = 'konter';
        }

        if ($type === 'sale') {
            // Never record an untracked `sale` with cost_amount = 0 unless caught by tryParseUnifiedSale!
            $this->ruleRejectionMessage = 'Format penjualan membutuhkan *harga modal* atau *kode produk*. Contoh: *jual pulsa modal 14875 jual 17000 cash* atau *jual S15 cash*.';

            return null;
        }

        $wallet = $sourceWallet ?? $defaultWallet;

        return [
            'scope' => $scope,
            'type' => $type,
            'title' => $this->cleanTitle($text, $wallets),
            'amount' => $amount,
            'cost_amount' => 0,
            'wallet_id' => $wallet->id,
            'target_wallet_id' => null,
            'category_id' => $matchedCategory?->id,
        ];
    }

    /**
     * Unified parser for Konter sales:
     * - Product code lookup ("jual S15 cash", "jual t15 hutang dimas")
     * - Explicit modal/jual separated anywhere ("Jual pulsa modal 20500 masuk ke dana 23000")
     * - Principal + profit cross-wallet ("Jual dana 15k masuk ke cash untung 3k", "tarik tunai 50rb dari bca ke cash admin 5rb")
     * - Compact syntax ("tsel 20rb m 20150 j 22rb cash", "token 50 50300 53000 dana")
     * - Multi-wallet split + customer debt ("jual pulsa modal 50250 jual 53000 cash 15rb dana 10rb sisanya hutang budi")
     *
     * @param  Collection<int, Wallet>  $wallets
     * @param  Collection<int, Category>  $categories
     * @param  Collection<int, Wallet>  $nonServerWallets
     * @return array<string, mixed>|null
     */
    private function tryParseUnifiedSale(
        User $user,
        string $rawText,
        string $lower,
        Collection $wallets,
        Collection $categories,
        ?Wallet $serverWallet,
        Wallet $defaultWallet,
        Collection $nonServerWallets
    ): ?array {
        $product = $this->detectProductInText($user, $rawText);
        $isExplicitSaleVerb = (bool) preg_match('/\b(jual|tarik\s?tunai|gestun)\b/u', $lower);
        $hasModalOrJualKey = (bool) preg_match('/\bm(?:odal)?\s*\d+/u', $lower)
            || (bool) preg_match('/\bj(?:ual)?\s*\d+/u', $lower);
        $hasCrossSaleSignal = (bool) preg_match('/\b(top\s?up|isi\s?saldo)\b/u', $lower)
            && (bool) preg_match('/\b(untung|admin|laba|fee|komisi)\b/u', $lower);
        $compactPair = $this->extractCompactModalJualPair($lower);
        $hasDebtClause = (bool) preg_match('/\b(?:masuk(?:\s+ke)?\s+)?(?:hutang|ngutang|bon|kasbon)\b/u', $lower);

        $isSaleContext = $product !== null
            || $isExplicitSaleVerb
            || $hasModalOrJualKey
            || $hasCrossSaleSignal
            || $compactPair !== null;

        if (! $isSaleContext) {
            return null;
        }

        // Guard: exclude pure expenses like "beli stok..." if somehow triggered without product/modal
        $work = $lower;

        // 1. Parse Debt clause: "(masuk ke) hutang <name> [<nominal>]"
        $debtorName = '';
        $explicitDebtAmount = null;
        if (preg_match('/\b(?:sisanya\s+)?(?:masuk(?:\s+ke)?\s+)?(?:hutang|ngutang|bon|kasbon)\s+([a-z0-9._-]+)(?:\s+(\d+(?:[.,]\d+)?)\s*(jt|juta|rb|ribu|k)?)?/u', $work, $dm, PREG_OFFSET_CAPTURE)) {
            $candidateName = trim($dm[1][0]);
            if (! in_array($candidateName, ['ke', 'dari', 'di', 'rp'], true)) {
                $debtorName = DebtService::formatDisplayName($candidateName);
                if (! empty($dm[2][0])) {
                    $explicitDebtAmount = $this->parseAmountToken($dm[2][0], $dm[3][0] ?? '');
                }
                // Strip debt clause from $work so debtor amount isn't confused with modal/cash payments
                $fullMatch = $dm[0][0];
                $pos = (int) $dm[0][1];
                $work = trim(substr($work, 0, $pos).' '.substr($work, $pos + strlen($fullMatch)));
            }
        }

        // 2. Determine Cost (Modal) & Optional Cost Source Wallet
        $costAmount = 0;
        $costWallet = null;

        if ($product !== null) {
            $costAmount = (int) $product->cost_price;
        }

        // Look for explicit "modal <N>" / "m <N>"
        if (preg_match('/\b(?:dari\s+([a-z0-9]+)\s+)?m(?:odal)?\s*(\d+(?:[.,]\d+)?)\s*(jt|juta|rb|ribu|k)?(?:\s+(?:dari\s+)?([a-z0-9]+))?/u', $work, $mm)) {
            $costAmount = $this->parseAmountToken($mm[2], $mm[3] ?? '');
            $hintLeft = trim($mm[1] ?? '');
            $hintRight = trim($mm[4] ?? '');
            foreach ([$hintLeft, $hintRight] as $h) {
                if ($h !== '' && ($wHit = $this->findExactWalletByToken($wallets, $h)) !== null) {
                    $costWallet = $wHit;
                    break;
                }
            }
            $work = trim((string) preg_replace('/\bm(?:odal)?\s*\d+(?:[.,]\d+)?\s*(?:jt|juta|rb|ribu|k)?\b/u', '', $work, 1));
        } elseif ($compactPair !== null) {
            [$costAmount, $pairSell] = $compactPair;
        }

        // 3. Extract fee / untung / admin if present ("untung 3k", "admin 5rb")
        $profitFee = null;
        if (preg_match('/\b(?:untung|admin|laba|fee|komisi)\s*(\d+(?:[.,]\d+)?)\s*(jt|juta|rb|ribu|k)?\b/u', $work, $fm)) {
            $profitFee = $this->parseAmountToken($fm[1], $fm[2] ?? '');
            $work = trim((string) preg_replace('/\b(?:untung|admin|laba|fee|komisi)\s*\d+(?:[.,]\d+)?\s*(?:jt|juta|rb|ribu|k)?\b/u', '', $work, 1));
        }

        // 4. Extract explicit "j(ual) <N>" (avoid matching leading verb "Jual pulsa..." with no immediate number)
        $sellAmount = isset($pairSell) ? (int) $pairSell : 0;
        if (preg_match('/\b(?:harga\s+)?j(?:ual)?\s*(?:rp\s*)?(\d+(?:[.,]\d+)?)\s*(jt|juta|rb|ribu|k)?\b/u', $work, $jm)) {
            $sellAmount = $this->parseAmountToken($jm[1], $jm[2] ?? '');
            $work = trim((string) preg_replace('/\b(?:harga\s+)?j(?:ual)?\s*(?:rp\s*)?\d+(?:[.,]\d+)?\s*(?:jt|juta|rb|ribu|k)?\b/u', '', $work, 1));
        }

        // Handle "Jual dana 15k masuk ke cash untung 3k" / "Tarik tunai 50rb dari bca ke cash admin 5rb"
        [$firstW, $secondW] = $this->detectWallets($lower, $wallets);
        if ($profitFee !== null && $costAmount === 0) {
            [$principal, $principalToken] = $this->extractSingleAmountWithToken($work);
            if ($principal > 0) {
                $costAmount = $principal;
                $sellAmount = $principal + $profitFee;
                if ($principalToken !== '') {
                    $work = trim((string) preg_replace('/'.preg_quote($principalToken, '/').'/u', '', $work, 1));
                }
            }
        } elseif ($profitFee !== null && $costAmount > 0 && $sellAmount === 0) {
            $sellAmount = $costAmount + $profitFee;
        }

        // Strip compact pair tokens from $work if used
        if ($compactPair !== null) {
            $work = trim((string) preg_replace('/\b\d{4,7}\s*(?:\/|\s)\s*\d{4,7}\b/u', '', $work, 1));
        }

        // Resolve costWallet (modal source) vs split/receiving wallets carefully:
        // Only treat a non-server wallet as costWallet if explicitly indicated ("jual <w>", "dari <w>", "modal <w>")
        // or in a single principal+untung cross-wallet transfer without split payments.
        if ($costWallet === null) {
            $walletNamesPattern = $wallets->flatMap(fn (Wallet $w) => collect($w->aliases ?? [])->push(mb_strtolower($w->name)))
                ->map(fn ($t) => trim((string) $t))
                ->filter(fn ($t) => mb_strlen($t) >= 2)
                ->unique()
                ->sortByDesc(fn ($t) => mb_strlen($t))
                ->map(fn ($t) => preg_quote($t, '/'))
                ->implode('|');

            if ($walletNamesPattern !== '' && preg_match('/\b(?:jual|kirim|top\s?up|isi\s?saldo)\s+('.$walletNamesPattern.')\b/u', $lower, $cwMatch)) {
                $costWallet = $this->findExactWalletByToken($wallets, $cwMatch[1]);
            } elseif ($walletNamesPattern !== '' && preg_match('/\bdari\s+('.$walletNamesPattern.')\b/u', $lower, $cwMatch)) {
                $costWallet = $this->findExactWalletByToken($wallets, $cwMatch[1]);
            } elseif ($profitFee !== null && $firstW && $secondW && $firstW->id !== $secondW->id) {
                $costWallet = $firstW;
                if (preg_match('/\b(?:masuk(?:\s+ke)?|bayar(?:\s+(?:ke|pakai))?|terima(?:\s+di)?|ke)\s+([a-z0-9]+)/u', $lower, $dm2)) {
                    $wReceive = $this->findExactWalletByToken($wallets, $dm2[1]);
                    if ($wReceive && $wReceive->id === $firstW->id) {
                        $costWallet = $secondW;
                    }
                }
            } else {
                $costWallet = $serverWallet ?? $defaultWallet;
            }
        }

        // 5. Parse split payment clauses & receiving wallets from remaining text ($work)
        // Remove source "dari <costWallet>" token so it isn't parsed as a receiving payment!
        $payScanText = $work;
        if ($costWallet) {
            $costTerms = collect($costWallet->aliases ?? [])->push(mb_strtolower($costWallet->name))->filter()->unique();
            foreach ($costTerms as $ct) {
                $payScanText = preg_replace('/\b(?:dari|pakai\s+modal|modal)\s+'.preg_quote((string) $ct, '/').'\b/u', '', $payScanText) ?? $payScanText;
            }
        }

        // Remove product code from $payScanText so product numbers (e.g. "S15" or "20rb" denomination after "tsel 20rb")
        if ($product !== null) {
            $payScanText = preg_replace('/\b'.preg_quote(mb_strtolower($product->activeCode()), '/').'\b/u', '', $payScanText) ?? $payScanText;
            $payScanText = preg_replace('/\b'.preg_quote(mb_strtolower($product->server_code), '/').'\b/u', '', $payScanText) ?? $payScanText;
        }

        $splitPayments = $this->extractWalletPaymentPairs($payScanText, $wallets, $costWallet);

        // Clean remaining single price if sellAmount still 0:
        // e.g. "Jual pulsa modal 20500 masuk ke dana 23000" -> splitPayments detected [DANA => 23000]!
        if ($sellAmount === 0) {
            if ($splitPayments !== [] && $debtorName === '' && $explicitDebtAmount === null) {
                $sellAmount = array_sum(array_column($splitPayments, 'amount'));
            } elseif ($product !== null && $product->sell_price !== null) {
                $sellAmount = (int) $product->sell_price;
            } else {
                // Check trailing non-payment amount e.g. "jual pulsa modal 14875 17000 cash"
                $candidateAmount = $this->extractTrailingSellAmount($payScanText, $splitPayments);
                if ($candidateAmount > 0 && ($costAmount === 0 || $candidateAmount !== $costAmount)) {
                    $sellAmount = $candidateAmount;
                }
            }
        }

        // Safety checks for incomplete sales!
        if ($product === null && $costAmount <= 0) {
            if ($isExplicitSaleVerb) {
                $this->ruleRejectionMessage = 'Transaksi *jual / tarik tunai* wajib menyertakan *harga modal* atau *kode produk* agar laba dihitung akurat. Contoh: *jual pulsa modal 14875 jual 17000 cash* atau *jual S15 cash*.';
            }

            return null;
        }

        if ($sellAmount <= 0) {
            if ($product !== null) {
                $this->ruleRejectionMessage = "Produk *{$product->activeCode()}* ({$product->name}, modal Rp ".number_format($product->cost_price, 0, ',', '.').") belum diatur harga jualnya. Ketik harga jual (contoh: *jual {$product->activeCode()} 17000 cash*) atau atur di menu Produk & Harga.";
            } elseif ($debtorName !== '') {
                $this->ruleRejectionMessage = "Modal Rp ".number_format($costAmount, 0, ',', '.')." & hutang *{$debtorName}* terbaca, tetapi *harga jual* belum disebutkan. Ketik harga jualnya (contoh: *jual pulsa modal {$costAmount} jual 17000 hutang ".mb_strtolower($debtorName).'*) atau pakai kode produk.';
            } else {
                $this->ruleRejectionMessage = 'Harga jual belum terbaca. Contoh: *jual pulsa modal 14875 jual 17000 cash*.';
            }

            return null;
        }

        // 6. Reconcile paid wallet(s) vs debt amount
        $sumSplits = array_sum(array_column($splitPayments, 'amount'));
        $debtAmount = 0;

        if ($debtorName !== '' || $hasDebtClause) {
            if ($debtorName === '') {
                $this->ruleRejectionMessage = 'Sebutkan nama penghutangnya setelah kata *hutang* (contoh: *hutang dimas*).';

                return null;
            }
            $debtAmount = $explicitDebtAmount ?? max(0, $sellAmount - $sumSplits);
            if ($debtAmount === 0 && $sumSplits === 0) {
                $debtAmount = $sellAmount;
            }
        }

        $cashExpected = $sellAmount - $debtAmount;
        $finalPayments = [];
        $mainWallet = null;

        if ($cashExpected > 0) {
            if ($splitPayments !== []) {
                if ($sumSplits === $cashExpected) {
                    $finalPayments = $splitPayments;
                    $mainWallet = Wallet::where('user_id', $user->id)->find($splitPayments[0]['wallet_id']);
                } elseif (count($splitPayments) === 1 && $debtAmount === 0) {
                    $mainWallet = Wallet::where('user_id', $user->id)->find($splitPayments[0]['wallet_id']);
                } else {
                    $this->ruleRejectionMessage = 'Total pembayaran dompet (Rp '.number_format($sumSplits, 0, ',', '.').') tidak cocok dengan tagihan dibayar (Rp '.number_format($cashExpected, 0, ',', '.').').';

                    return null;
                }
            } else {
                // Pick explicit receiving wallet or fallback non-server wallet
                $receiveCandidate = $this->detectReceivingWallet($payScanText, $wallets, $costWallet)
                    ?? ($defaultWallet->id !== $costWallet?->id ? $defaultWallet : $nonServerWallets->first());

                if ($receiveCandidate === null) {
                    $this->ruleRejectionMessage = 'Sebutkan dompet penerima uangnya (contoh: *cash*, *dana*, atau *bca*).';

                    return null;
                }
                $mainWallet = $receiveCandidate;
            }
        }

        // Build clean title & match category
        $matchedCat = $this->matchCategory($lower, $categories->where('scope', 'konter')->whereIn('type', ['sale', 'income']))
            ?? $categories->firstWhere('type', 'sale');

        if ($product !== null) {
            $title = "{$product->activeCode()} · {$product->name}";
        } elseif ($profitFee !== null && $firstW && $secondW && $firstW->id !== $secondW->id && $mainWallet) {
            $prefix = str_contains($lower, 'tarik') ? 'Tarik Tunai' : 'Jual';
            $title = "{$prefix} {$costWallet->name} → {$mainWallet->name}";
        } else {
            $cleaned = $this->cleanSaleTitle($rawText, $wallets);
            $title = $cleaned !== '' ? $cleaned : 'Penjualan Konter';
        }

        if ($debtorName !== '' && $debtAmount > 0 && ! str_contains(mb_strtolower($title), mb_strtolower($debtorName))) {
            $title = mb_substr("{$title} (Hutang {$debtorName})", 0, 175);
        }

        return [
            'scope' => 'konter',
            'type' => 'sale',
            'product_id' => $product?->id,
            'title' => $title,
            'amount' => $sellAmount,
            'cost_amount' => $costAmount,
            'debt_amount' => $debtAmount,
            'debtor_name' => $debtorName,
            'payments' => $finalPayments,
            'wallet_id' => $mainWallet?->id,
            'target_wallet_id' => $costWallet?->id,
            'category_id' => $matchedCat?->id,
        ];
    }

    private function detectProductInText(User $user, string $rawText): ?Product
    {
        $tokens = preg_split('/[\s,;|\/]+/', trim($rawText)) ?: [];
        $stopWords = [
            'jual', 'beli', 'pulsa', 'paket', 'data', 'token', 'modal', 'm', 'j', 'untung',
            'admin', 'laba', 'cash', 'tunai', 'dana', 'bca', 'gopay', 'ovo', 'shopeepay',
            'server', 'ok', 'masuk', 'ke', 'dari', 'bayar', 'hutang', 'piutang', 'bon',
            'sisanya', 'dan', 'via', 'pakai', 'di', 'rp',
        ];

        foreach ($tokens as $tok) {
            $clean = trim($tok, ".:!?\"'()");
            if ($clean === '' || mb_strlen($clean) < 2) {
                continue;
            }
            if (in_array(mb_strtolower($clean), $stopWords, true)) {
                continue;
            }
            // Skip pure numbers (e.g. "20000" or "50") unless exact match with a non-numeric code
            if (preg_match('/^\d+(?:[.,]\d+)?(?:k|rb|ribu|jt|juta)?$/i', $clean)) {
                continue;
            }

            $found = $this->products->findByCode($user, $clean);
            if ($found) {
                return $found;
            }
        }

        return null;
    }

    /**
     * Extract pairs like "cash 15rb", "dana 10rb", "masuk ke dana 23000", "25rb cash".
     *
     * @param  Collection<int, Wallet>  $wallets
     * @return list<array{wallet_id: int, amount: int}>
     */
    private function extractWalletPaymentPairs(string $text, Collection $wallets, ?Wallet $costWallet): array
    {
        $pairsByWallet = [];
        $walletAliases = [];

        foreach ($wallets as $w) {
            if ($costWallet && $w->id === $costWallet->id) {
                continue;
            }
            $terms = collect($w->aliases ?? [])->push(mb_strtolower($w->name))->filter(fn ($t) => mb_strlen(trim((string) $t)) >= 2)->unique();
            foreach ($terms as $t) {
                $walletAliases[] = ['wallet' => $w, 'term' => trim((string) $t)];
            }
        }

        // Sort longer aliases first so "order kuota" matches before "ok"
        usort($walletAliases, fn ($a, $b) => mb_strlen($b['term']) <=> mb_strlen($a['term']));

        $escapedTerms = array_map(fn ($i) => preg_quote($i['term'], '/'), $walletAliases);
        if ($escapedTerms === []) {
            return [];
        }

        $termRegex = implode('|', $escapedTerms);

        // Direction 1: "<wallet> <amount>" e.g. "cash 15rb", "dana 23000", "masuk ke dana 23000"
        if (preg_match_all('/\b('.$termRegex.')\s+(?:sebesar\s+|rp\s*)?(\d+(?:[.,]\d+)?)\s*(jt|juta|rb|ribu|k)?\b/iu', $text, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $w = $this->findExactWalletByToken($wallets, $m[1]);
                $amt = $this->parseAmountToken($m[2], $m[3] ?? '');
                if ($w && $amt >= 500) {
                    $pairsByWallet[$w->id] = ($pairsByWallet[$w->id] ?? 0) + $amt;
                }
            }
        }

        // Direction 2 (only if Direction 1 didn't hit): "<amount> <wallet>" e.g. "bayar 25rb cash"
        if ($pairsByWallet === [] && preg_match_all('/\b(\d+(?:[.,]\d+)?)\s*(jt|juta|rb|ribu|k)?\s+(?:ke\s+|masuk\s+(?:ke\s+)?|via\s+|pakai\s+)?('.$termRegex.')\b/iu', $text, $matches2, PREG_SET_ORDER)) {
            foreach ($matches2 as $m) {
                $w = $this->findExactWalletByToken($wallets, $m[3]);
                $amt = $this->parseAmountToken($m[1], $m[2] ?? '');
                if ($w && $amt >= 500) {
                    $pairsByWallet[$w->id] = ($pairsByWallet[$w->id] ?? 0) + $amt;
                }
            }
        }

        $result = [];
        foreach ($pairsByWallet as $walletId => $amount) {
            $result[] = ['wallet_id' => $walletId, 'amount' => $amount];
        }

        return $result;
    }

    /**
     * @param  Collection<int, Wallet>  $wallets
     * @param  list<array{wallet_id: int, amount: int}>  $splitPayments
     */
    private function extractTrailingSellAmount(string $text, array $splitPayments): int
    {
        if (preg_match_all('/(\d+(?:[.,]\d+)?)\s*(jt|juta|rb|ribu|k)?\b/u', $text, $matches, PREG_SET_ORDER)) {
            $splitAmounts = array_column($splitPayments, 'amount');
            foreach (array_reverse($matches) as $m) {
                $val = $this->parseAmountToken($m[1], $m[2] ?? '');
                if ($val >= 500 && ! in_array($val, $splitAmounts, true)) {
                    return $val;
                }
            }
        }

        return 0;
    }

    /**
     * @param  Collection<int, Wallet>  $wallets
     */
    private function detectReceivingWallet(string $text, Collection $wallets, ?Wallet $costWallet): ?Wallet
    {
        if (preg_match('/\b(?:masuk(?:\s+ke)?|bayar(?:\s+(?:ke|pakai))?|terima(?:\s+di)?|ke)\s+([a-z0-9]+)\b/u', $text, $m)) {
            $found = $this->findExactWalletByToken($wallets, $m[1]);
            if ($found && (! $costWallet || $found->id !== $costWallet->id || ! $found->is_server_balance)) {
                return $found;
            }
        }

        [$first, $second] = $this->detectWallets($text, $wallets);
        foreach ([$second, $first] as $cand) {
            if ($cand && (! $costWallet || $cand->id !== $costWallet->id || ! $cand->is_server_balance)) {
                return $cand;
            }
        }

        return null;
    }

    /**
     * @param  Collection<int, Wallet>  $wallets
     */
    private function findExactWalletByToken(Collection $wallets, string $token): ?Wallet
    {
        foreach ($wallets as $wallet) {
            if ($this->walletMatchesTerm($wallet, $token)) {
                return $wallet;
            }
        }

        return null;
    }

    /**
     * @param  Collection<int, Wallet>  $wallets
     * @return array{?Wallet, ?Wallet}
     */
    private function detectWallets(string $lower, Collection $wallets): array
    {
        $hits = [];

        foreach ($wallets as $wallet) {
            $terms = collect($wallet->aliases ?? [])
                ->push(mb_strtolower($wallet->name))
                ->filter(fn ($t) => mb_strlen(trim((string) $t)) >= 2)
                ->unique();

            $earliestPos = null;
            foreach ($terms as $term) {
                $escaped = preg_quote(trim((string) $term), '/');
                if (preg_match('/(?<![\p{L}\p{N}])'.$escaped.'(?![\p{L}\p{N}])/u', $lower, $m, PREG_OFFSET_CAPTURE)) {
                    $pos = (int) $m[0][1];
                    if ($earliestPos === null || $pos < $earliestPos) {
                        $earliestPos = $pos;
                    }
                }
            }

            if ($earliestPos !== null) {
                $hits[] = ['wallet' => $wallet, 'pos' => $earliestPos];
            }
        }

        usort($hits, fn ($a, $b) => $a['pos'] <=> $b['pos']);

        $first = $hits[0]['wallet'] ?? null;
        $second = $hits[1]['wallet'] ?? null;

        return [$first, $second];
    }

    /**
     * @param  Collection<int, Category>  $categories
     */
    private function matchCategory(string $lower, Collection $categories): ?Category
    {
        foreach ($categories as $category) {
            foreach ($category->keywords ?? [] as $kw) {
                $kw = trim(mb_strtolower((string) $kw));
                if ($kw !== '' && str_contains($lower, $kw)) {
                    return $category;
                }
            }
        }

        return null;
    }

    /**
     * @return array{int, int}|null [costAmount, sellAmount]
     */
    private function extractCompactModalJualPair(string $lower): ?array
    {
        if (preg_match('/\bm(?:odal)?\s*(\d+(?:[.,]\d+)?)\s*(jt|juta|rb|ribu|k)?\s*(?:\/|\s)+j(?:ual)?\s*(\d+(?:[.,]\d+)?)\s*(jt|juta|rb|ribu|k)?\b/u', $lower, $m)) {
            $cost = $this->parseAmountToken($m[1], $m[2] ?? '');
            $sell = $this->parseAmountToken($m[3], $m[4] ?? '');
            if ($cost > 0 && $sell > 0) {
                return [$cost, $sell];
            }
        }

        if (preg_match('/\b(\d{4,7}|\d+(?:[.,]\d+)?\s*(?:rb|ribu|k))\s*(?:\/|\s)\s*(\d{4,7}|\d+(?:[.,]\d+)?\s*(?:rb|ribu|k))\b/u', $lower, $m)) {
            if (preg_match('/^(\d+(?:[.,]\d+)?)\s*(rb|ribu|k)?$/u', trim($m[1]), $m1)
                && preg_match('/^(\d+(?:[.,]\d+)?)\s*(rb|ribu|k)?$/u', trim($m[2]), $m2)) {
                $cost = $this->parseAmountToken($m1[1], $m1[2] ?? '');
                $sell = $this->parseAmountToken($m2[1], $m2[2] ?? '');
                if ($cost >= 1000 && $sell >= 1000) {
                    return [$cost, $sell];
                }
            }
        }

        return null;
    }

    private function extractSingleAmount(string $lower): int
    {
        return $this->extractSingleAmountWithToken($lower)[0];
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function extractSingleAmountWithToken(string $lower): array
    {
        if (preg_match_all('/(\d+(?:[.,]\d+)?)\s*(jt|juta|rb|ribu|k)?\b/u', $lower, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $unit = $m[2] ?? '';
                $val = $this->parseAmountToken($m[1], $unit);
                if ($unit !== '' && $val > 0) {
                    return [$val, $m[0]];
                }
            }

            foreach (array_reverse($matches) as $m) {
                $val = $this->parseAmountToken($m[1], $m[2] ?? '');
                if ($val >= 500) {
                    return [$val, $m[0]];
                }
            }
        }

        return [0, ''];
    }

    private function parseAmountToken(string $num, string $unit): int
    {
        $clean = str_replace(',', '.', $num);
        if (preg_match('/^\d{1,3}(?:\.\d{3})+$/', $num) && $unit === '') {
            return (int) str_replace('.', '', $num);
        }

        $base = (float) $clean;
        $u = mb_strtolower(trim($unit));

        return match ($u) {
            'jt', 'juta' => (int) round($base * 1_000_000),
            'rb', 'ribu', 'k' => (int) round($base * 1_000),
            default => (int) round($base),
        };
    }

    /**
     * @param  Collection<int, Wallet>  $wallets
     */
    private function cleanTitle(string $raw, Collection $wallets): string
    {
        $title = preg_replace('/(\d+(?:[.,]\d+)?)\s*(jt|juta|rb|ribu|k)?\b/iu', '', $raw) ?? $raw;
        $title = $this->stripWalletAndFillerWords($title, $wallets);

        return $title !== '' ? mb_ucfirst($title) : trim($raw);
    }

    /**
     * @param  Collection<int, Wallet>  $wallets
     */
    private function cleanSaleTitle(string $raw, Collection $wallets): string
    {
        $title = preg_replace('/\bm(?:odal)?\s*\d+(?:[.,]\d+)?\s*(?:jt|juta|rb|ribu|k)?\b/iu', '', $raw) ?? $raw;
        $title = preg_replace('/\b(?:harga\s+)?j(?:ual)?\s*\d+(?:[.,]\d+)?\s*(?:jt|juta|rb|ribu|k)?\b/iu', '', $title) ?? $title;
        $title = preg_replace('/\b(?:untung|admin|laba|fee|komisi)\s*\d+(?:[.,]\d+)?\s*(?:jt|juta|rb|ribu|k)?\b/iu', '', $title) ?? $title;
        $title = preg_replace('/\b(?:sisanya\s+)?(?:masuk(?:\s+ke)?\s+)?(?:hutang|ngutang|bon|kasbon)\s+[a-z0-9._-]+(?:\s+\d+(?:[.,]\d+)?\s*(?:jt|juta|rb|ribu|k)?)?/iu', '', $title) ?? $title;
        $title = preg_replace('/\b\d+(?:[.,]\d+)?\s*(?:jt|juta|rb|ribu|k)?\b/iu', '', $title) ?? $title;
        $title = $this->stripWalletAndFillerWords($title, $wallets);

        return $title !== '' ? mb_ucfirst($title) : 'Penjualan Konter';
    }

    /**
     * @param  Collection<int, Wallet>  $wallets
     */
    private function stripWalletAndFillerWords(string $title, Collection $wallets): string
    {
        $wordsToStrip = ['pakai', 'via', 'lewat', 'masuk', 'dari', 'ke', 'ambil', 'di', 'bayar', 'dan', 'sisanya'];
        foreach ($wallets as $wallet) {
            foreach ($wallet->aliases ?? [] as $alias) {
                $wordsToStrip[] = preg_quote(trim((string) $alias), '/');
            }
        }
        $pattern = '/\b('.implode('|', array_filter($wordsToStrip)).')\b/iu';
        $title = preg_replace($pattern, '', $title) ?? $title;
        $title = preg_replace('/\s+/', ' ', trim($title)) ?? trim($title);

        return mb_substr($title, 0, 120);
    }

    private function formatSuccessReply(Transaction $tx): string
    {
        $tx->loadMissing(['wallet', 'targetWallet', 'category', 'payments.wallet', 'debt', 'debtPayments.debt']);

        $lines = [
            '✅ *Tercatat!* ('.strtoupper($tx->scope).' · '.$tx->sourceLabel().')',
            "• Keterangan: *{$tx->title}*",
            '• Kategori: '.($tx->category?->name ?? '-'),
        ];

        $touchedWallets = collect();

        if ($tx->type === 'sale') {
            $paidDesc = [];
            $titipanPaid = (int) $tx->debtPayments->sum('amount');
            if ($tx->payments->isNotEmpty()) {
                foreach ($tx->payments as $p) {
                    $paidDesc[] = ($p->wallet?->name ?? 'Dompet').' Rp '.number_format($p->amount, 0, ',', '.');
                    if ($p->wallet) {
                        $touchedWallets->put($p->wallet->id, $p->wallet);
                    }
                }
            } elseif (($tx->amount - $tx->debt_amount - $titipanPaid) > 0 && $tx->wallet) {
                $paidDesc[] = $tx->wallet->name;
                $touchedWallets->put($tx->wallet->id, $tx->wallet);
            }
            if ($titipanPaid > 0) {
                $paidDesc[] = 'Potong Titipan Rp '.number_format($titipanPaid, 0, ',', '.');
            }
            if ($tx->debt_amount > 0) {
                $paidDesc[] = 'Piutang'.($tx->debt ? ' '.$tx->debt->debtor_name : '').' Rp '.number_format($tx->debt_amount, 0, ',', '.');
            }

            $destText = $paidDesc !== [] ? implode(' + ', $paidDesc) : 'Piutang';
            $lines[] = '• Harga Jual: Rp '.number_format($tx->amount, 0, ',', '.')." → {$destText}";

            if ($tx->cost_amount !== 0) {
                $profit = $tx->profitAmount();
                $sign = $profit >= 0 ? '+' : '-';
                $lines[] = '• Modal: Rp '.number_format($tx->cost_amount, 0, ',', '.')." (Laba: *{$sign}Rp ".number_format(abs($profit), 0, ',', '.').'*)';
            }
            if ($titipanPaid > 0) {
                $sampleDebt = $tx->debtPayments->first()?->debt;
                $remainingAfter = $sampleDebt
                    ? (int) Debt::where('user_id', $tx->user_id)
                        ->where('type', 'payable')
                        ->whereIn('status', ['unpaid', 'partial'])
                        ->where('normalized_name', $sampleDebt->normalized_name)
                        ->sum('remaining_amount')
                    : null;
                $remText = $remainingAfter === null
                    ? 'Cash tidak ditambah ganda'
                    : ($remainingAfter === 0 ? 'Titipan Lunas' : 'Sisa titipan: Rp '.number_format($remainingAfter, 0, ',', '.'));
                $lines[] = '• Pelunasan Titipan: Dipotong Rp '.number_format($titipanPaid, 0, ',', '.')." ({$remText})";
            }
            if ($tx->debt_amount > 0 && $tx->debt) {
                $lines[] = "• Hutang (*{$tx->debt->debtor_name}*): Rp ".number_format($tx->debt_amount, 0, ',', '.').' (Belum masuk kas)';
            }
        } elseif ($tx->type === 'transfer') {
            $lines[] = '• Transfer: '.($tx->wallet?->name ?? '-').' → '.($tx->targetWallet?->name ?? '-');
            $lines[] = '• Nominal: Rp '.number_format($tx->amount, 0, ',', '.');
            if ($tx->wallet) {
                $touchedWallets->put($tx->wallet->id, $tx->wallet);
            }
        } elseif ($tx->type === 'adjustment') {
            $delta = (int) ($tx->balance_delta ?? 0);
            $sign = $delta >= 0 ? '+' : '-';
            $lines[] = "• Perubahan Saldo (Non-Laba): {$sign}Rp ".number_format($tx->amount, 0, ',', '.').' ('.($tx->wallet?->name ?? '-').')';
            if ($tx->wallet) {
                $touchedWallets->put($tx->wallet->id, $tx->wallet);
            }
        } else {
            $sign = $tx->type === 'income' ? '+' : '-';
            $lines[] = "• Nominal: {$sign}Rp ".number_format($tx->amount, 0, ',', '.').' ('.($tx->wallet?->name ?? '-').')';
            if ($tx->wallet) {
                $touchedWallets->put($tx->wallet->id, $tx->wallet);
            }
        }

        if (in_array($tx->type, ['sale', 'transfer'], true) && $tx->targetWallet) {
            $touchedWallets->put($tx->targetWallet->id, $tx->targetWallet);
        }

        foreach ($touchedWallets as $tw) {
            $lines[] = '• Saldo '.($tw->name).': Rp '.number_format($tw->balance, 0, ',', '.');
        }

        return implode("\n", $lines);
    }

    private function walletMatchesTerm(Wallet $wallet, string $term): bool
    {
        $needle = trim(mb_strtolower($term));
        if ($needle === '') {
            return false;
        }

        if (mb_strtolower($wallet->name) === $needle || ($needle === 'c' && $wallet->type === 'cash')) {
            return true;
        }

        foreach ($wallet->aliases ?? [] as $alias) {
            if (mb_strtolower(trim((string) $alias)) === $needle) {
                return true;
            }
        }

        $segments = preg_split('/[\/,]+/', mb_strtolower($wallet->name)) ?: [];
        foreach ($segments as $seg) {
            $seg = trim($seg);
            if (mb_strlen($seg) >= 3 && $seg === $needle) {
                return true;
            }
        }

        return false;
    }

    /**
     * Fast-Path deterministic parser for frequent konter shorthand messages (single or multi-line).
     *
     * @return array{status: string, reply: string, transaction?: Transaction|null, log?: WaLog}|null
     */
    private function tryHandleFastPath(
        User $user,
        WhatsappSetting $setting,
        string $senderNumber,
        string $text,
        bool $dryRun
    ): ?array {
        $lines = collect(preg_split('/\r\n|\r|\n/', $text) ?: [])
            ->map(fn (string $l) => trim($l))
            ->filter(fn (string $l) => $l !== '')
            ->values();

        if ($lines->isEmpty() || $lines->count() > 10) {
            return null;
        }

        $wallets = $user->wallets()->where('is_active', true)->get();
        if ($wallets->isEmpty()) {
            return null;
        }

        $categories = $user->categories()->get();
        $serverWallet = $setting->defaultServerWallet
            ?? $wallets->firstWhere('is_server_balance', true);
        $cashWallet = $wallets->where('is_server_balance', false)->first(
            fn (Wallet $w) => $w->type === 'cash' || mb_strtolower(trim($w->name)) === 'cash'
        );

        $actions = [];
        foreach ($lines as $line) {
            $parsed = $this->parseFastPathLine($user, $line, $wallets, $categories, $serverWallet, $cashWallet);
            if ($parsed === null) {
                return null;
            }
            $actions[] = $parsed;
        }

        if ($dryRun) {
            $previewLines = ['🔍 *Preview Fast-Path Instan* ('.$lines->count().' baris)'];
            foreach ($actions as $i => $act) {
                $num = $i + 1;
                if ($act['kind'] === 'debt_payment') {
                    $amtLabel = $act['amount'] > 0
                        ? 'Rp '.number_format((int) $act['amount'], 0, ',', '.')
                        : 'Lunas Penuh';
                    $dirLabel = ($act['debt_type'] ?? 'receivable') === 'payable'
                        ? "Bayar Hutang/Titipan → keluar {$act['wallet_name']}"
                        : "Pelunasan → masuk {$act['wallet_name']}";
                    $previewLines[] = "{$num}. *{$act['debtor_name']}* ({$amtLabel} · {$dirLabel})";
                } elseif ($act['kind'] === 'payable_konter_settlement') {
                    $p = $act['payload'];
                    $profit = (int) $p['amount'] - (int) $p['cost_amount'];
                    $extraMode = ! empty($act['excess_wallet'])
                        ? " · Kurangnya masuk {$act['excess_wallet']->name}"
                        : (($act['excess_mode'] ?? null) === 'kasbon' ? ' · Kurangnya jadi Piutang' : '');
                    $previewLines[] = "{$num}. Ambil Titipan *{$act['debtor_name']}* → *{$p['title']}* (Rp ".number_format((int) $p['amount'], 0, ',', '.').' · Modal Rp '.number_format((int) $p['cost_amount'], 0, ',', '.').' · Laba +Rp '.number_format($profit, 0, ',', '.').$extraMode.')';
                } elseif ($act['kind'] === 'payable_deposit') {
                    $previewLines[] = "{$num}. Titip Saldo *{$act['debtor_name']}*: +Rp ".number_format((int) $act['amount'], 0, ',', '.')." → {$act['wallet']->name} (Hutang Kita)";
                } elseif ($act['kind'] === 'receivable_loan') {
                    $previewLines[] = "{$num}. Pinjaman Tanpa Laba *{$act['debtor_name']}*: Rp ".number_format((int) $act['amount'], 0, ',', '.')." dari {$act['wallet']->name} → Piutang";
                } elseif ($act['kind'] === 'wallet_opname') {
                    $previewLines[] = "{$num}. Opname Saldo *{$act['wallet']->name}* → Rp ".number_format((int) $act['actual_balance'], 0, ',', '.').' (Non-laba)';
                } else {
                    $p = $act['payload'];
                    if ($p['type'] === 'sale') {
                        $extra = ' · Modal Rp '.number_format((int) $p['cost_amount'], 0, ',', '.').' · Laba +Rp '.number_format((int) $p['amount'] - (int) $p['cost_amount'], 0, ',', '.');
                    } elseif ($p['type'] === 'adjustment') {
                        $sign = ((int) ($p['balance_delta'] ?? 0)) >= 0 ? '+' : '-';
                        $extra = " ({$sign}Non-laba)";
                    } else {
                        $extra = '';
                    }
                    $previewLines[] = "{$num}. *{$p['title']}* · Rp ".number_format((int) $p['amount'], 0, ',', '.').$extra;
                }
            }

            return [
                'status' => 'preview',
                'reply' => implode("\n", $previewLines),
                'transaction' => null,
            ];
        }

        $recordedTxs = [];
        $recordedPayments = [];
        $recordedDeposits = [];
        $unchangedOpnames = [];

        try {
            DB::transaction(function () use ($user, $actions, $text, &$recordedTxs, &$recordedPayments, &$recordedDeposits, &$unchangedOpnames): void {
                foreach ($actions as $act) {
                    if ($act['kind'] === 'debt_payment') {
                        $res = $this->debts->recordPaymentByName(
                            $user,
                            $act['debtor_name'],
                            (int) $act['amount'],
                            $act['wallet'],
                            $act['debt_type'] ?? null,
                            $act['raw_line'],
                            'wa_rule',
                            count($actions) === 1 ? $text : $act['raw_line']
                        );
                        $recordedPayments[] = $res;
                        if (! empty($res['transaction_id'])) {
                            $linkedTx = Transaction::find($res['transaction_id']);
                            if ($linkedTx) {
                                $recordedTxs[] = $linkedTx;
                            }
                        }
                    } elseif ($act['kind'] === 'payable_konter_settlement') {
                        if (! empty($act['error_message'])) {
                            throw new \RuntimeException((string) $act['error_message']);
                        }

                        $payload = $act['payload'];
                        $sellPrice = (int) $payload['amount'];
                        $totalRemaining = (int) Debt::where('user_id', $user->id)
                            ->where('type', 'payable')
                            ->whereIn('status', ['unpaid', 'partial'])
                            ->where('remaining_amount', '>', 0)
                            ->where('normalized_name', $act['normalized_name'])
                            ->lockForUpdate()
                            ->sum('remaining_amount');

                        if ($totalRemaining <= 0) {
                            throw new \RuntimeException("Titipan atas nama *{$act['debtor_name']}* sudah habis atau tidak ada yang belum lunas.");
                        }

                        if ($totalRemaining >= $sellPrice) {
                            $usedPayable = $sellPrice;
                            $payload['payable_offset_amount'] = $usedPayable;
                            $payload['debt_amount'] = 0;
                            $payload['wallet_id'] = null;
                            $payload['allow_null_wallet'] = true;
                        } else {
                            $usedPayable = $totalRemaining;
                            $excessAmount = $sellPrice - $usedPayable;
                            if (! empty($act['excess_wallet'])) {
                                $payload['payable_offset_amount'] = $usedPayable;
                                $payload['debt_amount'] = 0;
                                $payload['wallet_id'] = $act['excess_wallet']->id;
                                $payload['allow_null_wallet'] = false;
                                $payload['payments'] = [[
                                    'wallet_id' => $act['excess_wallet']->id,
                                    'amount' => $excessAmount,
                                ]];
                            } elseif (($act['excess_mode'] ?? null) === 'kasbon') {
                                $payload['payable_offset_amount'] = $usedPayable;
                                $payload['debt_amount'] = $excessAmount;
                                $payload['debtor_name'] = $act['debtor_name'];
                                $payload['wallet_id'] = null;
                                $payload['allow_null_wallet'] = true;
                            } else {
                                throw new \RuntimeException(
                                    "Titipan *{$act['debtor_name']}* tersisa Rp ".number_format($totalRemaining, 0, ',', '.').
                                    ', kurang Rp '.number_format($excessAmount, 0, ',', '.').
                                    ' untuk transaksi Rp '.number_format($sellPrice, 0, ',', '.').".\n".
                                    "Tambahkan dompet bayar sisa di belakang (contoh: `{$act['raw_line']} cash`) atau tulis `{$act['raw_line']} kasbon`."
                                );
                            }
                        }

                        $payload['source'] = 'wa_rule';
                        $payload['raw_message'] = count($actions) === 1 ? $text : $act['raw_line'];
                        $saleTx = $this->ledger->recordTransaction($user, $payload);
                        $settlement = $this->debts->settlePayableWithLinkedTransaction(
                            $user,
                            $act['debtor_name'],
                            $usedPayable,
                            $saleTx,
                            $act['raw_line']
                        );
                        $recordedTxs[] = $saleTx->fresh(['wallet', 'targetWallet', 'category', 'payments.wallet', 'debt', 'debtPayments.debt']) ?? $saleTx;
                        if (count($actions) > 1) {
                            $recordedPayments[] = $settlement + ['wallet_name' => 'Potong Titipan'];
                        }
                    } elseif ($act['kind'] === 'payable_deposit') {
                        $debt = $this->debts->createStandaloneDebt($user, [
                            'type' => 'payable',
                            'debtor_name' => $act['debtor_name'],
                            'total_amount' => (int) $act['amount'],
                            'wallet_id' => $act['wallet']->id,
                            'affect_wallet' => true,
                            'notes' => "Titip uang/saldo ke {$act['wallet']->name}",
                        ]);
                        $recordedDeposits[] = [
                            'debt' => $debt,
                            'wallet' => $act['wallet']->fresh(),
                            'kind' => 'payable',
                        ];
                    } elseif ($act['kind'] === 'receivable_loan') {
                        $debt = $this->debts->createStandaloneDebt($user, [
                            'type' => 'receivable',
                            'debtor_name' => $act['debtor_name'],
                            'total_amount' => (int) $act['amount'],
                            'wallet_id' => $act['wallet']->id,
                            'affect_wallet' => true,
                            'notes' => "Pinjam uang/saldo dari {$act['wallet']->name} (tanpa laba)",
                        ]);
                        $recordedDeposits[] = [
                            'debt' => $debt,
                            'wallet' => $act['wallet']->fresh(),
                            'kind' => 'receivable',
                        ];
                    } elseif ($act['kind'] === 'wallet_opname') {
                        $tx = $this->ledger->adjustWalletBalance(
                            $user,
                            $act['wallet'],
                            (int) $act['actual_balance'],
                            $act['notes'] ?? 'Opname saldo via WA Fast-Path',
                            'wa_rule'
                        );
                        if ($tx) {
                            $tx->update(['raw_message' => count($actions) === 1 ? $text : $act['raw_line']]);
                            $recordedTxs[] = $tx->fresh(['wallet', 'targetWallet', 'category', 'payments.wallet', 'debt']) ?? $tx;
                        } else {
                            $unchangedOpnames[] = $act['wallet']->fresh();
                        }
                    } else {
                        $payload = $act['payload'];
                        $payload['source'] = 'wa_rule';
                        $payload['raw_message'] = count($actions) === 1 ? $text : $act['raw_line'];
                        $recordedTxs[] = $this->ledger->recordTransaction($user, $payload);
                    }
                }
            });
        } catch (\RuntimeException $e) {
            $reply = "⚠️ *Gagal Memproses Fast-Path*\n".$e->getMessage();
            $log = WaLog::create([
                'user_id' => $user->id,
                'sender_number' => $senderNumber,
                'message_type' => 'text',
                'raw_message' => $text,
                'parsed_payload' => [
                    'mode' => 'fast_path',
                    'error' => $e->getMessage(),
                ],
                'status' => 'failed',
                'error_message' => $e->getMessage(),
                'transaction_id' => null,
            ]);

            return [
                'status' => 'failed',
                'reply' => $reply,
                'transaction' => null,
                'log' => $log,
            ];
        } catch (InvalidArgumentException) {
            return null;
        }

        $lastTx = $recordedTxs !== [] ? $recordedTxs[count($recordedTxs) - 1] : null;
        $reply = $this->formatFastPathReply($user, $recordedTxs, $recordedPayments, $recordedDeposits, $unchangedOpnames);

        $log = WaLog::create([
            'user_id' => $user->id,
            'sender_number' => $senderNumber,
            'message_type' => 'text',
            'raw_message' => $text,
            'parsed_payload' => [
                'mode' => 'fast_path',
                'count' => count($actions),
                'reply' => $reply,
            ],
            'status' => 'processed',
            'transaction_id' => $lastTx?->id,
        ]);

        return [
            'status' => 'processed',
            'reply' => $reply,
            'transaction' => $lastTx,
            'log' => $log,
        ];
    }

    /**
     * @param  Collection<int, Wallet>  $wallets
     * @param  Collection<int, Category>  $categories
     * @return array<string, mixed>|null
     */
    private function parseFastPathLine(
        User $user,
        string $line,
        Collection $wallets,
        Collection $categories,
        ?Wallet $serverWallet,
        ?Wallet $cashWallet
    ): ?array {
        $saleCat = $categories->firstWhere('type', 'sale');
        $transferCat = $categories->firstWhere('type', 'transfer');

        // 1. TF / Jasa TF / Jual Saldo: "tf brimo 900k 910k", "jual d1 15k, 18k", "js dana2 150k 155k cash"
        if (preg_match('/^(?:tf|jasa\s*tf|js|jual(?:\s+saldo)?)\s+(?:modal\s+)?([a-z0-9._\/-]+)\s+([0-9]+(?:[.,][0-9]+)*(?:k|rb|ribu|jt|juta)?)(?:\s*,\s*|\s+)(?:jual\s+)?([0-9]+(?:[.,][0-9]+)*(?:k|rb|ribu|jt|juta)?)(?:\s+(?:(?:masuk(?:\s+ke)?|ke)\s+)?([a-z0-9._\/-]+))?$/iu', $line, $m)) {
            $sourceWallet = $this->findFastWallet($m[1], $wallets);
            if (! $sourceWallet || $this->findExactProduct($user, $m[1]) !== null) {
                return null;
            }

            $pair = $this->parseSmartKonterPair($m[2], $m[3]);
            if ($pair === null) {
                return null;
            }
            [$modal, $sell] = $pair;

            $destWallet = ! empty($m[4]) ? $this->findFastWallet($m[4], $wallets) : $cashWallet;
            if (! $destWallet || $destWallet->id === $sourceWallet->id) {
                return null;
            }

            return [
                'kind' => 'transaction',
                'raw_line' => $line,
                'payload' => [
                    'scope' => 'konter',
                    'type' => 'sale',
                    'title' => $sourceWallet->is_server_balance
                        ? "Penjualan ({$sourceWallet->name})"
                        : "Jasa TF / Saldo ({$sourceWallet->name})",
                    'amount' => $sell,
                    'cost_amount' => $modal,
                    'wallet_id' => $destWallet->id,
                    'target_wallet_id' => $sourceWallet->id,
                    'category_id' => $saleCat?->id,
                ],
            ];
        }

        // 2a. Pindah saldo: "pindah 32k cash ke dana2" / "pindah saldo 73k dari cash ke dana2"
        if (preg_match('/^(?:pindah(?:\s+saldo)?|tf(?:\s+saldo)?)\s+([0-9.,]+(?:k|rb|ribu|jt|juta)?)\s+(?:dari\s+)?([a-z0-9._\/-]+)\s+(?:ke|->)\s+([a-z0-9._\/-]+)$/iu', $line, $m)) {
            $amount = $this->parseFastAmount($m[1], allowBareHundreds: false);
            $from = $this->findFastWallet($m[2], $wallets);
            $to = $this->findFastWallet($m[3], $wallets);
            if ($amount === null || ! $from || ! $to || $from->id === $to->id) {
                return null;
            }

            return [
                'kind' => 'transaction',
                'raw_line' => $line,
                'payload' => [
                    'scope' => ($to->is_server_balance || $from->is_server_balance) ? 'konter' : ($transferCat?->scope ?? 'pribadi'),
                    'type' => 'transfer',
                    'title' => "Pindah Saldo {$from->name} → {$to->name}",
                    'amount' => $amount,
                    'cost_amount' => 0,
                    'wallet_id' => $from->id,
                    'target_wallet_id' => $to->id,
                    'category_id' => $transferCat?->id,
                ],
            ];
        }

        // 2b. Pindah saldo: "pindah saldo dari brimo ke ok sebesar 518.428" / "tf cash brimo 6.8jt"
        if (preg_match('/^(?:pindah(?:\s+saldo)?|tf(?:\s+saldo)?)\s+(?:dari\s+)?([a-z0-9._\/-]+)\s+(?:ke\s+|->\s*)?([a-z0-9._\/-]+)\s+(?:sebesar\s+)?([0-9.,]+(?:k|rb|ribu|jt|juta)?)$/iu', $line, $m)) {
            $from = $this->findFastWallet($m[1], $wallets);
            $to = $this->findFastWallet($m[2], $wallets);
            $amount = $this->parseFastAmount($m[3], allowBareHundreds: false);
            if ($amount === null || ! $from || ! $to || $from->id === $to->id) {
                return null;
            }

            return [
                'kind' => 'transaction',
                'raw_line' => $line,
                'payload' => [
                    'scope' => ($to->is_server_balance || $from->is_server_balance) ? 'konter' : ($transferCat?->scope ?? 'pribadi'),
                    'type' => 'transfer',
                    'title' => "Pindah Saldo {$from->name} → {$to->name}",
                    'amount' => $amount,
                    'cost_amount' => 0,
                    'wallet_id' => $from->id,
                    'target_wallet_id' => $to->id,
                    'category_id' => $transferCat?->id,
                ],
            ];
        }

        // 3. Jual produk terdaftar: "jual cfc", "jual cfc cash", "jual cfc d2", "jual cfc 15k cash"
        if (preg_match('/^(?:jual|j)\s+([a-z0-9._-]+)(?:\s+(?:harga\s+)?([0-9]+(?:[.,][0-9]+)*(?:k|rb|ribu|jt|juta)|[0-9]{4,}|[0-9]{1,3}(?:\.[0-9]{3})+))?(?:\s+(?:(?:masuk(?:\s+ke)?|ke)\s+)?([a-z0-9._\/-]+))?$/iu', $line, $m)) {
            $product = $this->findExactProduct($user, $m[1]);
            if (! $product || ! $serverWallet) {
                return null;
            }

            $sellPrice = ! empty($m[2])
                ? $this->parseFastAmount($m[2], allowBareHundreds: false)
                : (int) ($product->sell_price ?? 0);

            if ($sellPrice === null || $sellPrice <= 0) {
                return null;
            }

            $destWallet = ! empty($m[3]) ? $this->findFastWallet($m[3], $wallets) : $cashWallet;
            if (! $destWallet) {
                return null;
            }

            $code = $product->activeCode();

            return [
                'kind' => 'transaction',
                'raw_line' => $line,
                'payload' => [
                    'scope' => 'konter',
                    'type' => 'sale',
                    'product_id' => $product->id,
                    'title' => "{$code} · {$product->name}",
                    'amount' => $sellPrice,
                    'cost_amount' => (int) $product->cost_price,
                    'wallet_id' => $destWallet->id,
                    'target_wallet_id' => $serverWallet->id,
                    'category_id' => $saleCat?->id,
                ],
            ];
        }

        // 4c. Pinjam uang/saldo tanpa laba: "kasbon rina c 20k", "kasbon rina d1 50", "kb toso c 105k"
        if (preg_match('/^(?:kasbon|kb)\s+([a-z][a-z\s.]{1,40}?)\s+([a-z0-9._\/-]+)\s+([0-9]+(?:[.,][0-9]+)*(?:k|rb|ribu|jt|juta)?)$/iu', $line, $m)) {
            $sourceWallet = $this->findFastWallet($m[2], $wallets);
            if ($sourceWallet && $this->findExactProduct($user, $m[2]) === null) {
                $amount = $this->parseShortThousandAmount($m[3]);
                if ($amount === null || $amount <= 0) {
                    return null;
                }

                return [
                    'kind' => 'receivable_loan',
                    'raw_line' => $line,
                    'debtor_name' => DebtService::formatDisplayName($m[1]),
                    'amount' => $amount,
                    'wallet' => $sourceWallet,
                ];
            }
        }

        // 4a. Kasbon produk bebas dari dompet: "kasbon rijal ok 23150, 25k", "kasbon rijal ok 23150, 25k dp 10k d2"
        if (preg_match('/^(?:kasbon|kb)\s+([a-z][a-z\s.]{1,40}?)\s+([a-z0-9._\/-]+)\s+([0-9]+(?:[.,][0-9]+)*(?:k|rb|ribu|jt|juta)?)(?:\s*,\s*|\s+)(?:jual\s+)?([0-9]+(?:[.,][0-9]+)*(?:k|rb|ribu|jt|juta)?)(?:\s+(?:dp|bayar)\s+([0-9]+(?:[.,][0-9]+)*(?:k|rb|ribu|jt|juta)?)(?:\s+(?:(?:masuk(?:\s+ke)?|ke)\s+)?([a-z0-9._\/-]+))?)?$/iu', $line, $m)) {
            $sourceWallet = $this->findFastWallet($m[2], $wallets);
            if ($sourceWallet && $this->findExactProduct($user, $m[2]) === null) {
                $pair = $this->parseSmartKonterPair($m[3], $m[4]);
                if ($pair === null) {
                    return null;
                }
                [$modal, $sellPrice] = $pair;

                $dpAmount = 0;
                $dpWalletId = null;
                if (! empty($m[5])) {
                    $dpParsed = $this->parseShortThousandAmount($m[5]);
                    if ($dpParsed === null || $dpParsed <= 0 || $dpParsed >= $sellPrice) {
                        return null;
                    }
                    $dpWallet = ! empty($m[6]) ? $this->findFastWallet($m[6], $wallets) : $cashWallet;
                    if (! $dpWallet || $dpWallet->id === $sourceWallet->id) {
                        return null;
                    }
                    $dpAmount = $dpParsed;
                    $dpWalletId = $dpWallet->id;
                }

                $debtAmount = $sellPrice - $dpAmount;
                $debtorName = DebtService::formatDisplayName($m[1]);
                $label = $sourceWallet->is_server_balance ? "Penjualan {$sourceWallet->name}" : "Saldo {$sourceWallet->name}";

                return [
                    'kind' => 'transaction',
                    'raw_line' => $line,
                    'payload' => [
                        'scope' => 'konter',
                        'type' => 'sale',
                        'title' => "{$label} (Hutang {$debtorName})",
                        'amount' => $sellPrice,
                        'cost_amount' => $modal,
                        'debt_amount' => $debtAmount,
                        'debtor_name' => $debtorName,
                        'wallet_id' => $dpWalletId,
                        'target_wallet_id' => $sourceWallet->id,
                        'category_id' => $saleCat?->id,
                    ],
                ];
            }
        }

        // 4b. Kasbon produk terdaftar (+ opsional harga & DP): "kasbon rijal cfc", "kasbon rijal cfc 15k", "kasbon rijal cfc dp 10k d2"
        if (preg_match('/^(?:kasbon|kb)\s+([a-z][a-z\s.]{1,40}?)\s+([a-z0-9._-]+)(?:\s+(?:harga\s+)?([0-9]+(?:[.,][0-9]+)*(?:k|rb|ribu|jt|juta)?))?(?:\s+(?:dp|bayar)\s+([0-9]+(?:[.,][0-9]+)*(?:k|rb|ribu|jt|juta)?)(?:\s+(?:(?:masuk(?:\s+ke)?|ke)\s+)?([a-z0-9._\/-]+))?)?$/iu', $line, $m)) {
            $product = $this->findExactProduct($user, $m[2]);
            if (! $product || ! $serverWallet) {
                return null;
            }

            $sellPrice = ! empty($m[3])
                ? $this->parseFastAmount($m[3], allowBareHundreds: true)
                : (int) ($product->sell_price ?? 0);

            if ($sellPrice === null || $sellPrice <= 0) {
                return null;
            }

            $dpAmount = 0;
            $dpWalletId = null;
            if (! empty($m[4])) {
                $dpParsed = $this->parseShortThousandAmount($m[4]);
                if ($dpParsed === null || $dpParsed <= 0 || $dpParsed >= $sellPrice) {
                    return null;
                }
                $dpWallet = ! empty($m[5]) ? $this->findFastWallet($m[5], $wallets) : $cashWallet;
                if (! $dpWallet) {
                    return null;
                }
                $dpAmount = $dpParsed;
                $dpWalletId = $dpWallet->id;
            }

            $debtAmount = $sellPrice - $dpAmount;
            $debtorName = DebtService::formatDisplayName($m[1]);
            $code = $product->activeCode();

            return [
                'kind' => 'transaction',
                'raw_line' => $line,
                'payload' => [
                    'scope' => 'konter',
                    'type' => 'sale',
                    'product_id' => $product->id,
                    'title' => "{$code} · {$product->name} (Hutang {$debtorName})",
                    'amount' => $sellPrice,
                    'cost_amount' => (int) $product->cost_price,
                    'debt_amount' => $debtAmount,
                    'debtor_name' => $debtorName,
                    'wallet_id' => $dpWalletId,
                    'target_wallet_id' => $serverWallet->id,
                    'category_id' => $saleCat?->id,
                ],
            ];
        }

        // 4c. Ambil / pelunasan titipan memakai produk server maupun dompet/transfer bebas dengan laba konter:
        //     - Dompet/Transfer: "sarman ambil ok 23150, 25k", "sarman ambil d2 200k, 205k", "sarman ambil b 150k, 155k cash|kasbon"
        //     - Produk terdaftar: "sarman ambil akrab69", "mbak maryam lunas akrab69", "sarman ambil cfc 15k cash|kasbon"
        $payableKonterCandidate = null;
        if (preg_match('/^([a-z][a-z\s.]{1,40}?)\s+(ambil|potong|lunas|lunasin|lunasi|bayar)\s+([a-z0-9._\/-]+)\s+([0-9]+(?:[.,][0-9]+)*(?:k|rb|ribu|jt|juta)?)\s*(?:,|ke|jadi)?\s*([0-9]+(?:[.,][0-9]+)*(?:k|rb|ribu|jt|juta)?)(?:\s+(kasbon|kb)|\s+(?:sisa(?:nya)?\s+)?(?:(?:masuk(?:\s+ke)?|ke|pakai|via|lewat)\s+)?([a-z0-9._\/-]+))?$/iu', $line, $m)) {
            $sourceWallet = $this->findFastWallet($m[3], $wallets);
            $pair = $this->parseSmartKonterPair($m[4], $m[5]);
            $excessKasbon = ! empty($m[6]);
            $excessWallet = ! empty($m[7]) ? $this->findFastWallet($m[7], $wallets) : null;
            if ($sourceWallet && $pair !== null && (empty($m[7]) || $excessWallet !== null)) {
                [$modal, $sellPrice] = $pair;
                $label = $sourceWallet->is_server_balance ? "Penjualan {$sourceWallet->name}" : "Saldo {$sourceWallet->name}";
                $payableKonterCandidate = [
                    'raw_name' => $m[1],
                    'verb' => mb_strtolower($m[2]),
                    'title_base' => $label,
                    'sell_price' => $sellPrice,
                    'modal' => $modal,
                    'target_wallet' => $sourceWallet,
                    'product_id' => null,
                    'code_tag' => $sourceWallet->name,
                    'excess_wallet' => $excessWallet,
                    'excess_mode' => $excessKasbon ? 'kasbon' : null,
                ];
            }
        } elseif (preg_match('/^([a-z][a-z\s.]{1,40}?)\s+(ambil|potong|lunas|lunasin|lunasi|bayar)\s+([a-z0-9._-]+)(?:\s+(?:harga\s+)?([0-9]+(?:[.,][0-9]+)*(?:k|rb|ribu|jt|juta)?))?(?:\s+(kasbon|kb)|\s+(?:sisa(?:nya)?\s+)?(?:(?:masuk(?:\s+ke)?|ke|pakai|via|lewat)\s+)?([a-z0-9._\/-]+))?$/iu', $line, $m)) {
            $product = $this->findExactProduct($user, $m[3]);
            if ($product && $serverWallet) {
                $sellPrice = ! empty($m[4])
                    ? $this->parseFastAmount($m[4], allowBareHundreds: true)
                    : (int) ($product->sell_price ?? 0);
                $excessKasbon = ! empty($m[5]);
                $excessWallet = ! empty($m[6]) ? $this->findFastWallet($m[6], $wallets) : null;
                if ($sellPrice !== null && $sellPrice > 0 && (empty($m[6]) || $excessWallet !== null)) {
                    $codeTag = $product->custom_code ?: $product->server_code;
                    $payableKonterCandidate = [
                        'raw_name' => $m[1],
                        'verb' => mb_strtolower($m[2]),
                        'title_base' => "{$codeTag} · {$product->name}",
                        'sell_price' => $sellPrice,
                        'modal' => (int) $product->cost_price,
                        'target_wallet' => $serverWallet,
                        'product_id' => $product->id,
                        'code_tag' => $codeTag,
                        'excess_wallet' => $excessWallet,
                        'excess_mode' => $excessKasbon ? 'kasbon' : null,
                    ];
                }
            }
        }

        if ($payableKonterCandidate !== null) {
            $normalized = DebtService::normalizeName($payableKonterCandidate['raw_name']);
            $openPayables = Debt::where('user_id', $user->id)
                ->where('type', 'payable')
                ->whereIn('status', ['unpaid', 'partial'])
                ->where('remaining_amount', '>', 0)
                ->where('normalized_name', $normalized)
                ->get();

            if ($openPayables->isEmpty()) {
                $openPayables = Debt::where('user_id', $user->id)
                    ->where('type', 'payable')
                    ->whereIn('status', ['unpaid', 'partial'])
                    ->where('remaining_amount', '>', 0)
                    ->where('normalized_name', 'like', '%'.$normalized.'%')
                    ->get();
            }

            $uniqueNames = $openPayables->pluck('normalized_name')->unique();
            $isAmbiguous = $uniqueNames->count() > 1;
            $isExplicitAmbil = in_array($payableKonterCandidate['verb'], ['ambil', 'potong'], true);

            if ($openPayables->isNotEmpty() && ! $isAmbiguous) {
                $debtorName = $openPayables->first()->debtor_name;
                $debtorNorm = $openPayables->first()->normalized_name;

                return [
                    'kind' => 'payable_konter_settlement',
                    'raw_line' => $line,
                    'debtor_name' => $debtorName,
                    'normalized_name' => $debtorNorm,
                    'excess_wallet' => $payableKonterCandidate['excess_wallet'],
                    'excess_mode' => $payableKonterCandidate['excess_mode'],
                    'payload' => [
                        'scope' => 'konter',
                        'type' => 'sale',
                        'title' => "{$payableKonterCandidate['title_base']} (Titipan {$debtorName})",
                        'amount' => $payableKonterCandidate['sell_price'],
                        'cost_amount' => $payableKonterCandidate['modal'],
                        'debt_amount' => 0,
                        'wallet_id' => null,
                        'allow_null_wallet' => true,
                        'target_wallet_id' => $payableKonterCandidate['target_wallet']->id,
                        'category_id' => $saleCat?->id,
                        'product_id' => $payableKonterCandidate['product_id'],
                        'notes' => "Ambil/pelunasan titipan {$debtorName} pakai {$payableKonterCandidate['code_tag']}",
                    ],
                ];
            }

            if ($isAmbiguous) {
                $matchedList = $openPayables->pluck('debtor_name')->unique()->implode(', ');

                return [
                    'kind' => 'payable_konter_settlement',
                    'raw_line' => $line,
                    'debtor_name' => DebtService::formatDisplayName($payableKonterCandidate['raw_name']),
                    'normalized_name' => $normalized,
                    'excess_wallet' => null,
                    'excess_mode' => null,
                    'error_message' => "Nama titipan *{$payableKonterCandidate['raw_name']}* mirip beberapa orang: {$matchedList}. Tulis nama lebih lengkap ya.",
                    'payload' => [
                        'amount' => $payableKonterCandidate['sell_price'],
                        'cost_amount' => $payableKonterCandidate['modal'],
                        'title' => $payableKonterCandidate['title_base'],
                    ],
                ];
            }

            if ($isExplicitAmbil) {
                $displayName = DebtService::formatDisplayName($payableKonterCandidate['raw_name']);

                return [
                    'kind' => 'payable_konter_settlement',
                    'raw_line' => $line,
                    'debtor_name' => $displayName,
                    'normalized_name' => $normalized,
                    'excess_wallet' => null,
                    'excess_mode' => null,
                    'error_message' => "Titipan aktif atas nama *{$displayName}* tidak ditemukan atau sudah habis (Rp 0).",
                    'payload' => [
                        'amount' => $payableKonterCandidate['sell_price'],
                        'cost_amount' => $payableKonterCandidate['modal'],
                        'title' => $payableKonterCandidate['title_base'],
                    ],
                ];
            }
        }

        // 5. Pelunasan & cicilan hutang/piutang maupun titipan/hutang kita:
        //    "eca lunas", "eca lunas cash", "mbak maryam lunas, ok", "dimas cicil 50k", "dimas bayar 50k dari ok"
        $debtPayMatch = null;
        $debtPayConnector = null;
        if (preg_match('/^([a-z][a-z\s.]{1,40}?)\s+(?:lunas|lunasin|lunasi)(?:\s*[,:]?\s*(?:(masuk(?:\s+ke)?|ke|dari|pakai|via|lewat)\s+)?([a-z0-9._\/-]+))?$/iu', $line, $m)) {
            $debtPayMatch = ['name' => $m[1], 'amount_token' => null, 'wallet_token' => $m[3] ?? null];
            $debtPayConnector = mb_strtolower(trim((string) ($m[2] ?? '')));
        } elseif (preg_match('/^([a-z][a-z\s.]{1,40}?)\s+(?:cicil|nyicil|bayar(?:\s+(?:hutang|utang|titipan))?)\s+([0-9]+(?:[.,][0-9]+)*(?:k|rb|ribu|jt|juta)?)(?:\s*[,:]?\s*(?:(masuk(?:\s+ke)?|ke|dari|pakai|via|lewat)\s+)?([a-z0-9._\/-]+))?$/iu', $line, $m)) {
            $debtPayMatch = ['name' => $m[1], 'amount_token' => $m[2], 'wallet_token' => $m[4] ?? null];
            $debtPayConnector = mb_strtolower(trim((string) ($m[3] ?? '')));
        }

        if ($debtPayMatch !== null) {
            $wallet = ! empty($debtPayMatch['wallet_token'])
                ? $this->findFastWallet($debtPayMatch['wallet_token'], $wallets)
                : $cashWallet;
            if (! $wallet) {
                return null;
            }

            $normalized = DebtService::normalizeName($debtPayMatch['name']);
            $openDebts = Debt::where('user_id', $user->id)
                ->whereIn('status', ['unpaid', 'partial'])
                ->where('remaining_amount', '>', 0)
                ->where('normalized_name', $normalized)
                ->get();

            if ($openDebts->isEmpty()) {
                $openDebts = Debt::where('user_id', $user->id)
                    ->whereIn('status', ['unpaid', 'partial'])
                    ->where('remaining_amount', '>', 0)
                    ->where('normalized_name', 'like', '%'.$normalized.'%')
                    ->get();
            }

            if ($openDebts->isEmpty() || $openDebts->pluck('normalized_name')->unique()->count() !== 1) {
                return null;
            }

            $distinctTypes = $openDebts->pluck('type')->unique();
            $selectedType = $distinctTypes->first();
            if ($distinctTypes->count() > 1) {
                $wantsPayable = in_array($debtPayConnector, ['dari', 'pakai'], true)
                    || (bool) preg_match('/\btitipan\b/iu', $line);
                $selectedType = $wantsPayable ? 'payable' : 'receivable';
                $openDebts = $openDebts->where('type', $selectedType)->values();
            }

            $totalRemaining = (int) $openDebts->sum('remaining_amount');
            $payAmount = $debtPayMatch['amount_token'] !== null
                ? $this->parseShortThousandAmount($debtPayMatch['amount_token'])
                : $totalRemaining;

            if ($payAmount === null || $payAmount <= 0 || $payAmount > $totalRemaining) {
                return null;
            }

            return [
                'kind' => 'debt_payment',
                'raw_line' => $line,
                'debtor_name' => $openDebts->first()->debtor_name,
                'debt_type' => $selectedType,
                'amount' => $payAmount,
                'wallet' => $wallet,
                'wallet_name' => $wallet->name,
            ];
        }

        // 6. Titip uang/saldo (dicatat sebagai Hutang Kita + menambah saldo dompet tujuan tanpa masuk laba):
        //    "nopa titip d1 200k", "nopa titip 200k", "nopa titip 200k ke d1"
        $depositMatch = null;
        if (preg_match('/^([a-z][a-z\s.]{1,40}?)\s+titip(?:\s+(?:uang|saldo))?(?:\s+(?:ke|di|masuk(?:\s+ke)?))?\s+([a-z0-9._\/-]+)\s+([0-9]+(?:[.,][0-9]+)*(?:k|rb|ribu|jt|juta)?)$/iu', $line, $m)) {
            $wallet = $this->findFastWallet($m[2], $wallets);
            if ($wallet) {
                $depositMatch = ['name' => $m[1], 'amount_token' => $m[3], 'wallet' => $wallet];
            }
        } elseif (preg_match('/^([a-z][a-z\s.]{1,40}?)\s+titip(?:\s+(?:uang|saldo))?\s+([0-9]+(?:[.,][0-9]+)*(?:k|rb|ribu|jt|juta)?)(?:\s+(?:(?:ke|di|masuk(?:\s+ke)?)\s+)?([a-z0-9._\/-]+))?$/iu', $line, $m)) {
            $wallet = ! empty($m[3]) ? $this->findFastWallet($m[3], $wallets) : $cashWallet;
            if ($wallet) {
                $depositMatch = ['name' => $m[1], 'amount_token' => $m[2], 'wallet' => $wallet];
            }
        }

        if ($depositMatch !== null) {
            $amount = $this->parseShortThousandAmount($depositMatch['amount_token']);
            if ($amount === null || $amount <= 0) {
                return null;
            }

            return [
                'kind' => 'payable_deposit',
                'raw_line' => $line,
                'debtor_name' => DebtService::formatDisplayName($depositMatch['name']),
                'amount' => $amount,
                'wallet' => $depositMatch['wallet'],
            ];
        }

        // 7. Pengeluaran cepat ("beli ...", "bayar ...", "jajan ...", "makan ...", "parkir ...", "bensin ..."):
        //    otomatis ambil Cash jika dompet di belakang tidak ditulis.
        $expenseVerb = null;
        $expenseItem = null;
        $expenseAmtTok = null;
        $expenseWalletTok = null;

        if (preg_match('/^(beli|bayar|jajan|makan|minum|ngopi|parkir|ongkir|bensin)\s+(.+?)\s+([0-9]+(?:[.,][0-9]+)*(?:k|rb|ribu|jt|juta)?)(?:\s+(?:(?:dari|pakai|via|lewat)\s+)?([a-z0-9._\/-]+))?$/iu', $line, $m)) {
            $expenseVerb = mb_strtolower($m[1]);
            $expenseItem = trim($m[2]);
            $expenseAmtTok = $m[3];
            $expenseWalletTok = $m[4] ?? null;
        } elseif (preg_match('/^(jajan|makan|minum|ngopi|parkir|ongkir|bensin)\s+([0-9]+(?:[.,][0-9]+)*(?:k|rb|ribu|jt|juta)?)(?:\s+(?:(?:dari|pakai|via|lewat)\s+)?([a-z0-9._\/-]+))?$/iu', $line, $m)) {
            $expenseVerb = mb_strtolower($m[1]);
            $expenseItem = '';
            $expenseAmtTok = $m[2];
            $expenseWalletTok = $m[3] ?? null;
        }

        if ($expenseVerb !== null && $expenseAmtTok !== null) {
            $fullDesc = trim($expenseVerb.' '.$expenseItem);
            $hasBlockedWord = (bool) preg_match('/\b(saldo|server|chip|kulak|deposit|pulsa|kuota|token|hutang|utang|kasbon|cicilan|titipan|angsuran|pinjaman|pelanggan)\b/iu', $fullDesc);

            if (! $hasBlockedWord) {
                $amount = $this->parseShortThousandAmount($expenseAmtTok);
                $wallet = ! empty($expenseWalletTok) ? $this->findFastWallet($expenseWalletTok, $wallets) : $cashWallet;

                if ($amount !== null && $amount > 0 && $wallet !== null) {
                    $lowerLine = mb_strtolower($line);
                    $matchedCat = $this->matchCategory($lowerLine, $categories);
                    $scope = $matchedCat?->scope
                        ?? (preg_match('/\b(konter|wifi|listrik konter|nota|plastik|kertas|lakban)\b/iu', $lowerLine) ? 'konter' : 'pribadi');
                    $catId = ($matchedCat && $matchedCat->type === 'expense') ? $matchedCat->id : null;

                    return [
                        'kind' => 'transaction',
                        'raw_line' => $line,
                        'payload' => [
                            'scope' => $scope,
                            'type' => 'expense',
                            'title' => ucfirst($expenseVerb).($expenseItem !== '' ? ' '.$expenseItem : ''),
                            'amount' => $amount,
                            'cost_amount' => 0,
                            'wallet_id' => $wallet->id,
                            'target_wallet_id' => null,
                            'category_id' => $catId,
                        ],
                    ];
                }
            }
        }

        // 8. Pemasukan tanpa modal ("masuk c 20k", "masuk d1 50", "masuk c 20 hapus iklan", "masuk 20k", "masuk hapus iklan 20k d1")
        $incomeMatch = null;
        if (preg_match('/^masuk\s+([a-z0-9._\/-]+)\s+([0-9]+(?:[.,][0-9]+)*(?:k|rb|ribu|jt|juta)?)(?:\s+(.+))?$/iu', $line, $m)) {
            $w = $this->findFastWallet($m[1], $wallets);
            if ($w) {
                $incomeMatch = [
                    'wallet' => $w,
                    'amount_token' => $m[2],
                    'title' => ! empty($m[3]) ? ucfirst(trim($m[3])) : 'Pemasukan Jasa / Tanpa Modal',
                ];
            }
        }

        if ($incomeMatch === null && preg_match('/^masuk\s+([0-9]+(?:[.,][0-9]+)*(?:k|rb|ribu|jt|juta)?)(?:\s+(?:(?:ke|di|masuk(?:\s+ke)?)\s+)?([a-z0-9._\/-]+))?$/iu', $line, $m)) {
            $w = ! empty($m[2]) ? $this->findFastWallet($m[2], $wallets) : $cashWallet;
            if ($w) {
                $incomeMatch = [
                    'wallet' => $w,
                    'amount_token' => $m[1],
                    'title' => 'Pemasukan Jasa / Tanpa Modal',
                ];
            }
        }

        if ($incomeMatch === null && preg_match('/^masuk\s+(.+?)\s+([0-9]+(?:[.,][0-9]+)*(?:k|rb|ribu|jt|juta)?)(?:\s+(?:(?:ke|di|masuk(?:\s+ke)?)\s+)?([a-z0-9._\/-]+))?$/iu', $line, $m)) {
            $desc = trim($m[1]);
            $hasBlockedIncome = (bool) preg_match('/\b(hutang|utang|kasbon|titip|pinjam|transfer|pindah|saldo)\b/iu', $desc);
            $w = ! empty($m[3]) ? $this->findFastWallet($m[3], $wallets) : $cashWallet;
            if (! $hasBlockedIncome && $desc !== '' && $w !== null) {
                $incomeMatch = [
                    'wallet' => $w,
                    'amount_token' => $m[2],
                    'title' => ucfirst($desc),
                ];
            }
        }

        if ($incomeMatch !== null) {
            $amount = $this->parseShortThousandAmount($incomeMatch['amount_token']);
            if ($amount !== null && $amount > 0) {
                $incomeCat = $categories->where('scope', 'konter')->firstWhere('type', 'income')
                    ?? $categories->firstWhere('type', 'income');

                return [
                    'kind' => 'transaction',
                    'raw_line' => $line,
                    'payload' => [
                        'scope' => $incomeCat?->scope ?? 'konter',
                        'type' => 'income',
                        'title' => $incomeMatch['title'],
                        'amount' => $amount,
                        'cost_amount' => 0,
                        'wallet_id' => $incomeMatch['wallet']->id,
                        'target_wallet_id' => null,
                        'category_id' => $incomeCat?->id,
                    ],
                ];
            }
        }

        // 9. Perubahan saldo tanpa laba ("tambah d2 1050k", "tambah saldo c 500k", "tambah 1050k d2", "kurang c 50k", "opname c 7444k")
        return $this->parseBalanceAdjustmentLine($line, $wallets, $cashWallet);
    }

    /**
     * @param  Collection<int, Wallet>  $wallets
     * @return array<string, mixed>|null
     */
    private function parseBalanceAdjustmentLine(string $line, Collection $wallets, ?Wallet $cashWallet): ?array
    {
        if (preg_match('/\b(hutang|utang|kasbon|piutang|pinjam)\b/iu', $line)) {
            return null;
        }

        $line = trim($line);
        $adjustMatch = null;
        if (preg_match('/^(tambah|kurangi?)(?:\s+saldo)?\s+([a-z0-9._\/-]+)\s+([0-9]+(?:[.,][0-9]+)*(?:k|rb|ribu|jt|juta)?)(?:\s+(.+))?$/iu', $line, $m)) {
            $w = $this->findFastWallet($m[2], $wallets);
            if ($w) {
                $adjustMatch = [
                    'is_add' => mb_strtolower($m[1]) === 'tambah',
                    'wallet' => $w,
                    'amount_token' => $m[3],
                    'note' => trim((string) ($m[4] ?? '')),
                ];
            }
        }

        if ($adjustMatch === null && preg_match('/^(tambah|kurangi?)(?:\s+saldo)?\s+([0-9]+(?:[.,][0-9]+)*(?:k|rb|ribu|jt|juta)?)(?:\s+(?:(?:ke|dari|di|masuk(?:\s+ke)?)\s+)?([a-z0-9._\/-]+)(?:\s+(.+))?)?$/iu', $line, $m)) {
            $w = ! empty($m[3]) ? $this->findFastWallet($m[3], $wallets) : $cashWallet;
            if ($w) {
                $adjustMatch = [
                    'is_add' => mb_strtolower($m[1]) === 'tambah',
                    'wallet' => $w,
                    'amount_token' => $m[2],
                    'note' => trim((string) ($m[4] ?? '')),
                ];
            }
        }

        if ($adjustMatch !== null) {
            $amount = $this->parseShortThousandAmount($adjustMatch['amount_token']);
            if ($amount !== null && $amount > 0) {
                $w = $adjustMatch['wallet'];
                $isAdd = $adjustMatch['is_add'];
                $delta = $isAdd ? $amount : -$amount;
                $titlePrefix = $isAdd ? 'Tambah Saldo' : 'Kurangi Saldo';
                $title = $adjustMatch['note'] !== ''
                    ? $titlePrefix.' ('.$w->name.'): '.ucfirst($adjustMatch['note'])
                    : "{$titlePrefix}: {$w->name}";

                return [
                    'kind' => 'transaction',
                    'raw_line' => $line,
                    'payload' => [
                        'scope' => $w->is_server_balance ? 'konter' : 'pribadi',
                        'type' => 'adjustment',
                        'title' => $title,
                        'amount' => $amount,
                        'balance_delta' => $delta,
                        'cost_amount' => 0,
                        'wallet_id' => $w->id,
                        'target_wallet_id' => null,
                        'category_id' => null,
                        'notes' => $adjustMatch['note'] !== ''
                            ? $adjustMatch['note']
                            : 'Perubahan saldo tanpa laba via Bot WA',
                    ],
                ];
            }
        }

        if (preg_match('/^(?:opname|set)(?:\s+saldo)?\s+([a-z0-9._\/-]+)\s+([0-9]+(?:[.,][0-9]+)*(?:k|rb|ribu|jt|juta)?)(?:\s+(.+))?$/iu', $line, $m)) {
            $w = $this->findFastWallet($m[1], $wallets);
            $rawTok = trim($m[2]);
            $actual = $rawTok === '0' ? 0 : $this->parseFastAmount($rawTok, allowBareHundreds: false);
            if ($w !== null && $actual !== null && $actual >= 0) {
                return [
                    'kind' => 'wallet_opname',
                    'raw_line' => $line,
                    'wallet' => $w,
                    'actual_balance' => $actual,
                    'notes' => trim((string) ($m[3] ?? '')) ?: null,
                ];
            }
        }

        return null;
    }

    private function findFastWallet(string $token, Collection $wallets): ?Wallet
    {
        $needle = trim(mb_strtolower($token));
        if ($needle === '') {
            return null;
        }

        $matches = $wallets->filter(fn (Wallet $w) => $this->walletMatchesTerm($w, $needle))->values();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    private function findExactProduct(User $user, string $code): ?Product
    {
        $needle = mb_strtolower(trim($code));
        if ($needle === '') {
            return null;
        }

        return $user->products()
            ->where(function ($q) use ($needle): void {
                $q->whereRaw('LOWER(custom_code) = ?', [$needle])
                    ->orWhereRaw('LOWER(server_code) = ?', [$needle]);
            })
            ->first();
    }

    private function parseShortThousandAmount(string $raw): ?int
    {
        $val = $this->parseFastAmount($raw, allowBareHundreds: true);
        if ($val === null) {
            return null;
        }

        $hasSuffix = (bool) preg_match('/(k|rb|ribu|jt|juta)$/i', trim($raw));
        if (! $hasSuffix && $val >= 1 && $val < 10) {
            $val *= 1000;
        }

        return $val;
    }

    private function parseFastAmount(string $raw, bool $allowBareHundreds = true): ?int
    {
        $clean = mb_strtolower(trim($raw));
        if ($clean === '') {
            return null;
        }

        $multiplier = 1;
        if (str_ends_with($clean, 'juta')) {
            $multiplier = 1000000;
            $clean = substr($clean, 0, -4);
        } elseif (str_ends_with($clean, 'jt')) {
            $multiplier = 1000000;
            $clean = substr($clean, 0, -2);
        } elseif (str_ends_with($clean, 'ribu')) {
            $multiplier = 1000;
            $clean = substr($clean, 0, -4);
        } elseif (str_ends_with($clean, 'rb')) {
            $multiplier = 1000;
            $clean = substr($clean, 0, -2);
        } elseif (str_ends_with($clean, 'k')) {
            $multiplier = 1000;
            $clean = substr($clean, 0, -1);
        }

        $clean = trim($clean);
        if ($clean === '' || ! preg_match('/^[0-9.,]+$/', $clean)) {
            return null;
        }

        if ($multiplier > 1) {
            $normalized = str_replace(',', '.', $clean);
            if (! is_numeric($normalized)) {
                return null;
            }
            $value = (int) round((float) $normalized * $multiplier);

            return $value > 0 ? $value : null;
        }

        $digitsOnly = str_replace(['.', ','], '', $clean);
        if (! ctype_digit($digitsOnly)) {
            return null;
        }

        $val = (int) $digitsOnly;
        if ($val <= 0) {
            return null;
        }

        if (! $allowBareHundreds && $val < 1000) {
            return null;
        }

        if ($allowBareHundreds && $val >= 10 && $val < 1000) {
            $val *= 1000;
        }

        return $val;
    }

    /**
     * @return array{0: int, 1: int}|null
     */
    private function parseSmartKonterPair(string $modalTok, string $sellTok): ?array
    {
        $modalHasSuffix = (bool) preg_match('/(k|rb|ribu|jt|juta)$/i', trim($modalTok));
        $sellHasSuffix = (bool) preg_match('/(k|rb|ribu|jt|juta)$/i', trim($sellTok));

        $modalBare = ! $modalHasSuffix && ctype_digit(str_replace(['.', ','], '', trim($modalTok)))
            ? (int) str_replace(['.', ','], '', trim($modalTok))
            : null;
        $sellBare = ! $sellHasSuffix && ctype_digit(str_replace(['.', ','], '', trim($sellTok)))
            ? (int) str_replace(['.', ','], '', trim($sellTok))
            : null;

        $modal = $this->parseFastAmount($modalTok, allowBareHundreds: true);
        $sell = $this->parseFastAmount($sellTok, allowBareHundreds: true);

        if ($modal === null || $sell === null) {
            return null;
        }

        // Handle e.g. "29.299 33k" or "150k 155" cleanly
        if ($modal >= 10000 && $sellBare !== null && $sellBare >= 10 && $sellBare < 1000) {
            $sell = $sellBare * 1000;
        }
        if ($sell >= 10000 && $modalBare !== null && $modalBare >= 10 && $modalBare < 1000) {
            $modal = $modalBare * 1000;
        }

        if ($modal <= 0 || $sell < $modal) {
            return null;
        }

        return [$modal, $sell];
    }

    /**
     * @param  list<Transaction>  $txs
     * @param  list<array<string, mixed>>  $payments
     * @param  list<array{debt: Debt, wallet: ?Wallet}>  $deposits
     * @param  list<Wallet>  $unchangedOpnames
     */
    private function formatFastPathReply(User $user, array $txs, array $payments, array $deposits = [], array $unchangedOpnames = []): string
    {
        if (count($txs) === 1 && $payments === [] && $deposits === [] && $unchangedOpnames === []) {
            return str_replace('✅ *Transaksi Tercatat*', '⚡ *Tercatat Instan*', $this->formatSuccessReply($txs[0]));
        }

        $totalOps = count($txs) + count($payments) + count($deposits) + count($unchangedOpnames);
        $lines = [
            $totalOps === 1 ? '⚡ *Tercatat Instan*' : "⚡ *Tercatat Instan ({$totalOps} Mutasi)*",
        ];
        $touchedWalletIds = collect();

        foreach ($txs as $i => $tx) {
            if ($tx->type === 'debt_payment' && $payments !== []) {
                if ($tx->wallet_id) {
                    $touchedWalletIds->push($tx->wallet_id);
                }

                continue;
            }
            $tx->loadMissing(['wallet', 'targetWallet', 'debt', 'payments.wallet', 'debtPayments']);
            $n = $i + 1;
            if ($tx->type === 'sale') {
                $profit = $tx->profitAmount();
                $sign = $profit >= 0 ? '+' : '-';
                $destParts = [];
                if ($tx->payments->isNotEmpty()) {
                    foreach ($tx->payments as $p) {
                        $destParts[] = ($p->wallet?->name ?? 'Dompet').' Rp '.number_format($p->amount, 0, ',', '.');
                    }
                } elseif ($tx->wallet) {
                    $destParts[] = $tx->wallet->name;
                }
                $titipanPaid = (int) $tx->debtPayments->sum('amount');
                if ($titipanPaid > 0) {
                    $destParts[] = 'Potong Titipan Rp '.number_format($titipanPaid, 0, ',', '.');
                }
                if ($tx->debt_amount > 0 && $tx->debt) {
                    $destParts[] = 'Piutang '.$tx->debt->debtor_name.' Rp '.number_format($tx->debt_amount, 0, ',', '.');
                }
                $dest = $destParts !== [] ? implode(' + ', $destParts) : 'Cash';
                $lines[] = "{$n}. *{$tx->title}*: Rp ".number_format($tx->amount, 0, ',', '.')." → {$dest} (Modal Rp ".number_format($tx->cost_amount, 0, ',', '.').", Laba *{$sign}Rp ".number_format(abs($profit), 0, ',', '.').'*)';
            } elseif ($tx->type === 'transfer') {
                $lines[] = "{$n}. *{$tx->title}*: Rp ".number_format($tx->amount, 0, ',', '.');
            } elseif ($tx->type === 'expense') {
                $lines[] = "{$n}. *{$tx->title}*: -Rp ".number_format($tx->amount, 0, ',', '.').' ('.($tx->wallet?->name ?? 'Cash').')';
            } elseif ($tx->type === 'income') {
                $lines[] = "{$n}. *{$tx->title}*: +Rp ".number_format($tx->amount, 0, ',', '.').' ('.($tx->wallet?->name ?? 'Cash').')';
            } elseif ($tx->type === 'adjustment') {
                $delta = (int) ($tx->balance_delta ?? 0);
                $sign = $delta >= 0 ? '+' : '-';
                $lines[] = "{$n}. *{$tx->title}*: {$sign}Rp ".number_format($tx->amount, 0, ',', '.').' ('.($tx->wallet?->name ?? 'Cash').', Non-laba)';
            }
            if ($tx->wallet_id) {
                $touchedWalletIds->push($tx->wallet_id);
            }
            if ($tx->target_wallet_id) {
                $touchedWalletIds->push($tx->target_wallet_id);
            }
        }

        foreach ($payments as $p) {
            $statusLabel = ($p['remaining_after'] ?? 0) === 0
                ? 'Lunas'
                : 'Sisa Rp '.number_format((int) $p['remaining_after'], 0, ',', '.');
            if (($p['type'] ?? 'receivable') === 'payable') {
                $lines[] = '• Bayar Hutang/Titipan *'.$p['debtor_name'].'*: -Rp '.number_format((int) $p['paid_now'], 0, ',', '.').' dari '.($p['wallet_name'] ?? '-')." ({$statusLabel})";
            } else {
                $lines[] = '• Pelunasan Piutang *'.$p['debtor_name'].'*: +Rp '.number_format((int) $p['paid_now'], 0, ',', '.').' → '.($p['wallet_name'] ?? '-')." ({$statusLabel})";
            }
            if (! empty($p['wallet_name'])) {
                $pw = $user->wallets()->where('name', $p['wallet_name'])->first();
                if ($pw) {
                    $touchedWalletIds->push($pw->id);
                }
            }
        }

        foreach ($deposits as $dep) {
            $debt = $dep['debt'];
            $w = $dep['wallet'];
            if (($dep['kind'] ?? 'payable') === 'receivable') {
                $lines[] = '• Pinjaman *'.$debt->debtor_name.'* (Tanpa Laba): Rp '.number_format((int) $debt->total_amount, 0, ',', '.').' keluar dari '.($w?->name ?? '-').' → Masuk Piutang';
            } else {
                $lines[] = '• Titipan *'.$debt->debtor_name.'* (Hutang Kita): +Rp '.number_format((int) $debt->total_amount, 0, ',', '.').' → '.($w?->name ?? '-').' (Non-laba)';
            }
            if ($w) {
                $touchedWalletIds->push($w->id);
            }
        }

        foreach ($unchangedOpnames as $uw) {
            $lines[] = '• Opname *'.$uw->name.'*: saldo sudah pas Rp '.number_format((int) $uw->balance, 0, ',', '.').' (tidak berubah)';
            $touchedWalletIds->push($uw->id);
        }

        $wallets = $user->wallets()
            ->where('is_active', true)
            ->when($touchedWalletIds->isNotEmpty(), fn ($q) => $q->whereIn('id', $touchedWalletIds->unique()->all()))
            ->get();

        if ($wallets->isNotEmpty()) {
            $lines[] = '---';
            foreach ($wallets as $w) {
                $lines[] = '• Saldo '.$w->name.': Rp '.number_format($w->balance, 0, ',', '.');
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function formatPreviewReply(array $payload, string $walletName, string $catName, string $source, User $user): string
    {
        $lines = [
            '🔍 *Preview Parsing* ('.$source.' · '.strtoupper((string) $payload['scope']).' / '.$payload['type'].')',
            '• Keterangan: '.$payload['title'],
            '• Kategori: '.$catName.' · Dompet: '.$walletName,
            '• Nominal: Rp '.number_format((int) $payload['amount'], 0, ',', '.'),
        ];

        if (($payload['type'] ?? '') === 'sale' && ! empty($payload['cost_amount'])) {
            $profit = (int) $payload['amount'] - (int) $payload['cost_amount'];
            $lines[] = '• Modal Server: Rp '.number_format((int) $payload['cost_amount'], 0, ',', '.').' · Laba: +Rp '.number_format($profit, 0, ',', '.');
        }

        if (! empty($payload['payments'])) {
            $parts = [];
            foreach ($payload['payments'] as $p) {
                $wn = Wallet::where('user_id', $user->id)->find($p['wallet_id'])?->name ?? 'Dompet';
                $parts[] = "{$wn}: Rp ".number_format((int) $p['amount'], 0, ',', '.');
            }
            $lines[] = '• Split Pembayaran: '.implode(' + ', $parts);
        }

        if (! empty($payload['debt_amount']) && ! empty($payload['debtor_name'])) {
            $lines[] = '• Hutang ('.$payload['debtor_name'].'): Rp '.number_format((int) $payload['debt_amount'], 0, ',', '.');
        }

        return implode("\n", $lines);
    }

    private function tryHandleOrderReminderCommand(User $user, string $senderNumber, string $text, bool $dryRun): ?string
    {
        $trimmed = trim($text);
        $lower = mb_strtolower($trimmed);

        // 1. List active order reminders: "pesanan" / "cek pesanan" / "daftar pesanan"
        if (in_array($lower, ['pesanan', 'cek pesanan', 'daftar pesanan', 'list pesanan'], true)) {
            $active = $user->orderReminders()
                ->where('status', 'pending')
                ->orderBy('next_remind_at')
                ->get();

            if ($active->isEmpty()) {
                return "✅ Tidak ada pengingat pesanan yang sedang aktif saat ini.\n\n_Buat baru:_ `pesanan, Mbak Maryam, paket akrab69 sudah titip uang, 7wib`";
            }

            $lines = ['📌 *Daftar Pengingat Pesanan Aktif*'];
            foreach ($active as $i => $ord) {
                $n = $i + 1;
                $nextWib = CarbonImmutable::parse($ord->next_remind_at ?? $ord->scheduled_at)
                    ->setTimezone(OrderReminderService::TZ)
                    ->translatedFormat('d M Y, H:i');
                $countNote = $ord->reminder_count > 0 ? " · Sudah diingatkan {$ord->reminder_count}x" : '';
                $lines[] = "{$n}. *{$ord->customer_name}* (#{$ord->id})";
                $lines[] = "   • Pesanan: {$ord->description}";
                $lines[] = "   • Notif berikut: *{$nextWib} WIB*{$countNote}";
            }
            $lines[] = '';
            $lines[] = '_Tandai selesai:_ `pesanan <nama> selesai`';

            return implode("\n", $lines);
        }

        // 2. Mark order completed: "pesanan Mbak Maryam selesai" / "pesanan selesai Mbak Maryam" / "pesanan #3 selesai"
        $completeQuery = null;
        if (preg_match('/^pesanan\s+(.+?)\s+(?:selesai|beres|sudah|done)$/iu', $trimmed, $m)) {
            $completeQuery = trim($m[1]);
        } elseif (preg_match('/^pesanan\s+(?:selesai|beres|done)\s+(.+)$/iu', $trimmed, $m)) {
            $completeQuery = trim($m[1]);
        }

        if ($completeQuery !== null && $completeQuery !== '') {
            if ($dryRun) {
                return "🔍 *Preview Selesaikan Pesanan:* akan menandai pesanan *{$completeQuery}* selesai & menghentikan pengingat per jam.";
            }

            $res = $this->orderReminders->completeByQuery($user, $completeQuery);
            if ($res['ambiguous']) {
                $list = $res['candidates']->map(fn (OrderReminder $r) => "• `#{$r->id}` *{$r->customer_name}* — {$r->description}")->implode("\n");

                return "Ada beberapa pesanan yang mirip dengan \"{$completeQuery}\":\n{$list}\n\nKetik lebih spesifik atau pakai nomor, contoh: `pesanan #{$res['candidates']->first()->id} selesai`";
            }

            if (! $res['ok']) {
                return "❌ Tidak ditemukan pesanan aktif atas nama \"{$completeQuery}\". Ketik `pesanan` untuk melihat daftar aktif.";
            }

            $first = $res['completed']->first();
            $descList = $res['completed']->pluck('description')->implode('; ');

            return implode("\n", [
                '✅ *Pesanan Selesai!*',
                "• *Pemesan:* {$first->customer_name}",
                "• *Pesanan:* {$descList}",
                '',
                'Pengingat otomatis per jam untuk pesanan ini sudah dihentikan.',
            ]);
        }

        // 3. Create order reminder: "pesanan, Mbak Maryam, paket akrab69 sudah titip uang, 7wib"
        if (preg_match('/^pesanan\s*[,;:]\s*(.+)$/isu', $trimmed, $m)) {
            $rawParts = preg_split('/\s*[,;]\s*/', trim($m[1])) ?: [];
            $parts = array_values(array_filter(array_map('trim', $rawParts), fn ($v) => $v !== ''));

            if (count($parts) < 3) {
                return "❌ Format pengingat pesanan kurang lengkap.\nGunakan: `pesanan, Nama, Deskripsi pesanan, Jam`\nContoh: `pesanan, Mbak Maryam, paket akrab69 sudah titip uang, 7wib`";
            }

            $customerName = $parts[0];
            $timeExpr = $parts[count($parts) - 1];
            $description = implode(', ', array_slice($parts, 1, count($parts) - 2));

            if ($dryRun) {
                $previewTime = $this->orderReminders->parseWibTime($timeExpr);
                if (! $previewTime) {
                    return "❌ Format jam \"{$timeExpr}\" belum dikenali. Contoh: `7wib`, `07:30`, `19wib`.";
                }

                return "🔍 *Preview Pengingat Pesanan:* *{$customerName}* — \"{$description}\" mulai *{$previewTime->translatedFormat('d M Y, H:i')} WIB* (berulang tiap 1 jam).";
            }

            try {
                $reminder = $this->orderReminders->createFromCommand(
                    $user,
                    $senderNumber,
                    $customerName,
                    $description,
                    $timeExpr
                );
            } catch (InvalidArgumentException $e) {
                return '❌ '.$e->getMessage();
            }

            $schedStr = CarbonImmutable::parse($reminder->scheduled_at)
                ->setTimezone(OrderReminderService::TZ)
                ->translatedFormat('d M Y, H:i');
            $doneCmd = 'pesanan '.mb_strtolower($reminder->customer_name).' selesai';

            return implode("\n", [
                '📌 *Pengingat Pesanan Tersimpan!*',
                "• *Pemesan:* {$reminder->customer_name}",
                "• *Pesanan:* {$reminder->description}",
                "• *Mulai Diingatkan:* {$schedStr} WIB",
                '• *Pengulangan:* Setiap 1 jam sekali sampai selesai',
                '',
                '_(Murni pengingat: tidak menyentuh saldo atau catatan keuangan.)_',
                "Tandai selesai kapan saja dengan ketik: `{$doneCmd}`",
            ]);
        }

        return null;
    }
}
