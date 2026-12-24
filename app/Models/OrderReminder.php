<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderReminder extends Model
{
    protected $fillable = [
        'user_id',
        'customer_name',
        'normalized_name',
        'description',
        'recipient_number',
        'scheduled_at',
        'next_remind_at',
        'last_reminded_at',
        'reminder_count',
        'status',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'scheduled_at' => 'datetime',
            'next_remind_at' => 'datetime',
            'last_reminded_at' => 'datetime',
            'reminder_count' => 'integer',
            'completed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
