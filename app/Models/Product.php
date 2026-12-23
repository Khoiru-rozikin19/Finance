<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    protected $fillable = [
        'user_id',
        'server_code',
        'custom_code',
        'category_group',
        'name',
        'cost_price',
        'sell_price',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'cost_price' => 'integer',
            'sell_price' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function activeCode(): string
    {
        return $this->custom_code ?: $this->server_code;
    }

    public function effectiveSellPrice(): ?int
    {
        return $this->sell_price;
    }

    public function marginAmount(): ?int
    {
        if ($this->sell_price === null) {
            return null;
        }

        return $this->sell_price - $this->cost_price;
    }
}
