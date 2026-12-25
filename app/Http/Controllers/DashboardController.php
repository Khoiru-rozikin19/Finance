<?php

namespace App\Http\Controllers;

use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();

        $scope = $request->query('scope', $user->default_scope ?: 'all');
        if (! in_array($scope, ['all', 'pribadi', 'konter'], true)) {
            $scope = 'all';
        }

        $period = $request->query('period', 'month');
        if (! in_array($period, ['month', 'week', 'today'], true)) {
            $period = 'month';
        }

        $now = CarbonImmutable::now();
        [$startAt, $periodLabel] = match ($period) {
            'today' => [$now->startOfDay(), 'Hari Ini ('.$now->translatedFormat('d M Y').')'],
            'week' => [$now->subDays(6)->startOfDay(), '7 Hari Terakhir'],
            default => [$now->startOfMonth(), $now->translatedFormat('F Y')],
        };

        $wallets = $user->wallets()
            ->where('is_active', true)
            ->with(['transactions' => fn ($q) => $q->latest('transacted_at')->limit(1)])
            ->get();

        $totalBalance = (int) $wallets->sum('balance');
        $serverBalance = (int) $wallets->where('is_server_balance', true)->sum('balance');
        $openReceivables = $user->debts()
            ->where('type', 'receivable')
            ->whereIn('status', ['unpaid', 'partial']);
        $openReceivable = (int) (clone $openReceivables)->sum('remaining_amount');
        $openReceivableCount = (clone $openReceivables)->count();

        $openPayables = $user->debts()
            ->where('type', 'payable')
            ->whereIn('status', ['unpaid', 'partial']);
        $openPayable = (int) (clone $openPayables)->sum('remaining_amount');
        $openPayableCount = (clone $openPayables)->count();

        $openDebts = $user->debts()
            ->whereIn('status', ['unpaid', 'partial'])
            ->where('remaining_amount', '>', 0)
            ->orderByRaw("CASE WHEN type = 'receivable' THEN 0 ELSE 1 END")
            ->orderByDesc('remaining_amount')
            ->limit(5)
            ->get();

        $activeReminders = $user->orderReminders()
            ->where('status', 'pending')
            ->orderBy('scheduled_at')
            ->limit(5)
            ->get();

        $periodQuery = $user->transactions()
            ->where('transacted_at', '>=', $startAt);

        if ($scope !== 'all') {
            $periodQuery->where('scope', $scope);
        }

        $periodTx = $periodQuery->with(['debt', 'wallet', 'category'])->get();

        $incomePeriod = (int) $periodTx->whereIn('type', ['income', 'sale'])->sum('amount');
        $modalPeriod = (int) $periodTx->where('type', 'sale')->sum('cost_amount');
        $expensePeriod = (int) $periodTx->where('type', 'expense')->sum('amount');
        $saleGrossProfit = (int) $periodTx->where('type', 'sale')->sum(fn (Transaction $t) => $t->realizedProfitAmount());
        $salePendingDebtProfit = (int) $periodTx->where('type', 'sale')->sum(fn (Transaction $t) => $t->pendingDebtProfitAmount());
        $konterIncome = (int) $periodTx->where('scope', 'konter')->where('type', 'income')->sum('amount');
        $konterExpense = (int) $periodTx->where('scope', 'konter')->where('type', 'expense')->sum('amount');
        $konterNetProfit = $saleGrossProfit + $konterIncome - $konterExpense;
        $waTxCount = $periodTx->filter(fn (Transaction $t) => $t->isFromWhatsapp())->count();
        $receivablePaidPeriod = (int) $user->debtPayments()
            ->where('paid_at', '>=', $startAt)
            ->whereHas('debt', fn ($q) => $q->where('type', 'receivable'))
            ->sum('amount');

        // Monthly budgets (current month) with spent computed from DB transactions
        $monthKey = $now->format('Y-m');
        $monthStart = $now->startOfMonth();
        $spentByCategory = $user->transactions()
            ->where('type', 'expense')
            ->where('transacted_at', '>=', $monthStart)
            ->selectRaw('category_id, COALESCE(SUM(amount), 0) as total_spent, COUNT(*) as tx_count')
            ->groupBy('category_id')
            ->get()
            ->keyBy('category_id');

        $budgets = $user->budgets()
            ->with('category')
            ->where('month', $monthKey)
            ->get()
            ->filter(fn ($b) => $b->category !== null)
            ->when($scope !== 'all', fn ($c) => $c->filter(fn ($b) => $b->category->scope === $scope))
            ->map(function ($b) use ($spentByCategory) {
                $stat = $spentByCategory->get($b->category_id);
                $spent = (int) ($stat->total_spent ?? 0);
                $limit = max(1, (int) $b->limit_amount);
                $pct = (int) min(100, round(($spent / $limit) * 100));

                return [
                    'category' => $b->category->name,
                    'scope' => $b->category->scope,
                    'spent' => $spent,
                    'limit' => (int) $b->limit_amount,
                    'count' => (int) ($stat->tx_count ?? 0),
                    'pct' => $pct,
                ];
            })
            ->values();

        // 4-week cashflow (Masuk Riil, Keluar Modal+Biaya, Laba Bersih, Hutang/Kasbon) for current month
        $monthTx = $user->transactions()
            ->where('transacted_at', '>=', $monthStart)
            ->when($scope !== 'all', fn ($q) => $q->where('scope', $scope))
            ->with(['debt', 'debtPayments', 'wallet', 'targetWallet', 'category', 'payments.wallet'])
            ->get();

        $monthReceivablePayments = $scope === 'pribadi'
            ? collect()
            : $user->debtPayments()
                ->where('paid_at', '>=', $monthStart)
                ->whereNotNull('wallet_id')
                ->whereHas('debt', fn ($q) => $q->where('type', 'receivable'))
                ->with(['debt.transaction', 'wallet'])
                ->get()
                ->filter(function ($dp) use ($scope): bool {
                    if ($scope === 'all') {
                        return true;
                    }
                    $txScope = $dp->debt?->transaction?->scope;

                    return $txScope === null || $txScope === $scope;
                });

        $monthReceivableDebts = $scope === 'pribadi'
            ? collect()
            : $user->debts()
                ->where('type', 'receivable')
                ->where(function ($q) use ($monthStart): void {
                    $q->where('created_at', '>=', $monthStart)
                        ->orWhereHas('transaction', fn ($tq) => $tq->where('transacted_at', '>=', $monthStart));
                })
                ->with('transaction')
                ->get()
                ->filter(function ($d) use ($scope, $monthStart): bool {
                    $effectiveAt = $d->transaction?->transacted_at ?? $d->created_at;
                    if (! $effectiveAt || $effectiveAt->lt($monthStart)) {
                        return false;
                    }
                    if ($scope === 'all') {
                        return true;
                    }

                    return $d->transaction === null || $d->transaction->scope === $scope;
                });

        $cashflow = [];
        for ($w = 1; $w <= 4; $w++) {
            $dayMin = ($w - 1) * 7 + 1;
            $dayMax = $w === 4 ? 31 : $w * 7;

            $weekItems = $monthTx->filter(function (Transaction $t) use ($dayMin, $dayMax): bool {
                $day = $t->transacted_at->day;

                return $day >= $dayMin && $day <= $dayMax;
            });

            $weekReceivablePaid = (int) $monthReceivablePayments->filter(function ($dp) use ($dayMin, $dayMax): bool {
                $day = ($dp->paid_at ?? $dp->created_at)->day;

                return $day >= $dayMin && $day <= $dayMax;
            })->sum('amount');

            $weekDebts = $monthReceivableDebts->filter(function ($d) use ($dayMin, $dayMax): bool {
                $day = ($d->transaction?->transacted_at ?? $d->created_at)->day;

                return $day >= $dayMin && $day <= $dayMax;
            });

            $directIncome = (int) $weekItems->where('type', 'income')->sum('amount');
            $directSaleCash = (int) $weekItems->where('type', 'sale')->sum(function (Transaction $t): int {
                $titipanPaid = (int) $t->debtPayments->sum('amount');

                return max(0, $t->amount - $t->debt_amount - $titipanPaid);
            });
            $weekIncome = $directIncome + $directSaleCash + $weekReceivablePaid;

            $weekModal = (int) $weekItems->where('type', 'sale')->sum('cost_amount');
            $weekOpExpense = (int) $weekItems->where('type', 'expense')->sum('amount');
            $weekExpense = $weekModal + $weekOpExpense;

            if ($scope === 'pribadi') {
                $weekProfit = $weekIncome - $weekExpense;
                $weekPendingProfit = 0;
            } else {
                $saleProfit = (int) $weekItems->where('type', 'sale')->sum(fn (Transaction $t) => $t->realizedProfitAmount());
                $konterIn = (int) $weekItems->where('scope', 'konter')->where('type', 'income')->sum('amount');
                $konterOut = (int) $weekItems->where('scope', 'konter')->where('type', 'expense')->sum('amount');
                $weekProfit = $saleProfit + $konterIn - $konterOut;
                $weekPendingProfit = (int) $weekItems->where('type', 'sale')->sum(fn (Transaction $t) => $t->pendingDebtProfitAmount());
            }

            $cashflow[] = [
                'label' => "Minggu {$w}",
                'range' => $w === 4 ? 'Tgl 22–akhir' : "Tgl {$dayMin}–{$dayMax}",
                'income' => $weekIncome,
                'expense' => $weekExpense,
                'modal' => $weekModal,
                'op_expense' => $weekOpExpense,
                'receivable_paid' => $weekReceivablePaid,
                'profit' => $weekProfit,
                'pending_profit' => $weekPendingProfit,
                'debt' => (int) $weekDebts->sum('total_amount'),
                'debt_remaining' => (int) $weekDebts->sum('remaining_amount'),
            ];
        }

        // Breakdown lists for the 4 cashflow summary info popups
        $inBreakdown = collect();
        $outBreakdown = collect();
        $debtBreakdown = collect();

        foreach ($monthTx as $t) {
            $ts = $t->transacted_at?->getTimestamp() ?? 0;
            $timeStr = $t->transacted_at?->format('d M Y, H:i') ?? '-';

            if ($t->type === 'income' && $t->amount > 0) {
                $inBreakdown->push([
                    'ts' => $ts,
                    'title' => $t->title ?: ($t->category?->name ?? 'Pemasukan'),
                    'badge' => $t->scope === 'konter' ? 'Jasa Konter' : 'Pemasukan',
                    'tone' => 'emerald',
                    'meta' => $timeStr.($t->wallet ? ' → '.$t->wallet->name : ''),
                    'amount' => $t->amount,
                    'signed' => false,
                ]);
            } elseif ($t->type === 'sale') {
                $titipanPaid = (int) $t->debtPayments->sum('amount');
                $cashReceived = max(0, $t->amount - $t->debt_amount - $titipanPaid);
                if ($cashReceived > 0) {
                    $destWalletNames = $t->payments->isNotEmpty()
                        ? $t->payments->map(fn ($p) => $p->wallet?->name)->filter()->implode(' + ')
                        : ($t->wallet?->name ?? 'Kas');
                    $inBreakdown->push([
                        'ts' => $ts,
                        'title' => $t->title,
                        'badge' => $t->debt_amount > 0 ? 'DP Penjualan' : 'Penjualan',
                        'tone' => 'emerald',
                        'meta' => $timeStr.' → '.$destWalletNames,
                        'amount' => $cashReceived,
                        'signed' => false,
                    ]);
                }
                if ($t->cost_amount > 0) {
                    $outBreakdown->push([
                        'ts' => $ts,
                        'title' => $t->title,
                        'badge' => 'Modal Jual',
                        'tone' => 'amber',
                        'meta' => $timeStr.($t->targetWallet ? ' · Potong '.$t->targetWallet->name : ''),
                        'amount' => $t->cost_amount,
                        'signed' => false,
                    ]);
                }
            } elseif ($t->type === 'expense' && $t->amount > 0) {
                $outBreakdown->push([
                    'ts' => $ts,
                    'title' => $t->title ?: ($t->category?->name ?? 'Pengeluaran'),
                    'badge' => $t->scope === 'konter' ? 'Biaya Konter' : 'Pengeluaran',
                    'tone' => 'rose',
                    'meta' => $timeStr.($t->wallet ? ' · '.$t->wallet->name : ''),
                    'amount' => $t->amount,
                    'signed' => false,
                ]);
            }
        }

        foreach ($monthReceivablePayments as $dp) {
            $paidAt = $dp->paid_at ?? $dp->created_at;
            $debtorName = $dp->debt?->debtor_name ?? 'Pelanggan';
            $inBreakdown->push([
                'ts' => $paidAt?->getTimestamp() ?? 0,
                'title' => 'Pelunasan hutang '.$debtorName,
                'badge' => 'Pelunasan Piutang',
                'tone' => 'blue',
                'meta' => ($paidAt?->format('d M Y, H:i') ?? '-').($dp->wallet ? ' → '.$dp->wallet->name : ''),
                'amount' => (int) $dp->amount,
                'signed' => false,
            ]);
        }

        foreach ($monthReceivableDebts as $d) {
            $effectiveAt = $d->transaction?->transacted_at ?? $d->created_at;
            $desc = $d->transaction?->title ?: ($d->notes ?: 'Kasbon / Pinjaman');
            $badge = $d->remaining_amount <= 0
                ? 'Sudah Lunas'
                : ($d->paid_amount > 0
                    ? 'Cicilan · Sisa Rp '.number_format($d->remaining_amount, 0, ',', '.')
                    : 'Belum Lunas');
            $tone = $d->remaining_amount <= 0 ? 'emerald' : 'amber';

            $debtBreakdown->push([
                'ts' => $effectiveAt?->getTimestamp() ?? 0,
                'title' => ($d->debtor_name ?: 'Pelanggan').' — '.$desc,
                'badge' => $badge,
                'tone' => $tone,
                'meta' => $effectiveAt?->format('d M Y, H:i') ?? '-',
                'amount' => (int) $d->total_amount,
                'signed' => false,
            ]);
        }

        $cashflowBreakdowns = [
            'income' => $inBreakdown->sortByDesc('ts')->values()->all(),
            'expense' => $outBreakdown->sortByDesc('ts')->values()->all(),
            'profit' => $this->buildProfitBreakdown($monthTx, $scope),
            'konter_period_profit' => $scope === 'konter'
                ? $this->buildProfitBreakdown($periodTx, 'konter')
                : [],
            'debt' => $debtBreakdown->sortByDesc('ts')->values()->all(),
        ];

        // Latest WA Logs & Actionable Notifications (for the header bell dialog)
        $waLogs = $user->waLogs()
            ->with('transaction.category')
            ->latest()
            ->limit(4)
            ->get();

        $waSetting = $user->whatsappSetting;
        $activeAiProfile = $user->aiProfiles()->where('is_active', true)->orderByDesc('is_default')->first();
        $categories = $user->categories()->get();
        $defaultServerWalletId = $waSetting?->default_server_wallet_id
            ?? $wallets->firstWhere('is_server_balance', true)?->id;

        $notifications = collect();
        foreach ($budgets as $b) {
            if ($b['pct'] >= 80) {
                $notifications->push([
                    'level' => $b['pct'] >= 100 ? 'danger' : 'warning',
                    'title' => "Anggaran {$b['category']} sudah {$b['pct']}%",
                    'detail' => 'Rp '.number_format($b['spent'], 0, ',', '.').' dari Rp '.number_format($b['limit'], 0, ',', '.'),
                ]);
            }
        }
        foreach ($user->waLogs()->where('status', 'failed')->latest()->limit(3)->get() as $failedLog) {
            $notifications->push([
                'level' => 'danger',
                'title' => 'Pesan WA gagal dicatat otomatis',
                'detail' => '"'.$failedLog->raw_message.'" — '.($failedLog->error_message ?? 'Format tidak dikenali'),
            ]);
        }
        if (! $waSetting || $waSetting->connection_status !== 'connected') {
            $notifications->push([
                'level' => 'info',
                'title' => 'Bot WhatsApp belum terhubung',
                'detail' => 'Scan QR Code di menu Bot WhatsApp & AI untuk mengaktifkan pencatatan otomatis.',
            ]);
        }

        return view('dashboard', [
            'user' => $user,
            'scope' => $scope,
            'period' => $period,
            'periodLabel' => $periodLabel,
            'wallets' => $wallets,
            'budgets' => $budgets,
            'cashflow' => $cashflow,
            'cashflowBreakdowns' => $cashflowBreakdowns,
            'openDebts' => $openDebts,
            'activeReminders' => $activeReminders,
            'waLogs' => $waLogs,
            'waSetting' => $waSetting,
            'activeAiProfile' => $activeAiProfile,
            'categories' => $categories,
            'defaultServerWalletId' => $defaultServerWalletId,
            'notifications' => $notifications,
            'summary' => [
                'total_balance' => $totalBalance,
                'server_balance' => $serverBalance,
                'open_receivable' => $openReceivable,
                'open_receivable_count' => $openReceivableCount,
                'open_payable' => $openPayable,
                'open_payable_count' => $openPayableCount,
                'income_period' => $incomePeriod,
                'modal_period' => $modalPeriod,
                'expense_period' => $expensePeriod,
                'konter_net_profit' => $konterNetProfit,
                'konter_income' => $konterIncome,
                'sale_gross_profit' => $saleGrossProfit,
                'sale_pending_debt_profit' => $salePendingDebtProfit,
                'receivable_paid_period' => $receivablePaidPeriod,
                'wa_tx_count' => $waTxCount,
                'tx_count_period' => $periodTx->count(),
            ],
        ]);
    }

    /**
     * Build sorted profit / net-cash breakdown items for detail popups.
     *
     * @param  Collection<int, Transaction>  $txs
     * @return list<array<string, mixed>>
     */
    private function buildProfitBreakdown(Collection $txs, string $scope): array
    {
        $items = collect();

        foreach ($txs as $t) {
            $ts = $t->transacted_at?->getTimestamp() ?? 0;
            $timeStr = $t->transacted_at?->format('d M Y, H:i') ?? '-';

            if ($t->type === 'income' && $t->amount > 0 && ($scope === 'pribadi' || $t->scope === 'konter')) {
                $items->push([
                    'ts' => $ts,
                    'title' => $t->title ?: ($t->category?->name ?? 'Pemasukan'),
                    'badge' => $scope === 'pribadi' ? 'Pemasukan' : 'Jasa Non-Modal',
                    'tone' => 'emerald',
                    'meta' => $timeStr.($t->wallet ? ' · '.$t->wallet->name : ''),
                    'amount' => $t->amount,
                    'signed' => true,
                ]);
            } elseif ($t->type === 'sale' && $scope !== 'pribadi') {
                $realized = $t->realizedProfitAmount();
                if ($realized !== 0) {
                    $items->push([
                        'ts' => $ts,
                        'title' => $t->title,
                        'badge' => 'Laba Penjualan',
                        'tone' => $realized >= 0 ? 'blue' : 'rose',
                        'meta' => $timeStr.' · Jual Rp '.number_format($t->amount, 0, ',', '.').' − Modal Rp '.number_format($t->cost_amount, 0, ',', '.'),
                        'amount' => $realized,
                        'signed' => true,
                    ]);
                }
            } elseif ($t->type === 'expense' && $t->amount > 0 && ($scope === 'pribadi' || $t->scope === 'konter')) {
                $items->push([
                    'ts' => $ts,
                    'title' => $t->title ?: ($t->category?->name ?? 'Pengeluaran'),
                    'badge' => $t->scope === 'konter' ? 'Biaya Konter' : 'Pengeluaran',
                    'tone' => 'rose',
                    'meta' => $timeStr.($t->wallet ? ' · '.$t->wallet->name : ''),
                    'amount' => -$t->amount,
                    'signed' => true,
                ]);
            }
        }

        return $items->sortByDesc('ts')->values()->all();
    }
}
