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
        'ai_model',
        'ai_api_key',
        'ai_enabled',
        'ai_mode',
        'connection_status',
        'gateway_url',
        'webhook_secret',
        'default_server_wallet_id',
        'last_connected_at',
    ];

    protected $hidden = [
        'ai_api_key',
        'webhook_secret',
    ];

    protected function casts(): array
    {
        return [
            'allowed_numbers' => 'array',
            'ai_api_key' => 'encrypted',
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

    public function effectiveAiMode(): string
    {
        $mode = (string) ($this->ai_mode ?? '');
        if (in_array($mode, ['off', 'finance', 'chat'], true)) {
            return $mode;
        }

        return $this->ai_enabled ? 'finance' : 'off';
    }
}
