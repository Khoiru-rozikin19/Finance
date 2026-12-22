<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WaLog extends Model
{
    protected $fillable = [
        'user_id',
        'sender_number',
        'message_type',
        'raw_message',
        'parsed_payload',
        'status',
        'error_message',
        'transaction_id',
    ];

    protected function casts(): array
    {
        return [
            'parsed_payload' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }
}
