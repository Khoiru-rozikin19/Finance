<?php

namespace App\Http\Controllers;

use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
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

        $periodTx = $periodQuery->with('debt')->get();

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

        // 4-week cashflow for current month from DB
        $monthTx = $user->transactions()
            ->where('transacted_at', '>=', $monthStart)
            ->when($scope !== 'all', fn ($q) => $q->where('scope', $scope))
            ->get();

        $cashflow = [];
        for ($w = 1; $w <= 4; $w++) {
            $dayMin = ($w - 1) * 7 + 1;
            $dayMax = $w === 4 ? 31 : $w * 7;

            $weekItems = $monthTx->filter(function (Transaction $t) use ($dayMin, $dayMax) {
                $day = $t->transacted_at->day;

                return $day >= $dayMin && $day <= $dayMax;
            });

            $cashflow[] = [
                'label' => "Minggu {$w}",
                'income' => (int) $weekItems->whereIn('type', ['income', 'sale'])->sum('amount'),
                'expense' => (int) $weekItems->where('type', 'expense')->sum('amount'),
            ];
        }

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
}
