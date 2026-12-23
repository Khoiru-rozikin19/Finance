<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('debts', function (Blueprint $table) {
            $table->foreignId('wallet_id')->nullable()->after('transaction_id')->constrained('wallets')->nullOnDelete();
            $table->boolean('wallet_impact')->default(false)->after('wallet_id');
        });
    }

    public function down(): void
    {
        Schema::table('debts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('wallet_id');
            $table->dropColumn('wallet_impact');
        });
    }
};
