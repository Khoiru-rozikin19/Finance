<?php

namespace App\Http\Controllers;

use App\Models\Debt;
use App\Models\Wallet;
use App\Services\DebtService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;

class DebtController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $filters = [
            'tab' => (string) $request->query('tab', 'open'),
            'type' => (string) $request->query('type', 'all'),
            'q' => trim((string) $request->query('q', '')),
        ];

        $query = Debt::query()
            ->where('user_id', $user->id)
            ->with(['transaction', 'wallet', 'payments.wallet']);

        if ($filters['tab'] === 'open') {
            $query->whereIn('status', ['unpaid', 'partial'])->where('remaining_amount', '>', 0);
        } elseif ($filters['tab'] === 'paid') {
            $query->where('status', 'paid');
        }

        if (in_array($filters['type'], ['receivable', 'payable'], true)) {
            $query->where('type', $filters['type']);
        }

        if ($filters['q'] !== '') {
            $term = '%'.$filters['q'].'%';
            $query->where(function (Builder $q) use ($term): void {
                $q->where('debtor_name', 'like', $term)
                    ->orWhere('notes', 'like', $term);
            });
        }

        $debts = $query
            ->orderByRaw("CASE WHEN status = 'paid' THEN 1 ELSE 0 END")
            ->orderByDesc('created_at')
            ->paginate(20)
            ->withQueryString();

        $allOpen = Debt::where('user_id', $user->id)
            ->whereIn('status', ['unpaid', 'partial'])
            ->where('remaining_amount', '>', 0)
            ->get();

        $groupedDebtors = $allOpen->where('type', 'receivable')
            ->groupBy('normalized_name')
            ->map(fn ($items) => [
                'name' => $items->first()->debtor_name,
                'count' => $items->count(),
                'remaining' => (int) $items->sum('remaining_amount'),
            ])
            ->sortByDesc('remaining')
            ->values();

        $wallets = $user->wallets()->where('is_active', true)->get();

        return view('debts.index', [
            'user' => $user,
            'filters' => $filters,
            'debts' => $debts,
            'groupedDebtors' => $groupedDebtors,
            'wallets' => $wallets,
            'summary' => [
                'open_receivable' => (int) $allOpen->where('type', 'receivable')->sum('remaining_amount'),
                'open_payable' => (int) $allOpen->where('type', 'payable')->sum('remaining_amount'),
                'open_people_count' => $groupedDebtors->count(),
                'paid_total' => (int) Debt::where('user_id', $user->id)->sum('paid_amount'),
            ],
        ]);
    }

    public function store(Request $request, DebtService $debtService): RedirectResponse
    {
        $userId = $request->user()->id;
        $validated = $request->validate([
            'type' => ['required', Rule::in(['receivable', 'payable'])],
            'debtor_name' => ['required', 'string', 'max:120'],
            'total_amount' => ['required', 'integer', 'min:1'],
            'wallet_id' => ['nullable', Rule::exists('wallets', 'id')->where('user_id', $userId)],
            'due_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [
            'debtor_name.required' => 'Nama orang wajib diisi.',
            'total_amount.min' => 'Nominal minimal Rp 1.',
        ]);

        try {
            $debt = $debtService->createStandaloneDebt($request->user(), $validated);
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->withInput()->withErrors(['debtor_name' => $e->getMessage()]);
        }

        $walletInfo = $debt->wallet_impact && $debt->wallet ? " (saldo {$debt->wallet->name} disesuaikan)" : '';

        return redirect()
            ->route('debts.index')
            ->with('status_debt', "Catatan {$debt->debtor_name} sebesar Rp ".number_format($debt->total_amount, 0, ',', '.')." berhasil disimpan{$walletInfo}.");
    }

    public function pay(Request $request, Debt $debt, DebtService $debtService): RedirectResponse
    {
        $userId = $request->user()->id;
        if ($debt->user_id !== $userId) {
            abort(403);
        }

        $validated = $request->validate([
            'amount' => ['required', 'integer', 'min:1', 'max:'.max(1, (int) $debt->remaining_amount)],
            'wallet_id' => ['nullable', Rule::exists('wallets', 'id')->where('user_id', $userId)],
            'notes' => ['nullable', 'string', 'max:255'],
        ], [
            'amount.max' => 'Nominal cicilan tidak boleh melebihi sisa tagihan Rp '.number_format($debt->remaining_amount, 0, ',', '.').'.',
        ]);

        $wallet = ! empty($validated['wallet_id'])
            ? Wallet::where('user_id', $userId)->findOrFail((int) $validated['wallet_id'])
            : null;

        try {
            $updated = $debtService->recordPaymentForDebt(
                user: $request->user(),
                debt: $debt,
                amount: (int) $validated['amount'],
                wallet: $wallet,
                notes: $validated['notes'] ?? null,
            );
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->withErrors(['amount' => $e->getMessage()]);
        }

        $walletText = $wallet ? " (saldo {$wallet->name} diperbarui)" : '';
        $statusText = $updated->isPaid()
            ? "Tagihan {$updated->debtor_name} telah LUNAS{$walletText}."
            : "Cicilan {$updated->debtor_name} Rp ".number_format((int) $validated['amount'], 0, ',', '.')." tercatat{$walletText}. Sisa: Rp ".number_format($updated->remaining_amount, 0, ',', '.').'.';

        return redirect()->back()->with('status_debt', $statusText);
    }

    public function destroy(Request $request, Debt $debt, DebtService $debtService): RedirectResponse
    {
        if ($debt->user_id !== $request->user()->id) {
            abort(403);
        }

        if ($debt->transaction_id !== null && ! $debt->isPaid()) {
            return redirect()->back()->withErrors([
                'debt' => 'Piutang ini terhubung dengan transaksi penjualan konter. Edit atau hapus lewat menu Riwayat Transaksi supaya saldo server tetap konsisten.',
            ]);
        }

        $name = $debt->debtor_name;
        $debtService->deleteStandaloneDebt($request->user(), $debt);

        return redirect()->back()->with('status_debt', "Catatan hutang \"{$name}\" telah dihapus dan saldo dompet (bila terkait) dikembalikan.");
    }
}
