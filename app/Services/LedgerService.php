<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Debt;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\TransactionPayment;
use App\Models\User;
use App\Models\Wallet;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class LedgerService
{
    /**
     * Record a new transaction and atomically update wallet balances & optional debt/split payments.
     *
     * @param  array<string, mixed>  $data
     */
    public function recordTransaction(User $user, array $data): Transaction
    {
        return DB::transaction(function () use ($user, $data): Transaction {
            [$wallet, $targetWallet, $category, $product, $payments, $debtAmount, $debtorName] =
                $this->resolveAndValidateInput($user, $data);

            $type = (string) $data['type'];
            $amount = (int) $data['amount'];
            $costAmount = $type === 'sale' ? (int) ($data['cost_amount'] ?? 0) : 0;
            $balanceDelta = $type === 'adjustment' ? (int) ($data['balance_delta'] ?? $amount) : null;

            $tx = Transaction::create([
                'user_id' => $user->id,
                'scope' => (string) $data['scope'],
                'type' => $type,
                'wallet_id' => $wallet?->id,
                'target_wallet_id' => $targetWallet?->id,
                'category_id' => $category?->id,
                'product_id' => $product?->id,
                'title' => (string) $data['title'],
                'amount' => $amount,
                'cost_amount' => $costAmount,
                'debt_amount' => $debtAmount,
                'balance_delta' => $balanceDelta,
                'source' => (string) ($data['source'] ?? 'web'),
                'raw_message' => $data['raw_message'] ?? null,
                'notes' => $data['notes'] ?? null,
                'transacted_at' => isset($data['transacted_at'])
                    ? CarbonImmutable::parse((string) $data['transacted_at'])
                    : CarbonImmutable::now(),
            ]);

            foreach ($payments as $payment) {
                TransactionPayment::create([
                    'transaction_id' => $tx->id,
                    'wallet_id' => $payment['wallet_id'],
                    'amount' => $payment['amount'],
                ]);
            }

            if ($debtAmount > 0 && $debtorName !== '') {
                Debt::create([
                    'user_id' => $user->id,
                    'transaction_id' => $tx->id,
                    'type' => $type === 'expense' ? 'payable' : 'receivable',
                    'debtor_name' => $debtorName,
                    'normalized_name' => DebtService::normalizeName($debtorName),
                    'total_amount' => $debtAmount,
                    'paid_amount' => 0,
                    'remaining_amount' => $debtAmount,
                    'status' => 'unpaid',
                    'notes' => (string) $data['title'],
                ]);
            }

            $this->applyWalletDelta($tx, 1);

            return $tx->fresh(['wallet', 'targetWallet', 'category', 'product', 'payments.wallet', 'debt']) ?? $tx;
        });
    }

    /**
     * Update an existing transaction by reversing previous balance effects first.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateTransaction(User $user, Transaction $tx, array $data): Transaction
    {
        if ($tx->user_id !== $user->id) {
            abort(403);
        }

        return DB::transaction(function () use ($user, $tx, $data): Transaction {
            $lockedTx = Transaction::whereKey($tx->id)
                ->with(['payments', 'debt'])
                ->lockForUpdate()
                ->firstOrFail();

            // Revert old wallet balance effects
            if (in_array($lockedTx->type, ['adjustment', 'debt_payment'], true)) {
                throw new InvalidArgumentException('Riwayat penyesuaian saldo atau pelunasan hutang tidak dapat diubah menjadi transaksi biasa.');
            }
            $this->applyWalletDelta($lockedTx, -1);

            [$wallet, $targetWallet, $category, $product, $payments, $debtAmount, $debtorName] =
                $this->resolveAndValidateInput($user, $data);

            $type = (string) $data['type'];
            $amount = (int) $data['amount'];
            $costAmount = $type === 'sale' ? (int) ($data['cost_amount'] ?? 0) : 0;

            if ($lockedTx->debt && $lockedTx->debt->paid_amount > 0 && $debtAmount < $lockedTx->debt->paid_amount) {
                throw new InvalidArgumentException(
                    'Piutang transaksi ini sudah dicicil Rp '.number_format($lockedTx->debt->paid_amount, 0, ',', '.').'. Nilai hutang tidak boleh lebih kecil dari cicilan yang sudah masuk.'
                );
            }

            $lockedTx->payments()->delete();
            foreach ($payments as $payment) {
                TransactionPayment::create([
                    'transaction_id' => $lockedTx->id,
                    'wallet_id' => $payment['wallet_id'],
                    'amount' => $payment['amount'],
                ]);
            }

            if ($debtAmount > 0 && $debtorName !== '') {
                $debtType = $type === 'expense' ? 'payable' : 'receivable';
                $existingDebt = $lockedTx->debt;
                if ($existingDebt) {
                    $paid = (int) $existingDebt->paid_amount;
                    $remaining = max(0, $debtAmount - $paid);
                    $status = $remaining === 0 ? 'paid' : ($paid > 0 ? 'partial' : 'unpaid');
                    $existingDebt->update([
                        'type' => $debtType,
                        'debtor_name' => $debtorName,
                        'normalized_name' => DebtService::normalizeName($debtorName),
                        'total_amount' => $debtAmount,
                        'remaining_amount' => $remaining,
                        'status' => $status,
                        'notes' => (string) $data['title'],
                    ]);
                } else {
                    Debt::create([
                        'user_id' => $user->id,
                        'transaction_id' => $lockedTx->id,
                        'type' => $debtType,
                        'debtor_name' => $debtorName,
                        'normalized_name' => DebtService::normalizeName($debtorName),
                        'total_amount' => $debtAmount,
                        'paid_amount' => 0,
                        'remaining_amount' => $debtAmount,
                        'status' => 'unpaid',
                        'notes' => (string) $data['title'],
                    ]);
                }
            } elseif ($lockedTx->debt) {
                $lockedTx->debt->delete();
            }

            $lockedTx->update([
                'scope' => (string) $data['scope'],
                'type' => $type,
                'wallet_id' => $wallet?->id,
                'target_wallet_id' => $targetWallet?->id,
                'category_id' => $category?->id,
                'product_id' => $product?->id,
                'title' => (string) $data['title'],
                'amount' => $amount,
                'cost_amount' => $costAmount,
                'debt_amount' => $debtAmount,
                'notes' => $data['notes'] ?? $lockedTx->notes,
                'transacted_at' => isset($data['transacted_at'])
                    ? CarbonImmutable::parse((string) $data['transacted_at'])
                    : $lockedTx->transacted_at,
            ]);

            $lockedTx->unsetRelation('payments');
            $this->applyWalletDelta($lockedTx, 1);

            return $lockedTx->fresh(['wallet', 'targetWallet', 'category', 'product', 'payments.wallet', 'debt']) ?? $lockedTx;
        });
    }

    /**
     * Delete a transaction and revert its impact on wallet balances.
     */
    public function deleteTransaction(User $user, Transaction $tx): void
    {
        if ($tx->user_id !== $user->id) {
            abort(403);
        }

        DB::transaction(function () use ($tx): void {
            $lockedTx = Transaction::whereKey($tx->id)
                ->with(['payments'])
                ->lockForUpdate()
                ->firstOrFail();

            $linkedPayments = \App\Models\DebtPayment::where('transaction_id', $lockedTx->id)
                ->lockForUpdate()
                ->get();

            foreach ($linkedPayments as $dp) {
                $lockedDebt = Debt::whereKey($dp->debt_id)->lockForUpdate()->first();
                if ($lockedDebt) {
                    $newPaid = max(0, (int) $lockedDebt->paid_amount - (int) $dp->amount);
                    $newRemaining = max(0, (int) $lockedDebt->total_amount - $newPaid);
                    $newStatus = $newRemaining === 0 ? 'paid' : ($newPaid > 0 ? 'partial' : 'unpaid');
                    $lockedDebt->update([
                        'paid_amount' => $newPaid,
                        'remaining_amount' => $newRemaining,
                        'status' => $newStatus,
                    ]);
                }
                $dp->delete();
            }

            $this->applyWalletDelta($lockedTx, -1);
            $lockedTx->delete();
        });
    }

    /**
     * Adjust a wallet's balance to an actual counted amount (Opname Kas/Saldo Server)
     * without counting the difference as cashflow income or expense.
     */
    public function adjustWalletBalance(
        User $user,
        Wallet $wallet,
        int $actualBalance,
        ?string $notes = null,
        string $source = 'web',
    ): ?Transaction {
        if ($wallet->user_id !== $user->id) {
            abort(403);
        }

        return DB::transaction(function () use ($user, $wallet, $actualBalance, $notes, $source): ?Transaction {
            $lockedWallet = Wallet::whereKey($wallet->id)->lockForUpdate()->firstOrFail();
            $diff = $actualBalance - (int) $lockedWallet->balance;

            if ($diff === 0) {
                return null;
            }

            $scope = $lockedWallet->is_server_balance ? 'konter' : 'pribadi';

            $tx = Transaction::create([
                'user_id' => $user->id,
                'scope' => $scope,
                'type' => 'adjustment',
                'wallet_id' => $lockedWallet->id,
                'target_wallet_id' => null,
                'category_id' => null,
                'title' => "Penyesuaian Saldo: {$lockedWallet->name}",
                'amount' => abs($diff),
                'cost_amount' => 0,
                'debt_amount' => 0,
                'balance_delta' => $diff,
                'source' => $source,
                'notes' => $notes ?: 'Opname / penyesuaian saldo dompet',
                'transacted_at' => CarbonImmutable::now(),
            ]);

            $lockedWallet->update(['balance' => $actualBalance]);

            return $tx;
        });
    }

    /**
     * Validate owned wallets, split payments, and optional customer debt.
     *
     * @param  array<string, mixed>  $data
     * @return array{?Wallet, ?Wallet, ?Category, ?Product, list<array{wallet_id: int, amount: int}>, int, string}
     */
    private function resolveAndValidateInput(User $user, array $data): array
    {
        $type = (string) $data['type'];
        $amount = (int) $data['amount'];
        $debtAmount = max(0, (int) ($data['debt_amount'] ?? 0));
        $debtorName = trim((string) ($data['debtor_name'] ?? ''));

        if ($debtAmount > $amount) {
            throw new InvalidArgumentException('Nominal hutang/piutang tidak boleh lebih besar dari total transaksi.');
        }

        if ($debtAmount > 0 && $debtorName === '') {
            throw new InvalidArgumentException('Nama penghutang wajib diisi jika ada nominal hutang/piutang.');
        }

        $rawPayments = is_array($data['payments'] ?? null) ? $data['payments'] : [];
        $payments = [];
        foreach ($rawPayments as $item) {
            $wId = (int) ($item['wallet_id'] ?? 0);
            $pAmt = (int) ($item['amount'] ?? 0);
            if ($wId > 0 && $pAmt > 0) {
                $owned = Wallet::where('user_id', $user->id)->findOrFail($wId);
                $payments[] = [
                    'wallet_id' => $owned->id,
                    'amount' => $pAmt,
                ];
            }
        }

        $payableOffset = max(0, (int) ($data['payable_offset_amount'] ?? 0));
        $cashExpected = max(0, $amount - $debtAmount - $payableOffset);
        $allowNullWallet = (bool) ($data['allow_null_wallet'] ?? false);

        if ($payments !== []) {
            $sumPayments = array_sum(array_column($payments, 'amount'));
            if ($sumPayments !== $cashExpected) {
                throw new InvalidArgumentException(
                    'Total rincian dompet (Rp '.number_format($sumPayments, 0, ',', '.').') harus sama dengan jumlah dibayar (Rp '.number_format($cashExpected, 0, ',', '.').').'
                );
            }
            $wallet = Wallet::where('user_id', $user->id)->findOrFail($payments[0]['wallet_id']);
        } else {
            $walletId = ! empty($data['wallet_id']) ? (int) $data['wallet_id'] : null;
            if ($cashExpected > 0 && $walletId === null && ! $allowNullWallet) {
                throw new InvalidArgumentException('Dompet pembayaran/penerima wajib dipilih.');
            }
            $wallet = $walletId ? Wallet::where('user_id', $user->id)->findOrFail($walletId) : null;
        }

        $targetWallet = null;
        if (! empty($data['target_wallet_id'])) {
            $targetWallet = Wallet::where('user_id', $user->id)
                ->findOrFail((int) $data['target_wallet_id']);
        }

        if ($type === 'transfer' && $wallet && $targetWallet && $wallet->id === $targetWallet->id) {
            throw new InvalidArgumentException('Dompet tujuan transfer tidak boleh sama dengan dompet asal.');
        }

        $category = null;
        if (! empty($data['category_id'])) {
            $category = Category::where('user_id', $user->id)
                ->findOrFail((int) $data['category_id']);
        }

        $product = null;
        if (! empty($data['product_id'])) {
            $product = Product::where('user_id', $user->id)
                ->findOrFail((int) $data['product_id']);
        }

        return [$wallet, $targetWallet, $category, $product, $payments, $debtAmount, $debtorName];
    }

    /**
     * Mutate wallet balances (+1 applies transaction, -1 reverts transaction).
     */
    private function applyWalletDelta(Transaction $tx, int $direction): void
    {
        $payments = $tx->relationLoaded('payments')
            ? $tx->payments
            : $tx->payments()->get();

        $walletIds = collect([$tx->wallet_id, $tx->target_wallet_id])
            ->merge($payments->pluck('wallet_id'))
            ->filter()
            ->unique()
            ->sort()
            ->values();

        if ($walletIds->isEmpty()) {
            return;
        }

        $wallets = Wallet::whereIn('id', $walletIds)
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $mainWallet = $tx->wallet_id ? $wallets->get($tx->wallet_id) : null;
        $targetWallet = $tx->target_wallet_id ? $wallets->get($tx->target_wallet_id) : null;
        $amount = (int) $tx->amount;
        $debtAmount = (int) ($tx->debt_amount ?? 0);
        $paidAmount = max(0, $amount - $debtAmount);
        $costAmount = (int) $tx->cost_amount;

        if ($tx->type === 'income') {
            if ($payments->isNotEmpty()) {
                foreach ($payments as $p) {
                    $wallets->get($p->wallet_id)?->increment('balance', $direction * (int) $p->amount);
                }
            } elseif ($mainWallet && $paidAmount > 0) {
                $mainWallet->increment('balance', $direction * $paidAmount);
            }
        } elseif ($tx->type === 'expense') {
            if ($payments->isNotEmpty()) {
                foreach ($payments as $p) {
                    $wallets->get($p->wallet_id)?->decrement('balance', $direction * (int) $p->amount);
                }
            } elseif ($mainWallet && $paidAmount > 0) {
                $mainWallet->decrement('balance', $direction * $paidAmount);
            }
        } elseif ($tx->type === 'transfer') {
            if ($mainWallet) {
                $mainWallet->decrement('balance', $direction * $amount);
            }
            if ($targetWallet && $targetWallet->id !== $mainWallet?->id) {
                $targetWallet->increment('balance', $direction * $amount);
            }
        } elseif ($tx->type === 'sale') {
            if ($payments->isNotEmpty()) {
                foreach ($payments as $p) {
                    $wallets->get($p->wallet_id)?->increment('balance', $direction * (int) $p->amount);
                }
            } elseif ($mainWallet && $paidAmount > 0) {
                $mainWallet->increment('balance', $direction * $paidAmount);
            }

            if ($targetWallet && $costAmount !== 0) {
                // Cost > 0 reduces modal wallet; Cost < 0 (cashback PPOB) credits modal wallet.
                $targetWallet->decrement('balance', $direction * $costAmount);
            }
        } elseif (in_array($tx->type, ['adjustment', 'debt_payment'], true)) {
            if ($mainWallet) {
                $delta = (int) ($tx->balance_delta ?? 0);
                if ($delta !== 0) {
                    $mainWallet->increment('balance', $direction * $delta);
                }
            }
        }
    }
}
