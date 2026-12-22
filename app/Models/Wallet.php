<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Wallet extends Model
{
    protected $fillable = [
        'user_id',
        'name',
        'type',
        'balance',
        'aliases',
        'is_server_balance',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'balance' => 'integer',
            'aliases' => 'array',
            'is_server_balance' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class, 'wallet_id');
    }

    public function typeLabel(): string
    {
        return match ($this->type) {
            'bank' => 'Rekening Bank',
            'ewallet' => 'E-Wallet',
            'cash' => 'Tunai / Laci',
            'server_pulsa' => 'Saldo Server Pulsa',
            'savings' => 'Tabungan',
            default => 'Dompet Lainnya',
        };
    }
}
