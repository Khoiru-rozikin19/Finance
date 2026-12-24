<?php

namespace Tests\Feature;

use App\Models\Debt;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use App\Services\AiDatabaseToolsService;
use App\Services\ProductImportService;
use App\Services\WhatsappBotService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class StageFourProductsAndDebtsTest extends TestCase
{
    use RefreshDatabase;

    private function seedDemo(): array
    {
        $this->seed(DatabaseSeeder::class);
        $user = User::where('email', 'rozikin@finbot.local')->firstOrFail();

        return [
            'user' => $user,
            'bca' => $user->wallets()->where('name', 'Bank BCA')->firstOrFail(),
            'dana' => $user->wallets()->where('name', 'DANA & GoPay')->firstOrFail(),
            'cash' => $user->wallets()->where('name', 'Cash / Laci Konter')->firstOrFail(),
            'server' => $user->wallets()->where('is_server_balance', true)->firstOrFail(),
        ];
    }

    public function test_pdf_text_parser_handles_categories_negative_cashback_and_merged_codes(): void
    {
        $sample = <<<'TXT'
  Daftar Harga
Axis
A5	Axis 5.000	Rp 5.859
Telkomsel
S15	Telkomsel 15.000	Rp 14.875
UMR68Kuota Umroh 68GB Arab 17 Hari	Rp 514.500
UVTJSR4228(Zona 1) Act Vocer 12GB 28 Hari	Rp 96.800
TDKS8H30V8,5GB + 100 Mnt + VIU 30 Hari	Rp 60.250
Tagihan PLN
BPLA4500	Bayar Tagihan Listrik	Rp -2.500
CPLA	Cek Tagihan Listrik	Rp 0
Powered by TCPDF (www.tcpdf.org)
TXT;

        $importer = app(ProductImportService::class);
        [$rows, $skipped] = $importer->parsePdfText($sample);

        $this->assertSame(0, $skipped);
        $this->assertCount(7, $rows);

        $byCode = collect($rows)->keyBy('server_code');
        $this->assertSame('Axis', $byCode['A5']['category_group']);
        $this->assertSame(5859, $byCode['A5']['cost_price']);
        $this->assertSame('Telkomsel', $byCode['S15']['category_group']);
        $this->assertSame(14875, $byCode['S15']['cost_price']);
        $this->assertSame(514500, $byCode['UMR68']['cost_price']);
        $this->assertSame(96800, $byCode['UVTJSR4228']['cost_price']);
        $this->assertSame(60250, $byCode['TDKS8H30V']['cost_price']);
        $this->assertSame(-2500, $byCode['BPLA4500']['cost_price']);
        $this->assertSame(0, $byCode['CPLA']['cost_price']);
    }

    public function test_user_can_search_edit_custom_code_and_bulk_markup_products(): void
    {
        ['user' => $user] = $this->seedDemo();

        $p1 = Product::create([
            'user_id' => $user->id,
            'server_code' => 'S15',
            'category_group' => 'Telkomsel',
            'name' => 'Telkomsel 15.000',
            'cost_price' => 14875,
        ]);
        $p2 = Product::create([
            'user_id' => $user->id,
            'server_code' => 'A5',
            'category_group' => 'Axis',
            'name' => 'Axis 5.000',
            'cost_price' => 5859,
        ]);

        // Edit S15 -> custom code T15 & sell_price 17000
        $this->actingAs($user)
            ->put(route('products.update', $p1), [
                'custom_code' => 't15',
                'category_group' => 'Telkomsel',
                'name' => 'Telkomsel 15.000',
                'cost_price' => 14875,
                'sell_price' => 17000,
            ])
            ->assertRedirect();

        $p1->refresh();
        $this->assertSame('T15', $p1->custom_code);
        $this->assertSame(17000, $p1->sell_price);

        // Bulk markup Axis +2000 rounded up to nearest 500 -> ceil((5859+2000)/500)*500 = 8000
        $this->actingAs($user)
            ->post(route('products.bulkMarkup'), [
                'category_group' => 'Axis',
                'markup_amount' => 2000,
                'round_to' => '500',
                'only_unpriced' => '1',
            ])
            ->assertRedirect();

        $p2->refresh();
        $this->assertSame(8000, $p2->sell_price);

        // Search page & live JSON search
        $this->actingAs($user)
            ->get(route('products.index', ['q' => 'T15']))
            ->assertOk()
            ->assertSee('Telkomsel 15.000')
            ->assertDontSee('>A5<', false);

        $this->actingAs($user)
            ->getJson(route('products.search', ['q' => 't15']))
            ->assertOk()
            ->assertJsonPath('products.0.server_code', 'S15')
            ->assertJsonPath('products.0.sell_price', 17000);
    }

    public function test_jual_pulsa_modal_masuk_ke_dana_calculates_exact_profit(): void
    {
        ['user' => $user, 'dana' => $dana, 'server' => $server] = $this->seedDemo();
        $initialDana = $dana->balance;
        $initialServer = $server->balance;

        $bot = app(WhatsappBotService::class);
        $res = $bot->handleIncomingMessage($user, '628111111111', 'Jual pulsa modal 20500 masuk ke dana 23000');

        $this->assertSame('processed', $res['status']);
        $tx = $res['transaction'];
        $this->assertNotNull($tx);
        $this->assertSame('sale', $tx->type);
        $this->assertSame(23000, $tx->amount);
        $this->assertSame(20500, $tx->cost_amount);
        $this->assertSame(2500, $tx->profitAmount());
        $this->assertSame($dana->id, $tx->wallet_id);
        $this->assertSame($server->id, $tx->target_wallet_id);

        $this->assertSame($initialDana + 23000, $dana->fresh()->balance);
        $this->assertSame($initialServer - 20500, $server->fresh()->balance);
    }

    public function test_incomplete_jual_modal_hutang_without_sell_price_is_safely_rejected(): void
    {
        ['user' => $user, 'server' => $server] = $this->seedDemo();
        $initialServer = $server->balance;

        $bot = app(WhatsappBotService::class);
        $res = $bot->handleIncomingMessage($user, '628111111111', 'jual pulsa modal 15200 masuk ke hutang dimas');

        $this->assertSame('failed', $res['status']);
        $this->assertNull($res['transaction']);
        $this->assertStringContainsString('harga jual', mb_strtolower($res['reply']));
        $this->assertSame($initialServer, $server->fresh()->balance);
        $this->assertSame(0, Debt::where('user_id', $user->id)->count());
    }

    public function test_product_code_sale_with_auto_created_debtor_dimas_and_separate_dashboard_balance(): void
    {
        ['user' => $user, 'cash' => $cash, 'server' => $server] = $this->seedDemo();
        $server->update(['aliases' => array_values(array_unique(array_merge($server->aliases ?? [], ['ok'])))]);

        Product::create([
            'user_id' => $user->id,
            'server_code' => 'S15',
            'custom_code' => 'T15',
            'category_group' => 'Telkomsel',
            'name' => 'Telkomsel 15.000',
            'cost_price' => 14875,
            'sell_price' => 17000,
        ]);

        $totalRealBefore = (int) $user->wallets()->where('is_active', true)->sum('balance');
        $serverBefore = $server->balance;
        $cashBefore = $cash->balance;

        $bot = app(WhatsappBotService::class);
        $res = $bot->handleIncomingMessage($user, '628111111111', 'jual t15 hutang dimas');

        $this->assertSame('processed', $res['status']);
        $tx = $res['transaction'];
        $this->assertNotNull($tx);
        $this->assertSame('sale', $tx->type);
        $this->assertSame(17000, $tx->amount);
        $this->assertSame(14875, $tx->cost_amount);
        $this->assertSame(17000, $tx->debt_amount);
        $this->assertSame(2125, $tx->profitAmount());
        $this->assertNull($tx->wallet_id);

        // Server decreases by cost; cash does NOT increase because customer hasn't paid!
        $this->assertSame($serverBefore - 14875, $server->fresh()->balance);
        $this->assertSame($cashBefore, $cash->fresh()->balance);

        // Debt auto-created for Dimas
        $debt = Debt::where('user_id', $user->id)->where('normalized_name', 'dimas')->first();
        $this->assertNotNull($debt);
        $this->assertSame('Dimas', $debt->debtor_name);
        $this->assertSame(17000, $debt->remaining_amount);
        $this->assertSame('unpaid', $debt->status);

        // Dashboard Total Saldo Nyata = totalRealBefore - 14875 (excludes unpaid debt 17000)
        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Rp '.number_format($totalRealBefore - 14875, 0, ',', '.'))
            ->assertSee('Piutang pelanggan (terpisah): Rp 17.000');
    }

    public function test_multi_wallet_split_payment_plus_debt_and_fifo_repayment(): void
    {
        ['user' => $user, 'bca' => $bca, 'dana' => $dana, 'cash' => $cash, 'server' => $server] = $this->seedDemo();

        $cashBefore = $cash->balance;
        $danaBefore = $dana->balance;
        $bcaBefore = $bca->balance;
        $serverBefore = $server->balance;

        $bot = app(WhatsappBotService::class);

        // 3 destinations: Cash +15k, DANA +10k, Hutang Dimas +28k (= 53k total jual, modal 50.250)
        $sale = $bot->handleIncomingMessage(
            $user,
            '628111111111',
            'jual pulsa 50rb modal 50250 jual 53000 bayar cash 15rb dana 10rb sisanya hutang dimas'
        );

        $this->assertSame('processed', $sale['status']);
        $tx = $sale['transaction'];
        $this->assertSame(53000, $tx->amount);
        $this->assertSame(50250, $tx->cost_amount);
        $this->assertSame(28000, $tx->debt_amount);
        $this->assertSame(2750, $tx->profitAmount());

        $this->assertSame($cashBefore + 15000, $cash->fresh()->balance);
        $this->assertSame($danaBefore + 10000, $dana->fresh()->balance);
        $this->assertSame($serverBefore - 50250, $server->fresh()->balance);

        // Verify check debt command
        $cek = $bot->handleIncomingMessage($user, '628111111111', 'cek hutang');
        $this->assertSame('command', $cek['status']);
        $this->assertStringContainsString('Dimas', $cek['reply']);
        $this->assertStringContainsString('28.000', $cek['reply']);

        // Partial then full repayment via WA
        $pay1 = $bot->handleIncomingMessage($user, '628111111111', 'dimas bayar hutang 10rb ke bca');
        $this->assertSame('command', $pay1['status']);
        $this->assertSame($bcaBefore + 10000, $bca->fresh()->balance);
        $this->assertStringContainsString('18.000', $pay1['reply']);

        $pay2 = $bot->handleIncomingMessage($user, '628111111111', 'dimas bayar hutang 18rb ke bca');
        $this->assertSame('command', $pay2['status']);
        $this->assertSame($bcaBefore + 28000, $bca->fresh()->balance);
        $this->assertStringContainsString('LUNAS', $pay2['reply']);

        $debt = Debt::where('transaction_id', $tx->id)->firstOrFail();
        $this->assertSame('paid', $debt->status);
        $this->assertSame(0, $debt->remaining_amount);
    }

    public function test_web_transaction_form_supports_split_wallet_and_debt_and_reverts_cleanly(): void
    {
        ['user' => $user, 'cash' => $cash, 'dana' => $dana, 'server' => $server] = $this->seedDemo();

        $cashBefore = $cash->balance;
        $danaBefore = $dana->balance;
        $serverBefore = $server->balance;

        $this->actingAs($user)
            ->post(route('transactions.store'), [
                'scope' => 'konter',
                'type' => 'sale',
                'title' => 'Pulsa XL 50rb Budi',
                'wallet_id' => $cash->id,
                'split_wallet_id' => $dana->id,
                'split_amount' => 10000,
                'target_wallet_id' => $server->id,
                'amount' => 53000,
                'cost_amount' => 50250,
                'debt_amount' => 28000,
                'debtor_name' => 'Budi',
            ])
            ->assertRedirect();

        $tx = Transaction::latest('id')->firstOrFail();
        $this->assertSame(28000, $tx->debt_amount);
        $this->assertSame($cashBefore + 15000, $cash->fresh()->balance);
        $this->assertSame($danaBefore + 10000, $dana->fresh()->balance);
        $this->assertSame($serverBefore - 50250, $server->fresh()->balance);

        $debt = Debt::where('transaction_id', $tx->id)->firstOrFail();
        $this->assertSame('Budi', $debt->debtor_name);

        // Delete transaction -> all balances revert & debt disappears
        $this->actingAs($user)
            ->delete(route('transactions.destroy', $tx))
            ->assertRedirect();

        $this->assertSame($cashBefore, $cash->fresh()->balance);
        $this->assertSame($danaBefore, $dana->fresh()->balance);
        $this->assertSame($serverBefore, $server->fresh()->balance);
        $this->assertNull(Debt::find($debt->id));
    }

    public function test_ai_database_tools_support_search_products_and_debts(): void
    {
        ['user' => $user, 'bca' => $bca] = $this->seedDemo();

        Product::create([
            'user_id' => $user->id,
            'server_code' => 'A5',
            'custom_code' => 'AX5',
            'category_group' => 'Axis',
            'name' => 'Axis 5.000',
            'cost_price' => 5859,
            'sell_price' => 8000,
        ]);

        Debt::create([
            'user_id' => $user->id,
            'type' => 'receivable',
            'debtor_name' => 'Rudi',
            'normalized_name' => 'rudi',
            'total_amount' => 20000,
            'paid_amount' => 0,
            'remaining_amount' => 20000,
            'status' => 'unpaid',
        ]);

        $tools = app(AiDatabaseToolsService::class);

        $searchRes = $tools->execute($user, 'search_products', ['query' => 'ax5'], allowWrites: false);
        $this->assertTrue($searchRes['ok']);
        $this->assertSame('A5', $searchRes['products'][0]['server_code']);

        $debtsRes = $tools->execute($user, 'list_debts', ['status' => 'open'], allowWrites: false);
        $this->assertTrue($debtsRes['ok']);
        $this->assertSame(20000, $debtsRes['total_receivable_open']);

        // Blocked in read-only mode
        $blocked = $tools->execute($user, 'record_debt_payment', ['debtor_name' => 'Rudi', 'amount' => 10000], allowWrites: false);
        $this->assertFalse($blocked['ok']);

        // Allowed in write mode
        $bcaBefore = $bca->balance;
        $paid = $tools->execute($user, 'record_debt_payment', [
            'debtor_name' => 'Rudi',
            'amount' => 20000,
            'wallet_name' => 'bca',
        ], allowWrites: true);

        $this->assertTrue($paid['ok']);
        $this->assertSame(0, $paid['remaining_after']);
        $this->assertSame($bcaBefore + 20000, $bca->fresh()->balance);
    }

    public function test_tarik_tunai_from_cash_to_bca_with_admin_fee_calculates_exact_profit(): void
    {
        ['user' => $user, 'bca' => $bca, 'cash' => $cash] = $this->seedDemo();

        $cashBefore = $cash->balance;
        $bcaBefore = $bca->balance;

        $bot = app(WhatsappBotService::class);
        $res = $bot->handleIncomingMessage($user, '628111111111', 'Tarik tunai 50rb dari cash ke bca admin 5rb');

        $this->assertSame('processed', $res['status']);
        $tx = $res['transaction'];
        $this->assertSame('sale', $tx->type);
        $this->assertSame(50000, $tx->cost_amount);
        $this->assertSame(55000, $tx->amount);
        $this->assertSame(5000, $tx->profitAmount());
        $this->assertSame($cashBefore - 50000, $cash->fresh()->balance);
        $this->assertSame($bcaBefore + 55000, $bca->fresh()->balance);
    }

    public function test_debts_web_crud_and_partial_payment_updates_wallet_balance(): void
    {
        ['user' => $user, 'cash' => $cash] = $this->seedDemo();
        $cashBefore = $cash->balance;

        $this->actingAs($user)
            ->get(route('debts.index'))
            ->assertOk();

        $this->actingAs($user)
            ->post(route('debts.store'), [
                'type' => 'receivable',
                'debtor_name' => 'Andi Konter',
                'total_amount' => 30000,
                'notes' => 'Kasbon voucher data',
            ])
            ->assertRedirect();

        $debt = Debt::where('debtor_name', 'Andi Konter')->firstOrFail();
        $this->assertSame(30000, $debt->remaining_amount);

        $this->actingAs($user)
            ->post(route('debts.pay', $debt), [
                'amount' => 15000,
                'wallet_id' => $cash->id,
                'notes' => 'Cicilan pertama',
            ])
            ->assertRedirect();

        $debt->refresh();
        $this->assertSame('partial', $debt->status);
        $this->assertSame(15000, $debt->remaining_amount);
        $this->assertSame($cashBefore + 15000, $cash->fresh()->balance);
    }

    public function test_ai_first_mode_handles_budi_hutang_cfc_without_rule_misparse(): void
    {
        ['user' => $user, 'server' => $server] = $this->seedDemo();

        Product::create([
            'user_id' => $user->id,
            'server_code' => 'XLCFC15',
            'custom_code' => 'CFC',
            'category_group' => 'XL',
            'name' => 'XL Xtra Conference 15GB 7 Hari',
            'cost_price' => 10550,
            'sell_price' => 18000,
        ]);

        $user->whatsappSetting->update([
            'ai_mode' => 'finance',
            'ai_enabled' => true,
            'ai_provider' => 'gemini',
            'ai_model' => 'gemini-3.5-flash-lite',
            'ai_api_key' => 'AQ.TestAiFirstKey',
        ]);

        $serverBefore = $server->balance;

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent?key=AQ.TestAiFirstKey' => Http::sequence()
                ->push([
                    'candidates' => [[
                        'content' => [
                            'role' => 'model',
                            'parts' => [[
                                'functionCall' => [
                                    'name' => 'search_products',
                                    'args' => ['query' => 'cfc'],
                                ],
                            ]],
                        ],
                    ]],
                ], 200)
                ->push([
                    'candidates' => [[
                        'content' => [
                            'role' => 'model',
                            'parts' => [[
                                'functionCall' => [
                                    'name' => 'create_transaction',
                                    'args' => [
                                        'scope' => 'konter',
                                        'type' => 'sale',
                                        'product_code' => 'cfc',
                                        'title' => 'CFC · XL Xtra Conference 15GB 7 Hari (Hutang Budi)',
                                        'amount' => 18000,
                                        'debt_amount' => 18000,
                                        'debtor_name' => 'Budi',
                                    ],
                                ],
                            ]],
                        ],
                    ]],
                ], 200)
                ->push([
                    'candidates' => [[
                        'content' => [
                            'role' => 'model',
                            'parts' => [[
                                'text' => '✅ Tercatat via AI! Penjualan CFC Rp 18.000 (modal Rp 10.550) masuk piutang Budi.',
                            ]],
                        ],
                    ]],
                ], 200),
        ]);

        $bot = app(WhatsappBotService::class);
        $res = $bot->handleIncomingMessage($user, '628111111111', 'budi hutang cfc');

        Http::assertSent(function ($request) {
            $sys = (string) data_get($request->data(), 'system_instruction.parts.0.text', '');

            return str_contains($sys, 'Kin') && str_contains($sys, 'JANGAN memakai panggilan lain');
        });

        $this->assertSame('processed', $res['status']);
        $tx = $res['transaction'];
        $this->assertNotNull($tx);
        $this->assertSame('wa_ai', $tx->source);
        $this->assertSame(10550, $tx->cost_amount);
        $this->assertSame(18000, $tx->amount);
        $this->assertSame(7450, $tx->profitAmount());
        $this->assertSame($server->id, $tx->target_wallet_id);
        $this->assertSame($serverBefore - 10550, $server->fresh()->balance);

        // Must register Budi as debtor, NEVER Cfc!
        $this->assertDatabaseHas('debts', [
            'user_id' => $user->id,
            'debtor_name' => 'Budi',
            'remaining_amount' => 18000,
        ]);
        $this->assertDatabaseMissing('debts', ['debtor_name' => 'Cfc']);

        // Guardrail: tool blocks manual sale if cost_amount <= 0 without product_code
        $tools = app(AiDatabaseToolsService::class);
        $rejected = $tools->execute($user, 'create_transaction', [
            'scope' => 'konter',
            'type' => 'sale',
            'title' => 'Pulsa 20k',
            'amount' => 20000,
            'cost_amount' => 0,
            'debt_amount' => 20000,
            'debtor_name' => 'Budi',
        ], allowWrites: true);
        $this->assertFalse($rejected['ok']);
    }

    public function test_ai_can_reset_all_transactions_debts_and_wallet_balances_in_one_call(): void
    {
        ['user' => $user] = $this->seedDemo();

        Debt::create([
            'user_id' => $user->id,
            'type' => 'receivable',
            'debtor_name' => 'Budi',
            'normalized_name' => 'budi',
            'total_amount' => 20000,
            'paid_amount' => 0,
            'remaining_amount' => 20000,
            'status' => 'unpaid',
        ]);

        $tools = app(AiDatabaseToolsService::class);

        // Must reject if confirm != true
        $denied = $tools->execute($user, 'reset_financial_data', [
            'clear_transactions' => true,
            'clear_debts' => true,
            'reset_wallets_balance' => 100000,
            'confirm' => false,
        ], allowWrites: true);
        $this->assertFalse($denied['ok']);

        // Execute atomic reset with confirm: true
        $res = $tools->execute($user, 'reset_financial_data', [
            'clear_transactions' => true,
            'clear_debts' => true,
            'reset_wallets_balance' => 100000,
            'confirm' => true,
        ], allowWrites: true);

        $this->assertTrue($res['ok']);
        $this->assertSame(0, Transaction::where('user_id', $user->id)->count());
        $this->assertSame(0, Debt::where('user_id', $user->id)->count());

        foreach ($user->wallets()->where('is_active', true)->get() as $w) {
            $this->assertSame(100000, $w->balance);
        }
    }

    public function test_bulk_delete_products_by_category_and_all_while_preserving_transactions(): void
    {
        ['user' => $user, 'cash' => $cash, 'server' => $server] = $this->seedDemo();
        $server->update(['aliases' => array_values(array_unique(array_merge($server->aliases ?? [], ['ok'])))]);

        $pAxis = Product::create([
            'user_id' => $user->id,
            'server_code' => 'A5',
            'category_group' => 'Axis',
            'name' => 'Axis 5.000',
            'cost_price' => 5859,
        ]);
        $pTselCustom = Product::create([
            'user_id' => $user->id,
            'server_code' => 'S15',
            'custom_code' => 'T15',
            'category_group' => 'Telkomsel',
            'name' => 'Telkomsel 15.000',
            'cost_price' => 14875,
            'sell_price' => 17000,
        ]);
        Product::create([
            'user_id' => $user->id,
            'server_code' => 'S25',
            'category_group' => 'Telkomsel',
            'name' => 'Telkomsel 25.000',
            'cost_price' => 24800,
        ]);

        // Record a transaction linked to S15
        $tx = app(\App\Services\LedgerService::class)->recordTransaction($user, [
            'scope' => 'konter',
            'type' => 'sale',
            'product_id' => $pTselCustom->id,
            'title' => 'T15 · Telkomsel 15.000',
            'amount' => 17000,
            'cost_amount' => 14875,
            'wallet_id' => $cash->id,
            'target_wallet_id' => $server->id,
        ]);

        // 1. Delete only Axis category
        $this->actingAs($user)
            ->delete(route('products.bulkDestroy'), ['target_category' => 'Axis'])
            ->assertRedirect(route('products.index'));

        $this->assertDatabaseMissing('products', ['id' => $pAxis->id]);
        $this->assertSame(2, Product::where('user_id', $user->id)->count());

        // 2. Delete Telkomsel with preserve_custom=1 -> keeps T15, deletes S25
        $this->actingAs($user)
            ->delete(route('products.bulkDestroy'), [
                'target_category' => 'Telkomsel',
                'preserve_custom' => '1',
            ])
            ->assertRedirect(route('products.index'));

        $this->assertSame(1, Product::where('user_id', $user->id)->count());
        $this->assertDatabaseHas('products', ['id' => $pTselCustom->id]);

        // 3. Delete __ALL__ without preserve_custom -> deletes everything, transaction stays safe!
        $this->actingAs($user)
            ->delete(route('products.bulkDestroy'), ['target_category' => '__ALL__'])
            ->assertRedirect(route('products.index'));

        $this->assertSame(0, Product::where('user_id', $user->id)->count());
        $this->assertDatabaseHas('transactions', ['id' => $tx->id, 'amount' => 17000, 'cost_amount' => 14875]);
        $this->assertNull($tx->fresh()->product_id);
    }

    public function test_checkbox_selected_products_can_be_deleted_individually_and_renders_html5_form_checkboxes(): void
    {
        ['user' => $user] = $this->seedDemo();

        $p1 = Product::create(['user_id' => $user->id, 'server_code' => 'C1', 'category_group' => 'Axis', 'name' => 'Produk C1', 'cost_price' => 5000]);
        $p2 = Product::create(['user_id' => $user->id, 'server_code' => 'C2', 'category_group' => 'Axis', 'name' => 'Produk C2', 'cost_price' => 6000]);
        $p3 = Product::create(['user_id' => $user->id, 'server_code' => 'C3', 'category_group' => 'Axis', 'name' => 'Produk C3', 'cost_price' => 7000]);

        $this->actingAs($user)
            ->get(route('products.index'))
            ->assertOk()
            ->assertSee('form="products-selected-delete-form"', false)
            ->assertSee('name="product_ids[]"', false);

        $this->actingAs($user)
            ->delete(route('products.bulkDestroy'), [
                'product_ids' => [$p1->id, $p3->id],
            ])
            ->assertRedirect(route('products.index'));

        $this->assertDatabaseMissing('products', ['id' => $p1->id]);
        $this->assertDatabaseHas('products', ['id' => $p2->id]);
        $this->assertDatabaseMissing('products', ['id' => $p3->id]);
    }

    public function test_ai_tools_can_update_product_sell_price_custom_code_and_bulk_markup(): void
    {
        ['user' => $user] = $this->seedDemo();

        $prod = Product::create([
            'user_id' => $user->id,
            'server_code' => 'S15',
            'custom_code' => 'T15',
            'category_group' => 'Telkomsel',
            'name' => 'Telkomsel 15.000',
            'cost_price' => 14875,
            'sell_price' => 17000,
        ]);
        $ax = Product::create([
            'user_id' => $user->id,
            'server_code' => 'A5',
            'category_group' => 'Axis',
            'name' => 'Axis 5.000',
            'cost_price' => 5859,
        ]);

        $tools = app(AiDatabaseToolsService::class);

        // Blocked in read-only chat mode
        $blocked = $tools->execute($user, 'update_product', [
            'product_code' => 't15',
            'sell_price' => 18000,
        ], allowWrites: false);
        $this->assertFalse($blocked['ok']);

        // Allowed in finance write mode: update sell_price & custom_code
        $res = $tools->execute($user, 'update_product', [
            'product_code' => 't15',
            'sell_price' => 18000,
            'custom_code' => 'tsel15',
        ], allowWrites: true);

        $this->assertTrue($res['ok']);
        $this->assertSame(18000, $res['sell_price']);
        $this->assertSame('TSEL15', $res['custom_code']);
        $this->assertSame(3125, $res['margin']);

        // Bulk update category via AI tool
        $bulkRes = $tools->execute($user, 'bulk_update_product_prices', [
            'category_group' => 'axis',
            'markup_amount' => 2000,
            'round_to' => 500,
            'only_unpriced' => true,
        ], allowWrites: true);

        $this->assertTrue($bulkRes['ok']);
        $this->assertSame('Axis', $bulkRes['category_group']);
        $this->assertSame(1, $bulkRes['updated_count']);
        $this->assertSame(8000, $ax->fresh()->sell_price);

        // Passing explicit nulls (as Groq gpt-oss-20b does) must NOT wipe custom_code
        $nullArgsRes = $tools->execute($user, 'update_product', [
            'product_code' => 'TSEL15',
            'sell_price' => 18500,
            'cost_price' => null,
            'custom_code' => null,
            'name' => null,
        ], allowWrites: true);
        $this->assertTrue($nullArgsRes['ok']);
        $this->assertSame('TSEL15', $prod->fresh()->custom_code);
        $this->assertSame(18500, $prod->fresh()->sell_price);

        // Nominal-based bulk update with min_base >= 60k ("untung 5k dari nominal pulsa mulai 60k")
        $s50 = Product::create(['user_id' => $user->id, 'server_code' => 'S50', 'category_group' => 'Telkomsel', 'name' => 'Telkomsel 50.000', 'cost_price' => 49500]);
        $s60 = Product::create(['user_id' => $user->id, 'server_code' => 'S60', 'category_group' => 'Telkomsel', 'name' => 'Telkomsel 60.000', 'cost_price' => 59100]);
        $s100 = Product::create(['user_id' => $user->id, 'server_code' => 'S100', 'category_group' => 'Telkomsel', 'name' => 'Telkomsel 100.000', 'cost_price' => 98200]);

        $nominalBulk = $tools->execute($user, 'bulk_update_product_prices', [
            'category_group' => 'Telkomsel',
            'base_on' => 'nominal',
            'min_base' => 60000,
            'markup_amount' => 5000,
            'round_to' => 0,
            'only_unpriced' => false,
        ], allowWrites: true);

        $this->assertTrue($nominalBulk['ok']);
        $this->assertSame(2, $nominalBulk['updated_count']); // S60 & S100 only (S50 untouched, TSEL15 < 60k untouched)
        $this->assertNull($s50->fresh()->sell_price);
        $this->assertSame(65000, $s60->fresh()->sell_price);
        $this->assertSame(105000, $s100->fresh()->sell_price);

        // Batch update 2 specific items in 1 tool call
        $batch = $tools->execute($user, 'batch_update_products', [
            'items' => [
                ['product_code' => 'S50', 'sell_price' => 53000],
                ['product_code' => 'A5', 'sell_price' => 8500],
            ],
        ], allowWrites: true);
        $this->assertTrue($batch['ok']);
        $this->assertSame(2, $batch['updated_count']);
        $this->assertSame(53000, $s50->fresh()->sell_price);
        $this->assertSame(8500, $ax->fresh()->sell_price);
    }

    public function test_gemini_empty_function_call_args_serializes_as_json_object_not_list(): void
    {
        ['user' => $user] = $this->seedDemo();

        $user->whatsappSetting->update([
            'ai_mode' => 'finance',
            'ai_enabled' => true,
            'ai_provider' => 'gemini',
            'ai_model' => 'gemini-3.5-flash-lite',
            'ai_api_key' => 'AQ.TestEmptyArgs',
        ]);

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent?key=AQ.TestEmptyArgs' => Http::sequence()
                ->push([
                    'candidates' => [[
                        'content' => [
                            'role' => 'model',
                            'parts' => [[
                                'functionCall' => [
                                    'name' => 'get_wallets',
                                    'args' => new \stdClass,
                                ],
                            ]],
                        ],
                    ]],
                ], 200)
                ->push([
                    'candidates' => [[
                        'content' => [
                            'role' => 'model',
                            'parts' => [[
                                'text' => 'Siap Kin, dompet aman!',
                            ]],
                        ],
                    ]],
                ], 200),
        ]);

        $bot = app(WhatsappBotService::class);
        $res = $bot->handleIncomingMessage($user, '628111111111', 'Jual pulsa Telkomsel 10k cash');

        $this->assertStringContainsString('dompet aman', $res['reply']);

        // Second HTTP request echoing model's get_wallets call MUST encode `"args":{}` not `"args":[]`
        $recorded = Http::recorded();
        $this->assertCount(2, $recorded);
        $secondBody = $recorded[1][0]->body();
        $this->assertStringContainsString('"args":{}', $secondBody);
        $this->assertStringNotContainsString('"args":[]', $secondBody);
    }

    public function test_record_debt_payment_tool_rejects_missing_wallet_instead_of_guessing_cash(): void
    {
        ['user' => $user] = $this->seedDemo();

        Debt::create([
            'user_id' => $user->id,
            'type' => 'receivable',
            'debtor_name' => 'Budi',
            'normalized_name' => 'budi',
            'total_amount' => 10000,
            'paid_amount' => 0,
            'remaining_amount' => 10000,
            'status' => 'unpaid',
        ]);

        $tools = app(AiDatabaseToolsService::class);
        $res = $tools->execute($user, 'record_debt_payment', [
            'debtor_name' => 'Budi',
            'amount' => 6000,
        ], allowWrites: true);

        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('Dompet penerima', $res['error']);
        $this->assertSame(10000, Debt::where('user_id', $user->id)->firstOrFail()->remaining_amount);
    }

    public function test_cash_loan_via_create_debt_deducts_cash_and_reverts_cleanly_on_delete(): void
    {
        ['user' => $user, 'cash' => $cash] = $this->seedDemo();
        $cashBefore = $cash->balance;
        $tools = app(AiDatabaseToolsService::class);

        // Guardrail: create_transaction rejects expense with debt_amount > 0 so AI must use create_debt
        $badTx = $tools->execute($user, 'create_transaction', [
            'scope' => 'pribadi',
            'type' => 'expense',
            'title' => 'Toso pinjam cash',
            'amount' => 105000,
            'debt_amount' => 105000,
            'debtor_name' => 'Toso',
            'wallet_name' => 'cash',
        ], allowWrites: true);
        $this->assertFalse($badTx['ok']);
        $this->assertStringContainsString('create_debt', $badTx['error']);

        // Record cash loan using create_debt -> Cash MUST drop by 105,000 immediately
        $loan = $tools->execute($user, 'create_debt', [
            'type' => 'receivable',
            'debtor_name' => 'Toso',
            'amount' => 105000,
            'wallet_name' => 'cash',
            'notes' => 'Pinjam uang tunai',
        ], allowWrites: true);

        $this->assertTrue($loan['ok']);
        $this->assertSame($cashBefore, $loan['wallet_balance_before']);
        $this->assertSame($cashBefore - 105000, $loan['wallet_balance_after']);
        $this->assertSame($cashBefore - 105000, $cash->fresh()->balance);

        // Partial repayment 25k -> Cash increases +25k, remaining 80k
        $pay = $tools->execute($user, 'record_debt_payment', [
            'debtor_name' => 'Toso',
            'amount' => 25000,
            'wallet_name' => 'cash',
        ], allowWrites: true);
        $this->assertTrue($pay['ok']);
        $this->assertSame($cashBefore - 80000, $cash->fresh()->balance);

        // Delete remaining debt -> restores remaining 80k back to original Cash!
        $del = $tools->execute($user, 'delete_debt', ['debt_id' => $loan['debt_id']], allowWrites: true);
        $this->assertTrue($del['ok']);
        $this->assertSame($cashBefore, $cash->fresh()->balance);

        // Also verify web form /debts with wallet_id deducts Cash cleanly
        $this->actingAs($user)
            ->post(route('debts.store'), [
                'type' => 'receivable',
                'debtor_name' => 'Bik Mar',
                'total_amount' => 198000,
                'wallet_id' => $cash->id,
                'notes' => 'Pinjam tunai',
            ])
            ->assertRedirect(route('debts.index'));

        $this->assertSame($cashBefore - 198000, $cash->fresh()->balance);
    }

    public function test_realized_vs_pending_debt_profit_and_update_debt_without_wallet_mutation(): void
    {
        ['user' => $user, 'cash' => $cash, 'server' => $server] = $this->seedDemo();
        $server->update(['aliases' => array_values(array_unique(array_merge($server->aliases ?? [], ['ok'])))]);
        $tools = app(AiDatabaseToolsService::class);
        $baselineSummary = $tools->execute($user, 'get_financial_summary', [], allowWrites: false);
        $baseRealized = $baselineSummary['konter']['laba_kotor_penjualan_lunas'];
        $basePending = $baselineSummary['konter']['potensi_laba_masih_piutang'];
        $baseNet = $baselineSummary['konter']['laba_bersih'];
        $serverBefore = $server->balance;
        $cashBefore = $cash->balance;

        // 1. Cash sale: Rp 18,000 - modal Rp 10,550 = Rp 7,450 (immediately realized)
        $cashSale = $tools->execute($user, 'create_transaction', [
            'scope' => 'konter',
            'type' => 'sale',
            'title' => 'Jual CFC cash',
            'amount' => 18000,
            'cost_amount' => 10550,
            'wallet_name' => 'cash',
            'target_wallet_name' => 'server',
        ], allowWrites: true);
        $this->assertTrue($cashSale['ok']);

        // 2. Credit (piutang) sale for Vira: 1x CFC Rp 18,000 - modal Rp 10,550 = Rp 7,450 (pending debt)
        $viraSale = $tools->execute($user, 'create_transaction', [
            'scope' => 'konter',
            'type' => 'sale',
            'title' => 'Hutang CFC Vira',
            'amount' => 18000,
            'cost_amount' => 10550,
            'debt_amount' => 18000,
            'debtor_name' => 'Vira',
            'target_wallet_name' => 'server',
        ], allowWrites: true);
        $this->assertTrue($viraSale['ok']);

        $serverAfterSales = $server->fresh()->balance;
        $this->assertSame($serverBefore - 21100, $serverAfterSales);

        // Edit Vira debt to 54,000 (3x CFC, modal 31,650) using update_debt -> MUST NOT touch server balance!
        $edited = $tools->execute($user, 'update_debt', [
            'debtor_name' => 'Vira',
            'new_total_amount' => 54000,
            'new_cost_amount' => 31650,
        ], allowWrites: true);
        $this->assertTrue($edited['ok']);
        $this->assertSame(54000, $edited['remaining_amount']);
        $this->assertTrue($edited['wallet_balances_untouched']);
        $this->assertSame($serverAfterSales, $server->fresh()->balance);
        $this->assertSame($cashBefore + 18000, $cash->fresh()->balance);

        // Check financial summary: realized profit increases by +7,450 ONLY; Vira's 22,350 stays in pending_debt_profit
        $summary = $tools->execute($user, 'get_financial_summary', [], allowWrites: false);
        $this->assertTrue($summary['ok']);
        $this->assertSame($baseRealized + 7450, $summary['konter']['laba_kotor_penjualan_lunas']);
        $this->assertSame($basePending + 22350, $summary['konter']['potensi_laba_masih_piutang']);
        $this->assertSame($baseNet + 7450, $summary['konter']['laba_bersih']);

        // Dashboard shows realized profit = +7,450 and pending = +22,350
        $dashRes = $this->actingAs($user)->get('/?scope=konter');
        $dashRes->assertStatus(200);
        $dashSummary = $dashRes->viewData('summary');
        $this->assertSame($baseNet + 7450, $dashSummary['konter_net_profit']);
        $this->assertSame($basePending + 22350, $dashSummary['sale_pending_debt_profit']);

        // Once Vira pays off 54,000 into Cash -> all +29,800 becomes realized profit!
        $pay = $tools->execute($user, 'record_debt_payment', [
            'debtor_name' => 'Vira',
            'amount' => 54000,
            'wallet_name' => 'cash',
        ], allowWrites: true);
        $this->assertTrue($pay['ok']);

        $afterSummary = $tools->execute($user, 'get_financial_summary', [], allowWrites: false);
        $this->assertSame($baseRealized + 29800, $afterSummary['konter']['laba_kotor_penjualan_lunas']);
        $this->assertSame($basePending, $afterSummary['konter']['potensi_laba_masih_piutang']);
        $this->assertSame($baseNet + 29800, $afterSummary['konter']['laba_bersih']);
        $this->assertSame(54000, $afterSummary['arus_hutang_piutang']['pelunasan_piutang_masuk']);

        // Dashboard and WA rekap command also display debt payments collected in the period
        $dashAfterPay = $this->actingAs($user)->get('/?scope=konter');
        $dashAfterPay->assertStatus(200)
            ->assertSee('Pelunasan piutang masuk: Rp 54.000');
        $this->assertSame(54000, $dashAfterPay->viewData('summary')['receivable_paid_period']);

        $bot = app(\App\Services\WhatsappBotService::class);
        $rekapReply = $bot->handleIncomingMessage($user, $user->whatsapp_number, 'rekap', dryRun: true);
        $this->assertStringContainsString('Pelunasan Piutang Masuk Hari Ini: +Rp 54.000', $rekapReply['reply']);
    }

    public function test_fast_path_shortcuts_and_ai_unbacked_confirmation_guardrail(): void
    {
        ['user' => $user, 'cash' => $cash, 'server' => $server] = $this->seedDemo();
        $server->update(['aliases' => array_values(array_unique(array_merge($server->aliases ?? [], ['ok'])))]);

        $brimo = Wallet::create([
            'user_id' => $user->id,
            'name' => 'Brimo',
            'type' => 'bank',
            'balance' => 5000000,
            'aliases' => ['brimo'],
            'is_server_balance' => false,
            'is_active' => true,
        ]);
        $dana2 = Wallet::create([
            'user_id' => $user->id,
            'name' => 'DANA2',
            'type' => 'ewallet',
            'balance' => 1000000,
            'aliases' => ['dana2', 'd2'],
            'is_server_balance' => false,
            'is_active' => true,
        ]);

        Product::create([
            'user_id' => $user->id,
            'server_code' => 'XDCF3',
            'custom_code' => 'CFC',
            'category_group' => 'XL',
            'name' => 'XL Xtra Conference 15GB 7 Hari',
            'cost_price' => 10550,
            'sell_price' => 18000,
        ]);

        $setting = $user->whatsappSetting()->firstOrCreate(['user_id' => $user->id]);
        $setting->update([
            'ai_mode' => 'finance',
            'ai_provider' => 'gemini',
            'ai_model' => 'gemini-3.5-flash-lite',
            'ai_api_key' => 'AQ.TestFastPathKey',
            'default_server_wallet_id' => $server->id,
        ]);

        $bot = app(\App\Services\WhatsappBotService::class);
        $cashBefore = $cash->balance;
        $serverBefore = $server->balance;

        // 1. Fast-Path should handle all these WITHOUT calling Gemini HTTP at all
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::sequence()
                // Only used at the end for unbacked-confirmation guardrail test
                ->push([
                    'candidates' => [[
                        'content' => ['role' => 'model', 'parts' => [['text' => 'Siap Kin, udah beres dicatat ke Cash ya!']]],
                    ]],
                ], 200)
                ->push([
                    'candidates' => [[
                        'content' => ['role' => 'model', 'parts' => [['text' => 'Eh maaf, uangnya mau dibayar lewat dompet mana nih Kin?']]],
                    ]],
                ], 200),
        ]);

        // 1a. Product shorthand without wallet -> auto-defaults to Cash
        $r1 = $bot->handleIncomingMessage($user, '628111111111', 'jual cfc');
        $this->assertSame('processed', $r1['status']);
        $this->assertSame($cashBefore + 18000, $cash->fresh()->balance);
        $this->assertSame($serverBefore - 10550, $server->fresh()->balance);

        // 1b. Multi-line TF shorthand ("tf brimo 900 910\njs d2 150k 155k\njual d2 15k, 18k") -> 0 AI calls, defaults to Cash!
        $r2 = $bot->handleIncomingMessage($user, '628111111111', "tf brimo 900 910\njs d2 150k 155k\njual d2 15k, 18k");
        $this->assertSame('processed', $r2['status']);
        $this->assertSame(5000000 - 900000, $brimo->fresh()->balance);
        $this->assertSame(1000000 - 150000 - 15000, $dana2->fresh()->balance);
        $this->assertSame($cashBefore + 18000 + 910000 + 155000 + 18000, $cash->fresh()->balance);

        // 1c. Pindah saldo + kasbon + lunas fast-path
        $r3 = $bot->handleIncomingMessage($user, '628111111111', 'pindah 32k cash ke d2');
        $this->assertSame('processed', $r3['status']);
        $this->assertSame(1000000 - 150000 - 15000 + 32000, $dana2->fresh()->balance);

        $r4 = $bot->handleIncomingMessage($user, '628111111111', 'kasbon rijal cfc 15k');
        $this->assertSame('processed', $r4['status']);
        $this->assertDatabaseHas('debts', [
            'user_id' => $user->id,
            'debtor_name' => 'Rijal',
            'remaining_amount' => 15000,
        ]);

        $r5 = $bot->handleIncomingMessage($user, '628111111111', 'rijal lunas brimo');
        $this->assertSame('processed', $r5['status']);
        $this->assertSame(5000000 - 900000 + 15000, $brimo->fresh()->balance);

        // 1d. Unlisted OK wallet sale & kasbon (full and partial DP) -> 0 AI calls!
        $server->refresh();
        $okBefore = $server->balance;
        $dana2Before = $dana2->fresh()->balance;
        $cashBeforeOk = $cash->fresh()->balance;

        $rOkCash = $bot->handleIncomingMessage($user, '628111111111', 'jual ok 23150, 25k');
        $this->assertSame('processed', $rOkCash['status']);
        $this->assertSame($okBefore - 23150, $server->fresh()->balance);
        $this->assertSame($cashBeforeOk + 25000, $cash->fresh()->balance);

        $rKbOk = $bot->handleIncomingMessage($user, '628111111111', 'kasbon siti ok 23150, 25k');
        $this->assertSame('processed', $rKbOk['status']);
        $this->assertSame($okBefore - 23150 - 23150, $server->fresh()->balance);
        $this->assertDatabaseHas('debts', [
            'user_id' => $user->id,
            'debtor_name' => 'Siti',
            'remaining_amount' => 25000,
        ]);

        $rKbDp = $bot->handleIncomingMessage($user, '628111111111', 'kasbon andra ok 23150, 25k dp 10k d2');
        $this->assertSame('processed', $rKbDp['status']);
        $this->assertSame($dana2Before + 10000, $dana2->fresh()->balance);
        $this->assertDatabaseHas('debts', [
            'user_id' => $user->id,
            'debtor_name' => 'Andra',
            'remaining_amount' => 15000,
        ]);

        $rKbProdDp = $bot->handleIncomingMessage($user, '628111111111', 'kasbon dewi cfc dp 10k d2');
        $this->assertSame('processed', $rKbProdDp['status']);
        $this->assertSame($dana2Before + 10000 + 10000, $dana2->fresh()->balance);
        $this->assertDatabaseHas('debts', [
            'user_id' => $user->id,
            'debtor_name' => 'Dewi',
            'remaining_amount' => 8000,
        ]);

        // Bare thousand on DP without 'k' ("kasbon nopa cfc dp 10") -> DP 10,000 defaults to Cash!
        $cashBeforeNopa = $cash->fresh()->balance;
        $rKbBareDp = $bot->handleIncomingMessage($user, '628111111111', 'kasbon nopa cfc dp 10');
        $this->assertSame('processed', $rKbBareDp['status']);
        $this->assertSame($cashBeforeNopa + 10000, $cash->fresh()->balance);
        $this->assertDatabaseHas('debts', [
            'user_id' => $user->id,
            'debtor_name' => 'Nopa',
            'remaining_amount' => 8000,
        ]);

        // Titip uang/saldo ("nopa titip d2 200k" & "nopa titip 200k") -> Hutang Kita (payable) + adds wallet, 0 AI calls!
        $dana2BeforeTitip = $dana2->fresh()->balance;
        $cashBeforeTitip = $cash->fresh()->balance;

        $rTitipWallet = $bot->handleIncomingMessage($user, '628111111111', 'nopa titip d2 200k');
        $this->assertSame('processed', $rTitipWallet['status']);
        $this->assertSame($dana2BeforeTitip + 200000, $dana2->fresh()->balance);
        $this->assertDatabaseHas('debts', [
            'user_id' => $user->id,
            'type' => 'payable',
            'debtor_name' => 'Nopa',
            'remaining_amount' => 200000,
            'wallet_id' => $dana2->id,
        ]);

        $rTitipCash = $bot->handleIncomingMessage($user, '628111111111', 'budi titip 150k');
        $this->assertSame('processed', $rTitipCash['status']);
        $this->assertSame($cashBeforeTitip + 150000, $cash->fresh()->balance);
        $this->assertDatabaseHas('debts', [
            'user_id' => $user->id,
            'type' => 'payable',
            'debtor_name' => 'Budi',
            'remaining_amount' => 150000,
            'wallet_id' => $cash->id,
        ]);

        // Typing "kasbon" neatly lists all open receivables and payables without AI calls
        $kasbonList = $bot->handleIncomingMessage($user, '628111111111', 'kasbon');
        $this->assertSame('command', $kasbonList['status']);
        $this->assertStringContainsString('Piutang Pelanggan', $kasbonList['reply']);
        $this->assertStringContainsString('Hutang Kita', $kasbonList['reply']);
        $this->assertStringContainsString('Siti', $kasbonList['reply']);
        $this->assertStringContainsString('Nopa', $kasbonList['reply']);
        $this->assertStringContainsString('Total Piutang:', $kasbonList['reply']);
        $this->assertStringContainsString('Total Hutang Kita:', $kasbonList['reply']);

        // "beli <item> <amount> [wallet]" defaults to Cash and parses multi-line expenses in fast-path
        $cashBeforeBeli = $cash->fresh()->balance;
        $dana2BeforeBeli = $dana2->fresh()->balance;

        $rBeliCash = $bot->handleIncomingMessage($user, '628111111111', 'beli jajan 5k');
        $this->assertSame('processed', $rBeliCash['status']);
        $this->assertSame($cashBeforeBeli - 5000, $cash->fresh()->balance);
        $this->assertSame('expense', $rBeliCash['transaction']->type);

        $rBeliMulti = $bot->handleIncomingMessage($user, '628111111111', "beli jajan 5k d2\nbeli kopi 12\nbayar wifi 100k\njajan 5k\nparkir 2 d2");
        $this->assertSame('processed', $rBeliMulti['status']);
        $this->assertSame($dana2BeforeBeli - 5000 - 2000, $dana2->fresh()->balance);
        $this->assertSame($cashBeforeBeli - 5000 - 12000 - 100000 - 5000, $cash->fresh()->balance);

        // Cicil & lunas without wallet default to Cash; explicit wallet also supported
        $cashBeforeCicil = $cash->fresh()->balance;
        $dana2BeforeCicil = $dana2->fresh()->balance;

        $rCicilCash = $bot->handleIncomingMessage($user, '628111111111', 'nopa cicil 5');
        $this->assertSame('processed', $rCicilCash['status']);
        $this->assertSame($cashBeforeCicil + 5000, $cash->fresh()->balance);
        $this->assertDatabaseHas('debts', [
            'user_id' => $user->id,
            'debtor_name' => 'Nopa',
            'remaining_amount' => 3000,
        ]);

        $rLunasDefaultCash = $bot->handleIncomingMessage($user, '628111111111', 'nopa lunas');
        $this->assertSame('processed', $rLunasDefaultCash['status']);
        $this->assertSame($cashBeforeCicil + 8000, $cash->fresh()->balance);
        $this->assertDatabaseHas('debts', [
            'user_id' => $user->id,
            'debtor_name' => 'Nopa',
            'remaining_amount' => 0,
            'status' => 'paid',
        ]);

        $rCicilD2 = $bot->handleIncomingMessage($user, '628111111111', 'andra cicil 5k d2');
        $this->assertSame('processed', $rCicilD2['status']);
        $this->assertSame($dana2BeforeCicil + 5000, $dana2->fresh()->balance);

        // Pure loan without profit ("kasbon rina c 20k" & "kasbon edo d2 50") -> deducts wallet, records receivable, 0 sale profit
        $cashBeforeLoan = $cash->fresh()->balance;
        $dana2BeforeLoan = $dana2->fresh()->balance;
        $saleCountBefore = Transaction::where('user_id', $user->id)->where('type', 'sale')->count();

        $rLoanCash = $bot->handleIncomingMessage($user, '628111111111', 'kasbon rina c 20k');
        $this->assertSame('processed', $rLoanCash['status']);
        $this->assertSame($cashBeforeLoan - 20000, $cash->fresh()->balance);
        $this->assertDatabaseHas('debts', [
            'user_id' => $user->id,
            'type' => 'receivable',
            'debtor_name' => 'Rina',
            'remaining_amount' => 20000,
            'wallet_id' => $cash->id,
        ]);

        $rLoanD2 = $bot->handleIncomingMessage($user, '628111111111', 'kasbon edo d2 50');
        $this->assertSame('processed', $rLoanD2['status']);
        $this->assertSame($dana2BeforeLoan - 50000, $dana2->fresh()->balance);
        $this->assertSame($saleCountBefore, Transaction::where('user_id', $user->id)->where('type', 'sale')->count());

        // Rina repays via "rina lunas" -> Cash returns to cashBeforeLoan
        $rRinaLunas = $bot->handleIncomingMessage($user, '628111111111', 'rina lunas');
        $this->assertSame('processed', $rRinaLunas['status']);
        $this->assertSame($cashBeforeLoan, $cash->fresh()->balance);

        // No-cost income ("masuk c 20k", "masuk d2 15 hapus iklan", "masuk 10k") -> increases wallet & net profit without cost
        $cashBeforeMasuk = $cash->fresh()->balance;
        $dana2BeforeMasuk = $dana2->fresh()->balance;

        $rMasukC = $bot->handleIncomingMessage($user, '628111111111', 'masuk c 20k');
        $this->assertSame('processed', $rMasukC['status']);
        $this->assertSame($cashBeforeMasuk + 20000, $cash->fresh()->balance);
        $this->assertSame('income', $rMasukC['transaction']->type);
        $this->assertSame('konter', $rMasukC['transaction']->scope);

        $rMasukD2Note = $bot->handleIncomingMessage($user, '628111111111', 'masuk d2 15 hapus iklan');
        $this->assertSame('processed', $rMasukD2Note['status']);
        $this->assertSame($dana2BeforeMasuk + 15000, $dana2->fresh()->balance);
        $this->assertSame('Hapus iklan', $rMasukD2Note['transaction']->title);

        $rMasukDefaultCash = $bot->handleIncomingMessage($user, '628111111111', 'masuk 10');
        $this->assertSame('processed', $rMasukDefaultCash['status']);
        $this->assertSame($cashBeforeMasuk + 20000 + 10000, $cash->fresh()->balance);

        // Typing "/kode" returns neatly formatted fast-path cheat-sheet with active wallets & custom codes
        $kodeRes = $bot->handleIncomingMessage($user, '628111111111', '/kode');
        $this->assertSame('command', $kodeRes['status']);
        $this->assertStringContainsString('Daftar Kode Fast-Path FinBot', $kodeRes['reply']);
        $this->assertStringContainsString('`CFC`', $kodeRes['reply']);
        $this->assertStringContainsString('kasbon rina c 20k', $kodeRes['reply']);
        $this->assertStringContainsString('masuk c 20k', $kodeRes['reply']);

        // Confirm zero AI HTTP requests were made during all fast-path calls
        Http::assertNothingSent();

        // 2. Guardrail test: if AI tries to reply "udah beres dicatat" WITHOUT executing any write tool,
        //    AiParserService rejects the fake confirmation and prompts AI to retry honestly!
        $r6 = $bot->handleIncomingMessage($user, '628111111111', 'isi bensin 30rb');
        $this->assertSame('chat', $r6['status']);
        $this->assertStringNotContainsString('udah beres dicatat', $r6['reply']);
        $this->assertStringContainsString('dompet mana', $r6['reply']);
    }
}
