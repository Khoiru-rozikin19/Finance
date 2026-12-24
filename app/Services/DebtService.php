<?php

namespace App\Services;

use App\Models\Debt;
use App\Models\DebtPayment;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class DebtService
{
    public static function normalizeName(string $name): string
    {
        $clean = preg_replace('/\s+/', ' ', trim($name)) ?? trim($name);

        return mb_strtolower($clean);
    }

    public static function formatDisplayName(string $name): string
    {
        $clean = preg_replace('/\s+/', ' ', trim($name)) ?? trim($name);

        return Str::title($clean);
    }

    /**
     * Record a standalone manual debt (Piutang/Hutang) without a linked sale transaction,
     * optionally deducting (receivable / pinjaman keluar) or crediting (payable / pinjam masuk) a wallet.
     *
     * @param  array<string, mixed>  $data
     */
    public function createStandaloneDebt(User $user, array $data): Debt
    {
        $name = self::formatDisplayName((string) $data['debtor_name']);
        $amount = (int) $data['total_amount'];
        $debtType = ($data['type'] ?? 'receivable') === 'payable' ? 'payable' : 'receivable';
        $walletId = ! empty($data['wallet_id']) ? (int) $data['wallet_id'] : null;
        $affectWallet = $walletId !== null && (bool) ($data['affect_wallet'] ?? true);

        if ($name === '' || $amount <= 0) {
            throw new InvalidArgumentException('Nama penghutang dan nominal wajib diisi dengan benar.');
        }

        return DB::transaction(function () use ($user, $data, $name, $amount, $debtType, $walletId, $affectWallet): Debt {
            $lockedWallet = null;
            if ($walletId !== null) {
                $lockedWallet = Wallet::where('user_id', $user->id)
                    ->lockForUpdate()
                    ->findOrFail($walletId);

                if ($affectWallet) {
                    if ($debtType === 'receivable') {
                        $lockedWallet->decrement('balance', $amount);
                    } else {
                        $lockedWallet->increment('balance', $amount);
                    }
                }
            }

            return Debt::create([
                'user_id' => $user->id,
                'transaction_id' => null,
                'wallet_id' => $lockedWallet?->id,
                'wallet_impact' => $lockedWallet !== null && $affectWallet,
                'type' => $debtType,
                'debtor_name' => $name,
                'normalized_name' => self::normalizeName($name),
                'total_amount' => $amount,
                'paid_amount' => 0,
                'remaining_amount' => $amount,
                'status' => 'unpaid',
                'notes' => $data['notes'] ?? null,
                'due_at' => ! empty($data['due_at']) ? CarbonImmutable::parse((string) $data['due_at']) : null,
            ]);
        });
    }

    /**
     * Delete a standalone debt and revert any remaining wallet balance impact atomically.
     */
    public function deleteStandaloneDebt(User $user, Debt $debt): void
    {
        if ($debt->user_id !== $user->id) {
            abort(403);
        }

        DB::transaction(function () use ($user, $debt): void {
            $lockedDebt = Debt::whereKey($debt->id)->lockForUpdate()->firstOrFail();

            if ($lockedDebt->wallet_impact && $lockedDebt->wallet_id && (int) $lockedDebt->remaining_amount > 0) {
                $lockedWallet = Wallet::where('user_id', $user->id)->lockForUpdate()->find($lockedDebt->wallet_id);
                if ($lockedWallet) {
                    $rem = (int) $lockedDebt->remaining_amount;
                    if ($lockedDebt->type === 'receivable') {
                        $lockedWallet->increment('balance', $rem);
                    } else {
                        $lockedWallet->decrement('balance', $rem);
                    }
                }
            }

            $lockedDebt->delete();
        });
    }

    /**
     * Pay down open debts for a person (FIFO) and update destination/source wallet balance atomically.
     *
     * @return array{
     *     debtor_name: string,
     *     type: string,
     *     paid_now: int,
     *     remaining_after: int,
     *     settled_debts: int,
     *     wallet_name: ?string,
     *     transaction_id: ?int,
     * }
     */
    public function recordPaymentByName(
        User $user,
        string $debtorQuery,
        int $amount,
        ?Wallet $wallet = null,
        ?string $type = null,
        ?string $notes = null,
        string $source = 'web',
        ?string $rawMessage = null,
    ): array {
        if ($amount <= 0) {
            throw new InvalidArgumentException('Nominal pembayaran hutang harus lebih dari Rp 0.');
        }

        $normalized = self::normalizeName($debtorQuery);
        if ($normalized === '') {
            throw new InvalidArgumentException('Nama orang yang membayar hutang tidak boleh kosong.');
        }

        return DB::transaction(function () use ($user, $normalized, $debtorQuery, $amount, $wallet, $type, $notes, $source, $rawMessage): array {
            $query = Debt::where('user_id', $user->id)
                ->with('transaction')
                ->whereIn('status', ['unpaid', 'partial'])
                ->where('remaining_amount', '>', 0);

            if ($type !== null) {
                $query->where('type', $type);
            }

            /** @var Collection<int, Debt> $debts */
            $debts = (clone $query)
                ->where('normalized_name', $normalized)
                ->orderBy('created_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($debts->isEmpty()) {
                $debts = (clone $query)
                    ->where('normalized_name', 'like', '%'.$normalized.'%')
                    ->orderBy('created_at')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
            }

            if ($debts->isEmpty()) {
                throw new InvalidArgumentException("Tidak ditemukan catatan hutang aktif atas nama \"{$debtorQuery}\".");
            }

            $distinctNames = $debts->pluck('normalized_name')->unique();
            if ($distinctNames->count() > 1) {
                $candidates = $debts->pluck('debtor_name')->unique()->implode(', ');
                throw new InvalidArgumentException("Nama \"{$debtorQuery}\" cocok dengan beberapa kontak ({$candidates}). Tuliskan nama lengkap.");
            }

            $distinctTypes = $debts->pluck('type')->unique();
            $displayName = $debts->first()->debtor_name;
            if ($distinctTypes->count() > 1) {
                throw new InvalidArgumentException("Kontak \"{$displayName}\" memiliki piutang pelanggan dan hutang/titipan kita sekaligus. Sebutkan jenis yang ingin dilunasi.");
            }

            $totalRemaining = (int) $debts->sum('remaining_amount');
            if ($amount > $totalRemaining) {
                throw new InvalidArgumentException(
                    "Nominal pembayaran Rp ".number_format($amount, 0, ',', '.')." melebihi sisa hutang {$displayName} (Rp ".number_format($totalRemaining, 0, ',', '.').').'
                );
            }

            $lockedWallet = null;
            if ($wallet !== null) {
                $lockedWallet = Wallet::where('user_id', $user->id)
                    ->lockForUpdate()
                    ->findOrFail($wallet->id);
            }

            $debtType = $debts->first()->type;
            $paidAt = CarbonImmutable::now();
            $firstDebt = $debts->first();

            $ledgerTx = $this->createPaymentLedgerTransaction(
                $user,
                $displayName,
                $debtType,
                $amount,
                $lockedWallet,
                $firstDebt,
                $paidAt,
                $notes,
                $source,
                $rawMessage
            );

            $toAllocate = $amount;
            $settledCount = 0;

            foreach ($debts as $debt) {
                if ($toAllocate <= 0) {
                    break;
                }

                $apply = min($toAllocate, (int) $debt->remaining_amount);
                $newPaid = (int) $debt->paid_amount + $apply;
                $newRemaining = max(0, (int) $debt->total_amount - $newPaid);
                $newStatus = $newRemaining === 0 ? 'paid' : 'partial';

                $debt->update([
                    'paid_amount' => $newPaid,
                    'remaining_amount' => $newRemaining,
                    'status' => $newStatus,
                ]);

                DebtPayment::create([
                    'debt_id' => $debt->id,
                    'user_id' => $user->id,
                    'wallet_id' => $lockedWallet?->id,
                    'transaction_id' => $ledgerTx?->id,
                    'amount' => $apply,
                    'notes' => $notes,
                    'paid_at' => $paidAt,
                ]);

                if ($newRemaining === 0) {
                    $settledCount++;
                }

                $toAllocate -= $apply;
            }

            if ($lockedWallet !== null) {
                if ($debtType === 'payable') {
                    $lockedWallet->decrement('balance', $amount);
                } else {
                    $lockedWallet->increment('balance', $amount);
                }
            }

            return [
                'debtor_name' => $displayName,
                'type' => $debtType,
                'paid_now' => $amount,
                'remaining_after' => $totalRemaining - $amount,
                'settled_debts' => $settledCount,
                'wallet_name' => $lockedWallet?->name,
                'transaction_id' => $ledgerTx?->id,
            ];
        });
    }

    /**
     * Pay a specific Debt record (used from Web UI modal).
     */
    public function recordPaymentForDebt(User $user, Debt $debt, int $amount, ?Wallet $wallet = null, ?string $notes = null): Debt
    {
        if ($debt->user_id !== $user->id) {
            abort(403);
        }

        if ($amount <= 0 || $amount > (int) $debt->remaining_amount) {
            throw new InvalidArgumentException('Nominal pembayaran tidak valid atau melebihi sisa hutang.');
        }

        return DB::transaction(function () use ($user, $debt, $amount, $wallet, $notes): Debt {
            $lockedDebt = Debt::whereKey($debt->id)->with('transaction')->lockForUpdate()->firstOrFail();

            $lockedWallet = null;
            if ($wallet !== null) {
                $lockedWallet = Wallet::where('user_id', $user->id)->lockForUpdate()->findOrFail($wallet->id);
            }

            $paidAt = CarbonImmutable::now();
            $ledgerTx = $this->createPaymentLedgerTransaction(
                $user,
                $lockedDebt->debtor_name,
                $lockedDebt->type,
                $amount,
                $lockedWallet,
                $lockedDebt,
                $paidAt,
                $notes,
                'web',
                null
            );

            $newPaid = (int) $lockedDebt->paid_amount + $amount;
            $newRemaining = max(0, (int) $lockedDebt->total_amount - $newPaid);
            $newStatus = $newRemaining === 0 ? 'paid' : 'partial';

            $lockedDebt->update([
                'paid_amount' => $newPaid,
                'remaining_amount' => $newRemaining,
                'status' => $newStatus,
            ]);

            DebtPayment::create([
                'debt_id' => $lockedDebt->id,
                'user_id' => $user->id,
                'wallet_id' => $lockedWallet?->id,
                'transaction_id' => $ledgerTx?->id,
                'amount' => $amount,
                'notes' => $notes,
                'paid_at' => $paidAt,
            ]);

            if ($lockedWallet !== null) {
                if ($lockedDebt->type === 'payable') {
                    $lockedWallet->decrement('balance', $amount);
                } else {
                    $lockedWallet->increment('balance', $amount);
                }
            }

            return $lockedDebt->fresh('payments.wallet') ?? $lockedDebt;
        });
    }

    private function createPaymentLedgerTransaction(
        User $user,
        string $debtorName,
        string $debtType,
        int $amount,
        ?Wallet $wallet,
        Debt $sampleDebt,
        CarbonImmutable $paidAt,
        ?string $notes,
        string $source,
        ?string $rawMessage,
    ): ?Transaction {
        if ($wallet === null) {
            return null;
        }

        $isPayable = $debtType === 'payable';
        $scope = ($sampleDebt->transaction?->scope === 'konter' || $wallet->is_server_balance)
            ? 'konter'
            : ($isPayable ? 'pribadi' : 'konter');

        return Transaction::create([
            'user_id' => $user->id,
            'scope' => $scope,
            'type' => 'debt_payment',
            'wallet_id' => $wallet->id,
            'target_wallet_id' => null,
            'category_id' => null,
            'title' => ($isPayable ? 'Bayar Hutang/Titipan: ' : 'Pelunasan Piutang: ').$debtorName,
            'amount' => $amount,
            'cost_amount' => 0,
            'debt_amount' => 0,
            'balance_delta' => $isPayable ? -$amount : $amount,
            'source' => $source,
            'raw_message' => $rawMessage,
            'notes' => $notes,
            'transacted_at' => $paidAt,
        ]);
    }

    /**
     * Settle open payable (customer deposit) against a linked sale transaction
     * without duplicating wallet balance deductions.
     *
     * @return array{
     *     debtor_name: string,
     *     type: string,
     *     paid_now: int,
     *     remaining_after: int,
     *     settled_debts: int,
     * }
     */
    public function settlePayableWithLinkedTransaction(
        User $user,
        string $debtorQuery,
        int $amount,
        Transaction $tx,
        ?string $notes = null,
    ): array {
        $normalized = self::normalizeName($debtorQuery);

        return DB::transaction(function () use ($user, $normalized, $debtorQuery, $amount, $tx, $notes): array {
            $debts = Debt::where('user_id', $user->id)
                ->where('type', 'payable')
                ->whereIn('status', ['unpaid', 'partial'])
                ->where('remaining_amount', '>', 0)
                ->where('normalized_name', $normalized)
                ->orderBy('created_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($debts->isEmpty()) {
                $debts = Debt::where('user_id', $user->id)
                    ->where('type', 'payable')
                    ->whereIn('status', ['unpaid', 'partial'])
                    ->where('remaining_amount', '>', 0)
                    ->where('normalized_name', 'like', '%'.$normalized.'%')
                    ->orderBy('created_at')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
            }

            if ($debts->isEmpty()) {
                throw new InvalidArgumentException("Tidak ditemukan catatan titipan aktif atas nama \"{$debtorQuery}\".");
            }

            $totalRemaining = (int) $debts->sum('remaining_amount');
            if ($amount <= 0 || $amount > $totalRemaining) {
                throw new InvalidArgumentException('Nominal harga jual melebihi sisa uang titipan.');
            }

            $displayName = $debts->first()->debtor_name;
            $toAllocate = $amount;
            $settledCount = 0;

            foreach ($debts as $debt) {
                if ($toAllocate <= 0) {
                    break;
                }

                $apply = min($toAllocate, (int) $debt->remaining_amount);
                $newPaid = (int) $debt->paid_amount + $apply;
                $newRemaining = max(0, (int) $debt->total_amount - $newPaid);

                $debt->update([
                    'paid_amount' => $newPaid,
                    'remaining_amount' => $newRemaining,
                    'status' => $newRemaining === 0 ? 'paid' : 'partial',
                ]);

                DebtPayment::create([
                    'debt_id' => $debt->id,
                    'user_id' => $user->id,
                    'wallet_id' => null,
                    'transaction_id' => $tx->id,
                    'amount' => $apply,
                    'notes' => $notes,
                    'paid_at' => $tx->transacted_at,
                ]);

                if ($newRemaining === 0) {
                    $settledCount++;
                }

                $toAllocate -= $apply;
            }

            return [
                'debtor_name' => $displayName,
                'type' => 'payable',
                'paid_now' => $amount,
                'remaining_after' => $totalRemaining - $amount,
                'settled_debts' => $settledCount,
            ];
        });
    }
}
