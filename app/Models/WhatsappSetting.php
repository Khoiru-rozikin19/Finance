<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsappSetting extends Model
{
    protected $fillable = [
        'user_id',
        'allowed_numbers',
        'ai_provider',
        'ai_enabled',
        'connection_status',
        'default_server_wallet_id',
        'last_connected_at',
    ];

    protected function casts(): array
    {
        return [
            'allowed_numbers' => 'array',
            'ai_enabled' => 'boolean',
            'last_connected_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function defaultServerWallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class, 'default_server_wallet_id');
    }
}
