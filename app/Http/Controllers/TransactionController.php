<?php

namespace App\Http\Controllers;

use App\Models\Transaction;
use App\Services\LedgerService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TransactionController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();

        $filters = [
            'scope' => (string) $request->query('scope', 'all'),
            'type' => (string) $request->query('type', 'all'),
            'wallet_id' => (string) $request->query('wallet_id', ''),
            'source' => (string) $request->query('source', 'all'),
            'month' => (string) $request->query('month', ''),
            'q' => trim((string) $request->query('q', '')),
        ];

        $query = $this->buildFilteredQuery($user->id, $filters);

        $summaryRows = (clone $query)->with('debt')->get(['id', 'type', 'amount', 'cost_amount', 'debt_amount']);
        $totalIn = (int) $summaryRows->whereIn('type', ['income', 'sale'])->sum('amount');
        $totalModal = (int) $summaryRows->where('type', 'sale')->sum('cost_amount');
        $totalOut = (int) $summaryRows->where('type', 'expense')->sum('amount');
        $totalProfit = (int) $summaryRows->where('type', 'sale')->sum(fn (Transaction $t) => $t->realizedProfitAmount());
        $pendingProfit = (int) $summaryRows->where('type', 'sale')->sum(fn (Transaction $t) => $t->pendingDebtProfitAmount());

        $transactions = $query
            ->with(['wallet', 'targetWallet', 'category', 'payments.wallet', 'debt', 'debtPayments'])
            ->latest('transacted_at')
            ->latest('id')
            ->paginate(15)
            ->withQueryString();

        $wallets = $user->wallets()->where('is_active', true)->get();
        $categories = $user->categories()->get();
        $defaultServerWalletId = $user->whatsappSetting?->default_server_wallet_id
            ?? $wallets->firstWhere('is_server_balance', true)?->id;

        return view('transactions.index', [
            'user' => $user,
            'filters' => $filters,
            'transactions' => $transactions,
            'wallets' => $wallets,
            'categories' => $categories,
            'defaultServerWalletId' => $defaultServerWalletId,
            'summary' => [
                'count' => $summaryRows->count(),
                'in' => $totalIn,
                'modal' => $totalModal,
                'out' => $totalOut,
                'profit' => $totalProfit,
                'pending_profit' => $pendingProfit,
            ],
        ]);
    }

    public function store(Request $request, LedgerService $ledger): RedirectResponse
    {
        try {
            $validated = $this->validateTransactionPayload($request);
            $tx = $ledger->recordTransaction($request->user(), $validated);
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->withInput()->withErrors(['target_wallet_id' => $e->getMessage()]);
        }

        return redirect()
            ->back()
            ->with('status_tx', "Transaksi \"{$tx->title}\" berhasil dicatat dan saldo dompet telah diperbarui.");
    }

    public function update(Request $request, Transaction $transaction, LedgerService $ledger): RedirectResponse
    {
        if ($transaction->user_id !== $request->user()->id) {
            abort(403);
        }

        try {
            $validated = $this->validateTransactionPayload($request);
            $tx = $ledger->updateTransaction($request->user(), $transaction, $validated);
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->withInput()->withErrors(['target_wallet_id' => $e->getMessage()]);
        }

        return redirect()
            ->route('transactions.index')
            ->with('status_tx', "Transaksi \"{$tx->title}\" diperbarui dan saldo dompet disesuaikan ulang.");
    }

    public function destroy(Request $request, Transaction $transaction, LedgerService $ledger): RedirectResponse
    {
        if ($transaction->user_id !== $request->user()->id) {
            abort(403);
        }

        $title = $transaction->title;
        $ledger->deleteTransaction($request->user(), $transaction);

        return redirect()
            ->back()
            ->with('status_tx', "Transaksi \"{$title}\" dihapus dan saldo dompet dikembalikan.");
    }

    public function exportCsv(Request $request): StreamedResponse
    {
        $user = $request->user();
        $filters = [
            'scope' => (string) $request->query('scope', 'all'),
            'type' => (string) $request->query('type', 'all'),
            'wallet_id' => (string) $request->query('wallet_id', ''),
            'source' => (string) $request->query('source', 'all'),
            'month' => (string) $request->query('month', ''),
            'q' => trim((string) $request->query('q', '')),
        ];

        $rows = $this->buildFilteredQuery($user->id, $filters)
            ->with(['wallet', 'targetWallet', 'category'])
            ->latest('transacted_at')
            ->get();

        $filename = 'finbot-transaksi-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'wb');
            if ($out === false) {
                return;
            }
            // UTF-8 BOM for Microsoft Excel compatibility
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [
                'Tanggal',
                'Ruang',
                'Jenis',
                'Keterangan',
                'Kategori',
                'Dompet Utama',
                'Dompet Tujuan / Server',
                'Nominal / Harga Jual',
                'Harga Modal',
                'Laba Kotor',
                'Sumber',
                'Chat Mentah',
                'Catatan',
            ]);

            foreach ($rows as $tx) {
                fputcsv($out, [
                    $tx->transacted_at->format('Y-m-d H:i'),
                    $tx->scope,
                    $tx->type,
                    $tx->title,
                    $tx->category?->name ?? '-',
                    $tx->wallet?->name ?? '-',
                    $tx->targetWallet?->name ?? '-',
                    $tx->amount,
                    $tx->cost_amount,
                    $tx->profitAmount(),
                    $tx->sourceLabel(),
                    $tx->raw_message ?? '',
                    $tx->notes ?? '',
                ]);
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateTransactionPayload(Request $request): array
    {
        $userId = $request->user()->id;

        $validated = $request->validate([
            'scope' => ['required', Rule::in(['pribadi', 'konter'])],
            'type' => ['required', Rule::in(['income', 'expense', 'transfer', 'sale'])],
            'wallet_id' => ['nullable', Rule::exists('wallets', 'id')->where('user_id', $userId)],
            'split_wallet_id' => ['nullable', Rule::exists('wallets', 'id')->where('user_id', $userId)],
            'split_amount' => ['nullable', 'integer', 'min:0'],
            'target_wallet_id' => [
                'nullable',
                Rule::requiredIf(fn () => $request->input('type') === 'transfer'),
                Rule::exists('wallets', 'id')->where('user_id', $userId),
            ],
            'category_id' => ['nullable', Rule::exists('categories', 'id')->where('user_id', $userId)],
            'product_id' => ['nullable', Rule::exists('products', 'id')->where('user_id', $userId)],
            'title' => ['required', 'string', 'max:180'],
            'amount' => ['required', 'integer', 'min:1'],
            'cost_amount' => ['nullable', 'integer'],
            'debt_amount' => ['nullable', 'integer', 'min:0'],
            'debtor_name' => ['nullable', 'string', 'max:120'],
            'transacted_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [
            'title.required' => 'Keterangan transaksi wajib diisi.',
            'amount.required' => 'Nominal wajib diisi.',
            'amount.min' => 'Nominal minimal Rp 1.',
            'target_wallet_id.required' => 'Dompet tujuan transfer wajib dipilih.',
        ]);

        $amount = (int) $validated['amount'];
        $debtAmount = (int) ($validated['debt_amount'] ?? 0);
        $cashExpected = $amount - $debtAmount;
        $splitWalletId = ! empty($validated['split_wallet_id']) ? (int) $validated['split_wallet_id'] : null;
        $splitAmount = (int) ($validated['split_amount'] ?? 0);

        if ($splitWalletId && $splitAmount > 0 && ! empty($validated['wallet_id'])) {
            $firstAmount = $cashExpected - $splitAmount;
            if ($firstAmount < 0) {
                throw new InvalidArgumentException('Nominal split dompet kedua melebihi jumlah yang dibayar pelanggan.');
            }
            $payments = [];
            if ($firstAmount > 0) {
                $payments[] = ['wallet_id' => (int) $validated['wallet_id'], 'amount' => $firstAmount];
            }
            $payments[] = ['wallet_id' => $splitWalletId, 'amount' => $splitAmount];
            $validated['payments'] = $payments;
        }

        return $validated;
    }

    /**
     * @param  array<string, string>  $filters
     */
    private function buildFilteredQuery(int $userId, array $filters): Builder
    {
        $query = Transaction::query()->where('user_id', $userId);

        if (in_array($filters['scope'], ['pribadi', 'konter'], true)) {
            $query->where('scope', $filters['scope']);
        }

        if (in_array($filters['type'], ['income', 'expense', 'transfer', 'sale', 'adjustment', 'debt_payment'], true)) {
            $query->where('type', $filters['type']);
        }

        if ($filters['wallet_id'] !== '' && ctype_digit($filters['wallet_id'])) {
            $wId = (int) $filters['wallet_id'];
            $query->where(function (Builder $q) use ($wId): void {
                $q->where('wallet_id', $wId)->orWhere('target_wallet_id', $wId);
            });
        }

        if ($filters['source'] === 'wa') {
            $query->where('source', 'like', 'wa_%');
        } elseif ($filters['source'] === 'web') {
            $query->where('source', 'web');
        }

        if ($filters['month'] !== '' && preg_match('/^\d{4}-\d{2}$/', $filters['month'])) {
            $start = CarbonImmutable::createFromFormat('Y-m', $filters['month'])->startOfMonth();
            $query->whereBetween('transacted_at', [$start, $start->endOfMonth()]);
        }

        if ($filters['q'] !== '') {
            $term = '%'.$filters['q'].'%';
            $query->where(function (Builder $q) use ($term): void {
                $q->where('title', 'like', $term)
                    ->orWhere('raw_message', 'like', $term)
                    ->orWhere('notes', 'like', $term);
            });
        }

        return $query;
    }
}
