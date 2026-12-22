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
        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('scope', 20)->default('pribadi'); // pribadi | konter
            $table->string('type', 20); // income | expense | transfer | sale
            $table->foreignId('wallet_id')->nullable()->constrained('wallets')->nullOnDelete();
            $table->foreignId('target_wallet_id')->nullable()->constrained('wallets')->nullOnDelete();
            $table->foreignId('category_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->string('title', 180);
            $table->bigInteger('amount'); // nilai utama / harga jual untuk sale
            $table->bigInteger('cost_amount')->default(0); // harga modal untuk sale
            $table->string('source', 30)->default('web'); // web | wa_rule | wa_ai | wa_receipt
            $table->text('raw_message')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('transacted_at');
            $table->timestamps();

            $table->index(['user_id', 'scope', 'transacted_at']);
            $table->index(['user_id', 'type', 'transacted_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('transactions');
    }
};
