<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Transaction extends Model
{
    protected $fillable = [
        'user_id',
        'scope',
        'type',
        'wallet_id',
        'target_wallet_id',
        'category_id',
        'product_id',
        'title',
        'amount',
        'cost_amount',
        'debt_amount',
        'balance_delta',
        'source',
        'raw_message',
        'notes',
        'transacted_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'cost_amount' => 'integer',
            'debt_amount' => 'integer',
            'balance_delta' => 'integer',
            'transacted_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class, 'wallet_id');
    }

    public function targetWallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class, 'target_wallet_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function payments(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(TransactionPayment::class);
    }

    public function debt(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(Debt::class);
    }

    public function debtPayments(): HasMany
    {
        return $this->hasMany(DebtPayment::class, 'transaction_id');
    }

    public function profitAmount(): int
    {
        if ($this->type !== 'sale') {
            return 0;
        }

        return $this->amount - $this->cost_amount;
    }

    public function remainingDebtAmount(): int
    {
        if ($this->debt_amount <= 0) {
            return 0;
        }

        if ($this->relationLoaded('debt') || $this->debt !== null) {
            return max(0, (int) ($this->debt?->remaining_amount ?? 0));
        }

        return max(0, (int) $this->debt_amount);
    }

    public function isDebtSettled(): bool
    {
        return $this->remainingDebtAmount() === 0;
    }

    public function realizedProfitAmount(): int
    {
        if ($this->type !== 'sale') {
            return 0;
        }

        return $this->isDebtSettled() ? $this->profitAmount() : 0;
    }

    public function pendingDebtProfitAmount(): int
    {
        if ($this->type !== 'sale') {
            return 0;
        }

        return $this->isDebtSettled() ? 0 : $this->profitAmount();
    }

    public function sourceLabel(): string
    {
        return match ($this->source) {
            'wa_rule' => 'Bot WA',
            'wa_ai' => 'AI Parser',
            'wa_receipt' => 'AI Struk',
            default => 'Web',
        };
    }

    public function isFromWhatsapp(): bool
    {
        return str_starts_with((string) $this->source, 'wa_');
    }
}
