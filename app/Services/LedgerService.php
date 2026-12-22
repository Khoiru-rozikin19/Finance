<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class LedgerService
{
    /**
     * Record a new transaction and atomically update wallet balances.
     *
     * @param  array<string, mixed>  $data
     */
    public function recordTransaction(User $user, array $data): Transaction
    {
        return DB::transaction(function () use ($user, $data): Transaction {
            [$wallet, $targetWallet, $category] = $this->resolveOwnedRelations($user, $data);

            $type = (string) $data['type'];
            $amount = (int) $data['amount'];
            $costAmount = $type === 'sale' ? max(0, (int) ($data['cost_amount'] ?? 0)) : 0;

            if ($type === 'transfer' && $targetWallet && $wallet->id === $targetWallet->id) {
                throw new InvalidArgumentException('Dompet tujuan transfer tidak boleh sama dengan dompet asal.');
            }

            $tx = Transaction::create([
                'user_id' => $user->id,
                'scope' => (string) $data['scope'],
                'type' => $type,
                'wallet_id' => $wallet->id,
                'target_wallet_id' => $targetWallet?->id,
                'category_id' => $category?->id,
                'title' => (string) $data['title'],
                'amount' => $amount,
                'cost_amount' => $costAmount,
                'source' => (string) ($data['source'] ?? 'web'),
                'raw_message' => $data['raw_message'] ?? null,
                'notes' => $data['notes'] ?? null,
                'transacted_at' => isset($data['transacted_at'])
                    ? CarbonImmutable::parse((string) $data['transacted_at'])
                    : CarbonImmutable::now(),
            ]);

            $this->applyWalletDelta($tx, 1);

            return $tx->fresh(['wallet', 'targetWallet', 'category']) ?? $tx;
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
            $lockedTx = Transaction::whereKey($tx->id)->lockForUpdate()->firstOrFail();

            // Revert old wallet balance effects
            $this->applyWalletDelta($lockedTx, -1);

            [$wallet, $targetWallet, $category] = $this->resolveOwnedRelations($user, $data);

            $type = (string) $data['type'];
            $amount = (int) $data['amount'];
            $costAmount = $type === 'sale' ? max(0, (int) ($data['cost_amount'] ?? 0)) : 0;

            if ($type === 'transfer' && $targetWallet && $wallet->id === $targetWallet->id) {
                throw new InvalidArgumentException('Dompet tujuan transfer tidak boleh sama dengan dompet asal.');
            }

            $lockedTx->update([
                'scope' => (string) $data['scope'],
                'type' => $type,
                'wallet_id' => $wallet->id,
                'target_wallet_id' => $targetWallet?->id,
                'category_id' => $category?->id,
                'title' => (string) $data['title'],
                'amount' => $amount,
                'cost_amount' => $costAmount,
                'notes' => $data['notes'] ?? $lockedTx->notes,
                'transacted_at' => isset($data['transacted_at'])
                    ? CarbonImmutable::parse((string) $data['transacted_at'])
                    : $lockedTx->transacted_at,
            ]);

            // Apply new wallet balance effects
            $this->applyWalletDelta($lockedTx, 1);

            return $lockedTx->fresh(['wallet', 'targetWallet', 'category']) ?? $lockedTx;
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
            $lockedTx = Transaction::whereKey($tx->id)->lockForUpdate()->firstOrFail();
            $this->applyWalletDelta($lockedTx, -1);
            $lockedTx->delete();
        });
    }

    /**
     * Adjust a wallet's balance to an actual counted amount (Opname Kas/Saldo Server).
     */
    public function adjustWalletBalance(User $user, Wallet $wallet, int $actualBalance, ?string $notes = null): ?Transaction
    {
        if ($wallet->user_id !== $user->id) {
            abort(403);
        }

        return DB::transaction(function () use ($user, $wallet, $actualBalance, $notes): ?Transaction {
            $lockedWallet = Wallet::whereKey($wallet->id)->lockForUpdate()->firstOrFail();
            $diff = $actualBalance - (int) $lockedWallet->balance;

            if ($diff === 0) {
                return null;
            }

            $type = $diff > 0 ? 'income' : 'expense';
            $scope = $lockedWallet->is_server_balance ? 'konter' : 'pribadi';

            $tx = Transaction::create([
                'user_id' => $user->id,
                'scope' => $scope,
                'type' => $type,
                'wallet_id' => $lockedWallet->id,
                'target_wallet_id' => null,
                'category_id' => null,
                'title' => "Penyesuaian Saldo: {$lockedWallet->name}",
                'amount' => abs($diff),
                'cost_amount' => 0,
                'source' => 'web',
                'notes' => $notes ?: 'Opname / penyesuaian saldo dompet',
                'transacted_at' => CarbonImmutable::now(),
            ]);

            $lockedWallet->update(['balance' => $actualBalance]);

            return $tx;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{Wallet, ?Wallet, ?Category}
     */
    private function resolveOwnedRelations(User $user, array $data): array
    {
        $wallet = Wallet::where('user_id', $user->id)
            ->findOrFail((int) $data['wallet_id']);

        $targetWallet = null;
        if (! empty($data['target_wallet_id'])) {
            $targetWallet = Wallet::where('user_id', $user->id)
                ->findOrFail((int) $data['target_wallet_id']);
        }

        $category = null;
        if (! empty($data['category_id'])) {
            $category = Category::where('user_id', $user->id)
                ->findOrFail((int) $data['category_id']);
        }

        return [$wallet, $targetWallet, $category];
    }

    /**
     * Mutate wallet balances (+1 applies transaction, -1 reverts transaction).
     */
    private function applyWalletDelta(Transaction $tx, int $direction): void
    {
        $walletIds = collect([$tx->wallet_id, $tx->target_wallet_id])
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
        $costAmount = (int) $tx->cost_amount;

        if ($tx->type === 'income' && $mainWallet) {
            $mainWallet->increment('balance', $direction * $amount);
        } elseif ($tx->type === 'expense' && $mainWallet) {
            $mainWallet->decrement('balance', $direction * $amount);
        } elseif ($tx->type === 'transfer') {
            if ($mainWallet) {
                $mainWallet->decrement('balance', $direction * $amount);
            }
            if ($targetWallet && $targetWallet->id !== $mainWallet?->id) {
                $targetWallet->increment('balance', $direction * $amount);
            }
        } elseif ($tx->type === 'sale') {
            if ($mainWallet) {
                $mainWallet->increment('balance', $direction * $amount);
            }
            if ($targetWallet && $costAmount > 0) {
                $targetWallet->decrement('balance', $direction * $costAmount);
            }
        }
    }
}
