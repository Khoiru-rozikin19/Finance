<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('whatsapp_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->json('allowed_numbers')->nullable();
            $table->string('ai_provider', 30)->default('none'); // none | gemini | groq
            $table->boolean('ai_enabled')->default(false);
            $table->string('connection_status', 30)->default('disconnected'); // disconnected | qr_pending | connected
            $table->foreignId('default_server_wallet_id')->nullable()->constrained('wallets')->nullOnDelete();
            $table->timestamp('last_connected_at')->nullable();
            $table->timestamps();
        });

        Schema::create('wa_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('sender_number', 30);
            $table->string('message_type', 20)->default('text'); // text | image
            $table->text('raw_message');
            $table->json('parsed_payload')->nullable();
            $table->string('status', 20)->default('processed'); // processed | failed | ignored
            $table->text('error_message')->nullable();
            $table->foreignId('transaction_id')->nullable()->constrained('transactions')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'status', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('wa_logs');
        Schema::dropIfExists('whatsapp_settings');
    }
};
