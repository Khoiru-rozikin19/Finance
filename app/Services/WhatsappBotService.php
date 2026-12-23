<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WaLog;
use App\Models\WhatsappSetting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class WhatsappBotService
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly AiParserService $aiParser,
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
        $text = trim($rawText);
        $setting = $user->whatsappSetting()->firstOrCreate(['user_id' => $user->id]);

        if ($text === '' && ($imageBase64 === null || $imageBase64 === '')) {
            return [
                'status' => 'ignored',
                'reply' => 'Pesan kosong. Ketik "menu" untuk melihat panduan.',
            ];
        }

        // 0. Mode switching & memory reset commands work across all modes
        if ($imageBase64 === null) {
            $modeReply = $this->tryHandleModeCommand($user, $setting, $text, $dryRun);
            if ($modeReply !== null) {
                return [
                    'status' => 'command',
                    'reply' => $modeReply,
                    'transaction' => null,
                ];
            }
        }

        $aiMode = $setting->effectiveAiMode();

        // In Mode Chatbot Biasa ('chat'), skip rule-parser & skip DB logging (wa_logs),
        // giving Gemini read-only DB access + free general chat!
        if ($aiMode === 'chat') {
            $aiResult = $this->aiParser->runAssistant(
                user: $user,
                setting: $setting,
                mode: 'chat',
                text: $text,
                imageBase64: $imageBase64,
                mimeType: $mimeType,
                rememberMemory: ! $dryRun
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
                'reply' => $aiResult['reply'],
                'transaction' => null,
            ];
        }

        // 1. Query / Utility Commands (saldo, rekap, untung, batal, menu)
        if ($imageBase64 === null) {
            $commandReply = $this->tryHandleCommand($user, $text, $dryRun);
            if ($commandReply !== null) {
                return [
                    'status' => 'command',
                    'reply' => $commandReply,
                    'transaction' => null,
                ];
            }
        }

        // 2. Fast Rule-Based Parser (text only)
        $source = 'wa_rule';
        $payload = $imageBase64 === null ? $this->parseWithRules($user, $setting, $text) : null;

        if ($payload !== null) {
            if ($dryRun) {
                $walletName = Wallet::where('user_id', $user->id)->find($payload['wallet_id'])?->name ?? '-';
                $catName = ! empty($payload['category_id'])
                    ? (Category::where('user_id', $user->id)->find($payload['category_id'])?->name ?? '-')
                    : '-';

                return [
                    'status' => 'preview',
                    'reply' => $this->formatPreviewReply($payload, $walletName, $catName, $source),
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

        // 3. Mode Manajemen Keuangan AI (full read + write DB tools via Function Calling)
        $aiError = null;
        if ($aiMode === 'finance') {
            $effectiveMode = $dryRun ? 'chat' : 'finance';
            $aiResult = $this->aiParser->runAssistant(
                user: $user,
                setting: $setting,
                mode: $effectiveMode,
                text: $text,
                imageBase64: $imageBase64,
                mimeType: $mimeType,
                rememberMemory: ! $dryRun
            );

            if ($aiResult !== null) {
                $touchedTxId = $aiResult['transaction_id'] ?? null;
                $tx = $touchedTxId ? Transaction::where('user_id', $user->id)->find($touchedTxId) : null;
                $usedWrite = collect($aiResult['used_tools'] ?? [])->intersect([
                    'create_transaction',
                    'update_transaction',
                    'delete_transaction',
                    'adjust_wallet_balance',
                    'manage_wallet',
                    'manage_category_or_budget',
                ])->isNotEmpty();

                $logStatus = ($tx !== null || $usedWrite) ? 'processed' : 'chat';
                $log = null;

                if (! $dryRun) {
                    $log = WaLog::create([
                        'user_id' => $user->id,
                        'sender_number' => $senderNumber,
                        'message_type' => $imageBase64 !== null ? 'image' : 'text',
                        'raw_message' => $text !== '' ? $text : '[Foto]',
                        'parsed_payload' => [
                            'mode' => 'finance',
                            'tools' => $aiResult['used_tools'] ?? [],
                            'reply' => $aiResult['reply'],
                        ],
                        'status' => $logStatus,
                        'transaction_id' => $tx?->id,
                    ]);
                }

                return [
                    'status' => $logStatus,
                    'reply' => $aiResult['reply'],
                    'transaction' => $tx,
                    'log' => $log,
                ];
            }

            $aiError = $this->aiParser->getLastError();
        }

        $errorMsg = $aiError ?: ($imageBase64 !== null
            ? 'Foto struk belum bisa dibaca (aktifkan Mode Manajemen Keuangan AI di menu Bot WhatsApp).'
            : 'Nominal atau format transaksi belum dikenali. Contoh: "makan 20rb cash" atau aktifkan Mode Manajemen Keuangan (/mode keuangan).');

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

        if (in_array($lower, ['/mode', 'cek mode'], true)) {
            $label = match ($setting->effectiveAiMode()) {
                'finance' => 'Mode Manajemen Keuangan (Baca + Ubah DB)',
                'chat' => 'Mode Chatbot Biasa (Gemini + Baca DB, Tanpa Log)',
                default => 'Nonaktif (Hanya Rule Parser)',
            };

            return implode("\n", [
                "🤖 *Mode AI Aktif:* {$label}",
                'Ganti mode kapan saja:',
                '• `/mode keuangan` — Manajemen Keuangan Penuh',
                '• `/mode chat` — Chatbot Biasa (Tanpa Log)',
                '• `/mode off` — Matikan Kedua Mode AI',
                '• `/reset` — Bersihkan riwayat obrolan sementara',
            ]);
        }

        if (in_array($lower, ['/mode keuangan', '/mode finance'], true)) {
            if (empty($setting->ai_api_key) || $setting->ai_provider === 'none') {
                return '❌ Provider / API Key AI belum diatur di web `/whatsapp`.';
            }
            if (! $dryRun) {
                $setting->update(['ai_mode' => 'finance', 'ai_enabled' => true]);
                $this->aiParser->clearMemory($user);
            }

            return '✅ Beralih ke *Mode Manajemen Keuangan*. AI sekarang bisa mencatat, mengedit, menghapus, dan menganalisis database keuanganmu.';
        }

        if (in_array($lower, ['/mode chat', '/mode chatbot'], true)) {
            if (empty($setting->ai_api_key) || $setting->ai_provider === 'none') {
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

            return '⛔ Kedua mode AI dimatikan. Bot sekarang hanya memakai Rule Parser cepat & perintah standar (`saldo`, `rekap`, `untung`).';
        }

        return null;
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

    private function tryHandleCommand(User $user, string $text, bool $dryRun): ?string
    {
        $lower = mb_strtolower(trim($text));

        if (in_array($lower, ['menu', 'help', 'bantuan', 'format', '?'], true)) {
            return implode("\n", [
                '📒 *Panduan Bot FinBot Ledger*',
                '',
                '• *Jual Pulsa/Token (modal & jual):*',
                '  `tsel 20rb m 20150 j 22rb cash`',
                '  `token 50 50300 53000 dana`',
                '• *Kulak / Isi Saldo Server:*',
                '  `kulak server 1jt bca`',
                '• *Jasa / Pemasukan Konter:*',
                '  `admin tarik tunai 10rb cash`',
                '• *Pengeluaran Pribadi / Konter:*',
                '  `makan nasgor 24rb cash`',
                '  `wifi konter 345rb bca`',
                '• *Cek Laporan:*',
                '  `saldo` · `rekap` · `untung` · `batal`',
                '• *Mode AI:*',
                '  `/mode keuangan` · `/mode chat` · `/mode off` · `/reset`',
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
            $lines[] = '*Total Saldo:* Rp '.number_format((int) $wallets->sum('balance'), 0, ',', '.');

            return implode("\n", $lines);
        }

        if (in_array($lower, ['rekap', 'hari ini', 'rekap hari ini', 'untung', 'untung hari ini', 'laba'], true)) {
            $todayStart = CarbonImmutable::now()->startOfDay();
            $todayTx = $user->transactions()->where('transacted_at', '>=', $todayStart)->get();

            $omzet = (int) $todayTx->where('scope', 'konter')->whereIn('type', ['sale', 'income'])->sum('amount');
            $grossProfit = (int) $todayTx->where('type', 'sale')->sum(fn (Transaction $t) => $t->profitAmount());
            $konterIncome = (int) $todayTx->where('scope', 'konter')->where('type', 'income')->sum('amount');
            $konterExpense = (int) $todayTx->where('scope', 'konter')->where('type', 'expense')->sum('amount');
            $netProfit = $grossProfit + $konterIncome - $konterExpense;
            $pribadiExpense = (int) $todayTx->where('scope', 'pribadi')->where('type', 'expense')->sum('amount');

            return implode("\n", [
                '📊 *Rekap Hari Ini ('.CarbonImmutable::now()->format('d M Y').')*',
                "• Total transaksi: {$todayTx->count()}x",
                '• Omzet Konter: Rp '.number_format($omzet, 0, ',', '.'),
                '• Laba Bersih Konter: '.($netProfit >= 0 ? '+' : '-').'Rp '.number_format(abs($netProfit), 0, ',', '.'),
                '• Pengeluaran Pribadi: Rp '.number_format($pribadiExpense, 0, ',', '.'),
            ]);
        }

        if (in_array($lower, ['untung bulan ini', 'rekap bulan ini', 'bulan ini'], true)) {
            $monthStart = CarbonImmutable::now()->startOfMonth();
            $monthTx = $user->transactions()->where('transacted_at', '>=', $monthStart)->get();

            $omzet = (int) $monthTx->where('scope', 'konter')->whereIn('type', ['sale', 'income'])->sum('amount');
            $grossProfit = (int) $monthTx->where('type', 'sale')->sum(fn (Transaction $t) => $t->profitAmount());
            $konterIncome = (int) $monthTx->where('scope', 'konter')->where('type', 'income')->sum('amount');
            $konterExpense = (int) $monthTx->where('scope', 'konter')->where('type', 'expense')->sum('amount');
            $netProfit = $grossProfit + $konterIncome - $konterExpense;
            $pribadiExpense = (int) $monthTx->where('scope', 'pribadi')->where('type', 'expense')->sum('amount');

            return implode("\n", [
                '📈 *Rekap Bulan '.CarbonImmutable::now()->translatedFormat('F Y').'*',
                '• Omzet Konter: Rp '.number_format($omzet, 0, ',', '.'),
                '• Laba Bersih Konter: '.($netProfit >= 0 ? '+' : '-').'Rp '.number_format(abs($netProfit), 0, ',', '.'),
                '• Pengeluaran Pribadi: Rp '.number_format($pribadiExpense, 0, ',', '.'),
            ]);
        }

        if (in_array($lower, ['batal', 'hapus terakhir', 'undo'], true)) {
            if ($dryRun) {
                return 'Mode simulasi: perintah `batal` akan menghapus transaksi WA terakhir (< 10 menit).';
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

    /**
     * Rule-based parser using dynamic user wallets & categories from DB.
     *
     * @return array<string, mixed>|null
     */
    private function parseWithRules(User $user, WhatsappSetting $setting, string $text): ?array
    {
        $lower = mb_strtolower($text);

        // Guard: skip rule parser for questions or conversational prompts so AI handles Q&A/chat safely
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

        // Detect wallets mentioned in chat
        [$sourceWallet, $destWallet] = $this->detectWallets($lower, $wallets);

        // 0. Cross-wallet konter sale / topup / tarik tunai with profit/admin:
        //    e.g. "Jual dana 15k masuk ke cash untung 3k" or "topup dana 50k ke cash admin 3k"
        $crossSale = $this->tryParseCrossWalletSale($lower, $wallets, $categories, $sourceWallet, $destWallet, $serverWallet);
        if ($crossSale !== null) {
            return $crossSale;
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

            // In "kulak server 500rb bca", "server" appears before "bca", so flip server -> target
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

        // 2. Check Konter Sale with explicit modal & jual:
        //    Examples: "tsel 20rb m 20150 j 22rb cash", "token 50 50300 53000 dana", "xl 15gb 53500/58000 bca"
        $salePair = $this->extractModalAndJual($lower);
        if ($salePair !== null) {
            [$costAmount, $sellAmount] = $salePair;
            $payWallet = $sourceWallet ?? $defaultWallet;
            if ($payWallet->is_server_balance && $nonServerWallets->isNotEmpty()) {
                $payWallet = $defaultWallet;
            }

            $matchedCat = $this->matchCategory($lower, $categories->where('scope', 'konter')->where('type', 'sale'))
                ?? $categories->firstWhere('type', 'sale');

            return [
                'scope' => 'konter',
                'type' => 'sale',
                'title' => $this->cleanSaleTitle($text, $wallets),
                'amount' => $sellAmount,
                'cost_amount' => $costAmount,
                'wallet_id' => $payWallet->id,
                'target_wallet_id' => $serverWallet?->id,
                'category_id' => $matchedCat?->id,
            ];
        }

        // 3. Standard single-amount income / expense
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

        // Map `sale` type without modal fallback to income/sale gracefully
        if ($type === 'sale') {
            $scope = 'konter';
        }

        $wallet = $sourceWallet ?? $defaultWallet;

        return [
            'scope' => $scope,
            'type' => $type,
            'title' => $this->cleanTitle($text, $wallets),
            'amount' => $amount,
            'cost_amount' => 0,
            'wallet_id' => $wallet->id,
            'target_wallet_id' => $type === 'sale' ? $serverWallet?->id : null,
            'category_id' => $matchedCategory?->id,
        ];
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
    private function extractModalAndJual(string $lower): ?array
    {
        // Explicit "m <modal> j <jual>" or "modal <modal> jual <jual>"
        if (preg_match('/\bm(?:odal)?\s*(\d+(?:[.,]\d+)?)\s*(jt|juta|rb|ribu|k)?\s*(?:\/|\s)+j(?:ual)?\s*(\d+(?:[.,]\d+)?)\s*(jt|juta|rb|ribu|k)?\b/u', $lower, $m)) {
            $cost = $this->parseAmountToken($m[1], $m[2] ?? '');
            $sell = $this->parseAmountToken($m[3], $m[4] ?? '');
            if ($cost > 0 && $sell > 0) {
                return [$cost, $sell];
            }
        }

        // Compact konter pattern: "<product> <nominal> <modal> <jual>" or "<modal>/<jual>" e.g. "token 50 50300 53000 dana"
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
        if (preg_match_all('/(\d+(?:[.,]\d+)?)\s*(jt|juta|rb|ribu|k)?\b/u', $lower, $matches, PREG_SET_ORDER)) {
            // Prefer tokens that carry a unit (rb/jt/k) or values >= 500
            foreach ($matches as $m) {
                $unit = $m[2] ?? '';
                $val = $this->parseAmountToken($m[1], $unit);
                if ($unit !== '' && $val > 0) {
                    return $val;
                }
            }

            foreach (array_reverse($matches) as $m) {
                $val = $this->parseAmountToken($m[1], $m[2] ?? '');
                if ($val >= 500) {
                    return $val;
                }
            }
        }

        return 0;
    }

    private function parseAmountToken(string $num, string $unit): int
    {
        $clean = str_replace(',', '.', $num);
        // Handle Indonesian thousands dot like 20.000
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
        $title = preg_replace('/\bm(?:odal)?\s*\d+(?:[.,]\d+)?\s*(?:jt|juta|rb|ribu|k)?\s*(?:\/|\s)+j(?:ual)?\s*\d+(?:[.,]\d+)?\s*(?:jt|juta|rb|ribu|k)?\b/iu', '', $raw) ?? $raw;
        $title = preg_replace('/\b\d{4,7}\s*(?:\/|\s)\s*\d{4,7}\b/u', '', $title) ?? $title;
        $title = $this->stripWalletAndFillerWords($title, $wallets);

        return $title !== '' ? mb_ucfirst($title) : 'Penjualan Konter';
    }

    /**
     * @param  Collection<int, Wallet>  $wallets
     */
    private function stripWalletAndFillerWords(string $title, Collection $wallets): string
    {
        $wordsToStrip = ['pakai', 'via', 'lewat', 'masuk', 'dari', 'ke', 'ambil', 'di'];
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
        $tx->loadMissing(['wallet', 'targetWallet', 'category']);

        $lines = [
            '✅ *Tercatat!* ('.strtoupper($tx->scope).' · '.$tx->sourceLabel().')',
            "• Keterangan: *{$tx->title}*",
            '• Kategori: '.($tx->category?->name ?? '-'),
        ];

        if ($tx->type === 'sale') {
            $lines[] = '• Harga Jual: Rp '.number_format($tx->amount, 0, ',', '.').' → '.($tx->wallet?->name ?? '-');
            if ($tx->cost_amount > 0) {
                $lines[] = '• Modal: Rp '.number_format($tx->cost_amount, 0, ',', '.').' (Laba: *+Rp '.number_format($tx->profitAmount(), 0, ',', '.').'*)';
            }
        } elseif ($tx->type === 'transfer') {
            $lines[] = '• Transfer: '.($tx->wallet?->name ?? '-').' → '.($tx->targetWallet?->name ?? '-');
            $lines[] = '• Nominal: Rp '.number_format($tx->amount, 0, ',', '.');
        } else {
            $sign = $tx->type === 'income' ? '+' : '-';
            $lines[] = "• Nominal: {$sign}Rp ".number_format($tx->amount, 0, ',', '.').' ('.($tx->wallet?->name ?? '-').')';
        }

        if ($tx->wallet) {
            $lines[] = '• Saldo '.($tx->wallet->name).': Rp '.number_format($tx->wallet->balance, 0, ',', '.');
        }
        if (in_array($tx->type, ['sale', 'transfer'], true) && $tx->targetWallet && $tx->targetWallet->id !== $tx->wallet?->id) {
            $lines[] = '• Saldo '.($tx->targetWallet->name).': Rp '.number_format($tx->targetWallet->balance, 0, ',', '.');
        }

        return implode("\n", $lines);
    }

    /**
     * Parse cross-wallet sales such as "Jual dana 15k masuk ke cash untung 3k"
     * where one wallet funds the modal/principal and another receives modal + profit.
     *
     * @param  Collection<int, Wallet>  $wallets
     * @param  Collection<int, Category>  $categories
     * @return array<string, mixed>|null
     */
    private function tryParseCrossWalletSale(
        string $lower,
        Collection $wallets,
        Collection $categories,
        ?Wallet $sourceWallet,
        ?Wallet $destWallet,
        ?Wallet $serverWallet
    ): ?array {
        $isSaleVerb = (bool) preg_match('/\b(jual|top\s?up|isi\s?saldo|kirim|tarik\s?tunai|gestun)\b/u', $lower);
        $hasProfitWord = (bool) preg_match('/\b(untung|admin|laba|fee|komisi)\b/u', $lower);

        if (! $isSaleVerb && ! $hasProfitWord) {
            return null;
        }

        $w1 = $sourceWallet;
        $w2 = $destWallet;
        if ($w1 !== null && $w2 === null && $serverWallet && $w1->id !== $serverWallet->id && $hasProfitWord) {
            $w2 = $serverWallet;
        }

        if ($w1 === null || $w2 === null || $w1->id === $w2->id) {
            return null;
        }

        $costAmount = 0;
        $sellAmount = 0;

        if (preg_match('/\b(?:untung|admin|laba|fee|komisi)\s*(\d+(?:[.,]\d+)?)\s*(jt|juta|rb|ribu|k)?\b/u', $lower, $feeMatch)) {
            $fee = $this->parseAmountToken($feeMatch[1], $feeMatch[2] ?? '');
            $withoutFee = trim((string) preg_replace('/\b(?:untung|admin|laba|fee|komisi)\s*\d+(?:[.,]\d+)?\s*(?:jt|juta|rb|ribu|k)?\b/u', '', $lower, 1));
            $principal = $this->extractSingleAmount($withoutFee);

            if ($principal > 0 && $fee >= 0) {
                $costAmount = $principal;
                $sellAmount = $principal + $fee;
            }
        } elseif ($isSaleVerb && preg_match_all('/(\d+(?:[.,]\d+)?)\s*(jt|juta|rb|ribu|k)?\b/u', $lower, $allNums, PREG_SET_ORDER) && count($allNums) >= 2) {
            $nums = array_values(array_filter(array_map(
                fn ($m) => $this->parseAmountToken($m[1], $m[2] ?? ''),
                $allNums
            ), fn ($v) => $v >= 500));

            if (count($nums) >= 2 && $nums[1] >= $nums[0]) {
                $costAmount = $nums[0];
                $sellAmount = $nums[1];
            }
        }

        if ($costAmount <= 0 || $sellAmount <= 0) {
            return null;
        }

        // Resolve receiving wallet: prefer whichever wallet immediately follows "masuk ke / masuk / bayar ke / ke"
        $receiveWallet = $w2;
        $costWallet = $w1;
        if (preg_match('/\b(?:masuk(?:\s+ke)?|bayar(?:\s+(?:ke|pakai))?|terima(?:\s+di)?|ke)\s+([a-z0-9]+)/u', $lower, $dirMatch)) {
            $dirWord = $dirMatch[1];
            $matchesW1 = $this->walletMatchesTerm($w1, $dirWord);
            $matchesW2 = $this->walletMatchesTerm($w2, $dirWord);
            if ($matchesW1 && ! $matchesW2) {
                $receiveWallet = $w1;
                $costWallet = $w2;
            } elseif ($matchesW2 && ! $matchesW1) {
                $receiveWallet = $w2;
                $costWallet = $w1;
            }
        }

        $matchedCat = $this->matchCategory($lower, $categories->where('scope', 'konter')->whereIn('type', ['sale', 'income']))
            ?? $categories->firstWhere('type', 'sale');

        $prefix = str_contains($lower, 'tarik') ? 'Tarik Tunai' : 'Jual';

        return [
            'scope' => 'konter',
            'type' => 'sale',
            'title' => "{$prefix} {$costWallet->name} → {$receiveWallet->name}",
            'amount' => $sellAmount,
            'cost_amount' => $costAmount,
            'wallet_id' => $receiveWallet->id,
            'target_wallet_id' => $costWallet->id,
            'category_id' => $matchedCat?->id,
        ];
    }

    private function walletMatchesTerm(Wallet $wallet, string $term): bool
    {
        $needle = trim(mb_strtolower($term));
        if ($needle === '') {
            return false;
        }

        if (mb_strtolower($wallet->name) === $needle) {
            return true;
        }

        foreach ($wallet->aliases ?? [] as $alias) {
            if (mb_strtolower(trim((string) $alias)) === $needle) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function formatPreviewReply(array $payload, string $walletName, string $catName, string $source): string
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

        return implode("\n", $lines);
    }
}
