<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiProfile extends Model
{
    protected $fillable = [
        'user_id',
        'alias',
        'label',
        'provider',
        'model',
        'api_key',
        'supports_vision',
        'is_default',
        'is_active',
        'sort_order',
    ];

    protected $hidden = [
        'api_key',
    ];

    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted',
            'supports_vision' => 'boolean',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function providerLabel(): string
    {
        return match ($this->provider) {
            'gemini' => 'Google Gemini',
            'groq' => 'Groq Cloud',
            'deepseek' => 'DeepSeek API',
            'openrouter' => 'OpenRouter',
            default => strtoupper($this->provider),
        };
    }

    public static function providerSupportsVision(string $provider): bool
    {
        return $provider === 'gemini';
    }
}
