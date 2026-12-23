<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('alias', 32); // e.g. gemini, llama, deepseek
            $table->string('label', 80);
            $table->string('provider', 30); // gemini | groq | deepseek | openrouter
            $table->string('model', 120);
            $table->text('api_key')->nullable(); // encrypted via model cast
            $table->boolean('supports_vision')->default(false);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['user_id', 'alias']);
            $table->index(['user_id', 'is_active', 'is_default']);
        });

        // Preserve any existing single-key configuration into the initial AiProfile row safely
        if (Schema::hasTable('whatsapp_settings')) {
            $now = now();
            $rows = DB::table('whatsapp_settings')
                ->whereNotNull('ai_api_key')
                ->where('ai_api_key', '!=', '')
                ->whereIn('ai_provider', ['gemini', 'groq', 'deepseek', 'openrouter'])
                ->get();

            foreach ($rows as $row) {
                $provider = (string) $row->ai_provider;
                $alias = match ($provider) {
                    'groq' => 'llama',
                    'deepseek' => 'deepseek',
                    'openrouter' => 'openrouter',
                    default => 'gemini',
                };
                $defaultModel = match ($provider) {
                    'groq' => 'llama-3.3-70b-versatile',
                    'deepseek' => 'deepseek-flash',
                    'openrouter' => 'deepseek/deepseek-v4.1-flash',
                    default => 'gemini-3.5-flash-lite',
                };
                $label = match ($provider) {
                    'groq' => 'Llama 3.3 70B (Groq)',
                    'deepseek' => 'DeepSeek V4.1 Flash',
                    'openrouter' => 'OpenRouter AI',
                    default => 'Gemini 3.5 Flash Lite',
                };

                DB::table('ai_profiles')->insert([
                    'user_id' => $row->user_id,
                    'alias' => $alias,
                    'label' => $label,
                    'provider' => $provider,
                    'model' => trim((string) ($row->ai_model ?? '')) ?: $defaultModel,
                    'api_key' => $row->ai_api_key, // already Crypt-encrypted in whatsapp_settings
                    'supports_vision' => $provider === 'gemini',
                    'is_default' => true,
                    'is_active' => true,
                    'sort_order' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_profiles');
    }
};
