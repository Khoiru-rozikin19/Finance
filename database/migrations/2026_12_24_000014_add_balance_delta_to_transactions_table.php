<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table): void {
            $table->bigInteger('balance_delta')->nullable()->after('debt_amount');
        });

        // Convert legacy balance adjustment rows ("Penyesuaian Saldo: ...") so they no longer count as income/expense.
        DB::table('transactions')
            ->where('title', 'like', 'Penyesuaian Saldo:%')
            ->whereIn('type', ['income', 'expense'])
            ->orderBy('id')
            ->each(function (object $row): void {
                $delta = $row->type === 'income'
                    ? (int) $row->amount
                    : -((int) $row->amount);

                DB::table('transactions')
                    ->where('id', $row->id)
                    ->update([
                        'type' => 'adjustment',
                        'balance_delta' => $delta,
                    ]);
            });
    }

    public function down(): void
    {
        DB::table('transactions')
            ->where('type', 'adjustment')
            ->orderBy('id')
            ->each(function (object $row): void {
                $delta = (int) ($row->balance_delta ?? 0);

                DB::table('transactions')
                    ->where('id', $row->id)
                    ->update([
                        'type' => $delta >= 0 ? 'income' : 'expense',
                    ]);
            });

        Schema::table('transactions', function (Blueprint $table): void {
            $table->dropColumn('balance_delta');
        });
    }
};
