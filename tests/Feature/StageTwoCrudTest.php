<?php

namespace Tests\Feature;

use App\Models\Budget;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StageTwoCrudTest extends TestCase
{
    use RefreshDatabase;

    public function test_wallets_crud_aliases_and_balance_adjustment(): void
    {
        $this->seed(DatabaseSeeder::class);
        $user = User::where('email', 'rozikin@finbot.local')->firstOrFail();

        $this->actingAs($user)
            ->get('/wallets')
            ->assertStatus(200)
            ->assertSee('Bank BCA');

        // Create new wallet with comma-separated WA aliases
        $this->actingAs($user)
            ->post('/wallets', [
                'name' => 'Bank Mandiri',
                'type' => 'bank',
                'balance' => 1000000,
                'aliases_text' => 'mandiri, livin, mdr',
                'is_server_balance' => '0',
            ])
            ->assertRedirect(route('wallets.index'));

        $mandiri = Wallet::where('name', 'Bank Mandiri')->firstOrFail();
        $this->assertSame(['mandiri', 'livin', 'mdr'], $mandiri->aliases);
        $this->assertSame(1000000, $mandiri->balance);

        // Adjust balance (Opname +250,000)
        $this->actingAs($user)
            ->post("/wallets/{$mandiri->id}/adjust", [
                'actual_balance' => 1250000,
                'notes' => 'Transfer masuk lupa catat',
            ])
            ->assertRedirect(route('wallets.index'));

        $mandiri->refresh();
        $this->assertSame(1250000, $mandiri->balance);
        $this->assertDatabaseHas('transactions', [
            'wallet_id' => $mandiri->id,
            'type' => 'adjustment',
            'amount' => 250000,
            'balance_delta' => 250000,
            'title' => 'Penyesuaian Saldo: Bank Mandiri',
        ]);

        // Negative adjustment (Opname -150,000)
        $this->actingAs($user)
            ->post("/wallets/{$mandiri->id}/adjust", [
                'actual_balance' => 1100000,
                'notes' => 'Selisih kas fisik',
            ])
            ->assertRedirect(route('wallets.index'));

        $mandiri->refresh();
        $this->assertSame(1100000, $mandiri->balance);
        $negTx = \App\Models\Transaction::where('wallet_id', $mandiri->id)
            ->where('type', 'adjustment')
            ->where('balance_delta', -150000)
            ->firstOrFail();

        // Neither +250k nor -150k adjustment should appear in cashflow income/expense summary
        $txRes = $this->actingAs($user)->get("/transactions?wallet_id={$mandiri->id}");
        $txRes->assertStatus(200);
        $summary = $txRes->viewData('summary');
        $this->assertSame(0, $summary['in']);
        $this->assertSame(0, $summary['out']);

        // Deleting an adjustment transaction reverts the wallet balance
        $this->actingAs($user)
            ->delete("/transactions/{$negTx->id}")
            ->assertRedirect();

        $mandiri->refresh();
        $this->assertSame(1250000, $mandiri->balance);

        // Deleting wallet with history archives instead of wiping ledger
        $this->actingAs($user)
            ->delete("/wallets/{$mandiri->id}")
            ->assertRedirect(route('wallets.index'));

        $mandiri->refresh();
        $this->assertFalse($mandiri->is_active);
    }

    public function test_categories_and_monthly_budgets_crud(): void
    {
        $this->seed(DatabaseSeeder::class);
        $user = User::where('email', 'rozikin@finbot.local')->firstOrFail();

        $this->actingAs($user)
            ->get('/categories')
            ->assertStatus(200)
            ->assertSee('Penjualan Pulsa');

        $this->actingAs($user)
            ->post('/categories', [
                'name' => 'Aksesoris HP',
                'scope' => 'konter',
                'type' => 'expense',
                'keywords_text' => 'kabel, casing, antigores',
            ])
            ->assertRedirect(route('categories.index'));

        $cat = Category::where('name', 'Aksesoris HP')->firstOrFail();
        $this->assertSame(['kabel', 'casing', 'antigores'], $cat->keywords);

        $month = now()->format('Y-m');
        $this->actingAs($user)
            ->post('/budgets', [
                'category_id' => $cat->id,
                'month' => $month,
                'limit_amount' => 450000,
            ])
            ->assertRedirect(route('categories.index', ['month' => $month]));

        $budget = Budget::where('category_id', $cat->id)->where('month', $month)->firstOrFail();
        $this->assertSame(450000, $budget->limit_amount);
    }

    public function test_transactions_sale_transfer_update_delete_and_csv_export(): void
    {
        $this->seed(DatabaseSeeder::class);
        $user = User::where('email', 'rozikin@finbot.local')->firstOrFail();

        $cash = Wallet::where('user_id', $user->id)->where('name', 'Cash / Laci Konter')->firstOrFail();
        $server = Wallet::where('user_id', $user->id)->where('name', 'Saldo Server Pulsa')->firstOrFail();
        $catPulsa = Category::where('user_id', $user->id)->where('name', 'Penjualan Pulsa & Kuota')->firstOrFail();

        $initialCash = $cash->balance;
        $initialServer = $server->balance;

        // 1. Record konter sale: buyer pays Cash +53,000, Server cost -50,300
        $this->actingAs($user)
            ->from('/transactions')
            ->post('/transactions', [
                'scope' => 'konter',
                'type' => 'sale',
                'wallet_id' => $cash->id,
                'target_wallet_id' => $server->id,
                'category_id' => $catPulsa->id,
                'title' => 'Token 50rb Uji Stage 2',
                'amount' => 53000,
                'cost_amount' => 50300,
            ])
            ->assertRedirect('/transactions');

        $cash->refresh();
        $server->refresh();
        $this->assertSame($initialCash + 53000, $cash->balance);
        $this->assertSame($initialServer - 50300, $server->balance);

        $tx = Transaction::where('title', 'Token 50rb Uji Stage 2')->firstOrFail();
        $this->assertSame(2700, $tx->profitAmount());

        // 2. Update sale amounts: selling price 55,000, cost 51,000
        $this->actingAs($user)
            ->put("/transactions/{$tx->id}", [
                'scope' => 'konter',
                'type' => 'sale',
                'wallet_id' => $cash->id,
                'target_wallet_id' => $server->id,
                'category_id' => $catPulsa->id,
                'title' => 'Token 50rb Uji Stage 2 Updated',
                'amount' => 55000,
                'cost_amount' => 51000,
            ])
            ->assertRedirect(route('transactions.index'));

        $cash->refresh();
        $server->refresh();
        $this->assertSame($initialCash + 55000, $cash->balance);
        $this->assertSame($initialServer - 51000, $server->balance);

        // 3. Export CSV includes the updated transaction
        $csvResponse = $this->actingAs($user)->get('/transactions/export?scope=konter');
        $csvResponse->assertStatus(200);
        $this->assertStringContainsString('text/csv', (string) $csvResponse->headers->get('content-type'));
        $this->assertStringContainsString('Token 50rb Uji Stage 2 Updated', $csvResponse->streamedContent());

        // 4. Delete transaction reverts wallet balances back to exact initial values
        $this->actingAs($user)
            ->from('/transactions')
            ->delete("/transactions/{$tx->id}")
            ->assertRedirect('/transactions');

        $cash->refresh();
        $server->refresh();
        $this->assertSame($initialCash, $cash->balance);
        $this->assertSame($initialServer, $server->balance);
    }
}
