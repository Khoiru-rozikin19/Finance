<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WaLog;
use App\Models\WhatsappSetting;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class StageThreeWhatsappTest extends TestCase
{
    use RefreshDatabase;

    public function test_whatsapp_control_panel_renders_and_saves_encrypted_ai_settings(): void
    {
        $this->seed(DatabaseSeeder::class);
        $user = User::where('email', 'rozikin@finbot.local')->firstOrFail();

        Http::fake([
            'http://127.0.0.1:3001/status' => Http::response(['status' => 'qr', 'qr_data_url' => null], 200),
        ]);

        $this->actingAs($user)
            ->get('/whatsapp')
            ->assertStatus(200)
            ->assertSee('Bot WhatsApp (Baileys)')
            ->assertSee('Siap Scan QR');

        $serverWallet = Wallet::where('user_id', $user->id)->where('is_server_balance', true)->firstOrFail();

        $this->actingAs($user)
            ->put('/whatsapp/settings', [
                'allowed_numbers_text' => '081234567890, 089988776655',
                'default_server_wallet_id' => $serverWallet->id,
                'ai_mode' => 'finance',
                'ai_provider' => 'gemini',
                'ai_model' => 'gemini-3.5-flash-lite',
                'ai_api_key' => 'secret-gemini-key-test',
                'gateway_url' => 'http://127.0.0.1:3001',
            ])
            ->assertRedirect(route('whatsapp.index'));

        $setting = WhatsappSetting::where('user_id', $user->id)->firstOrFail();
        $this->assertSame(['6281234567890', '6289988776655'], $setting->allowed_numbers);
        $this->assertTrue($setting->ai_enabled);
        $this->assertSame('finance', $setting->ai_mode);
        $this->assertSame('gemini', $setting->ai_provider);
        $this->assertSame('secret-gemini-key-test', $setting->ai_api_key);
        $this->assertNotSame('secret-gemini-key-test', $setting->getRawOriginal('ai_api_key'));
    }

    public function test_webhook_rejects_unauthorized_secret_and_processes_konter_and_personal_chats(): void
    {
        $this->seed(DatabaseSeeder::class);
        config(['services.whatsapp.webhook_secret' => 'super-secret-wa']);

        $user = User::where('email', 'rozikin@finbot.local')->firstOrFail();
        $user->whatsappSetting->update(['ai_mode' => 'finance', 'ai_enabled' => true]);
        $cash = Wallet::where('user_id', $user->id)->where('name', 'Cash / Laci Konter')->firstOrFail();
        $bca = Wallet::where('user_id', $user->id)->where('name', 'Bank BCA')->firstOrFail();
        $server = Wallet::where('user_id', $user->id)->where('name', 'Saldo Server Pulsa')->firstOrFail();

        $startCash = $cash->balance;
        $startBca = $bca->balance;
        $startServer = $server->balance;

        // 1. Missing or wrong webhook secret fails with 401
        $this->postJson('/api/wa/webhook', [
            'sender_number' => '6281234567890',
            'message' => 'makan 20rb cash',
        ])->assertStatus(401);

        // 2. Unlisted phone number is safely ignored
        $this->withHeader('X-Finbot-Secret', 'super-secret-wa')
            ->postJson('/api/wa/webhook', [
                'sender_number' => '6287777777777',
                'message' => 'makan 20rb cash',
            ])
            ->assertStatus(200)
            ->assertJson(['ok' => false, 'status' => 'ignored']);

        // 3. Konter sale: "tsel 15rb m 15150 j 17rb cash"
        $this->withHeader('X-Finbot-Secret', 'super-secret-wa')
            ->postJson('/api/wa/webhook', [
                'sender_number' => '6281234567890',
                'message' => 'tsel 15rb m 15150 j 17rb cash',
            ])
            ->assertStatus(200)
            ->assertJson(['ok' => true, 'status' => 'processed']);

        $cash->refresh();
        $server->refresh();
        $this->assertSame($startCash + 17000, $cash->balance);
        $this->assertSame($startServer - 15150, $server->balance);

        // 4. Kulak server: "kulak server 500rb bca"
        $this->withHeader('X-Finbot-Secret', 'super-secret-wa')
            ->postJson('/api/wa/webhook', [
                'sender_number' => '6281234567890',
                'message' => 'kulak server 500rb bca',
            ])
            ->assertStatus(200)
            ->assertJson(['ok' => true, 'status' => 'processed']);

        $bca->refresh();
        $server->refresh();
        $this->assertSame($startBca - 500000, $bca->balance);
        $this->assertSame($startServer - 15150 + 500000, $server->balance);

        // 5. Command "saldo" returns real balances
        $saldoRes = $this->withHeader('X-Finbot-Secret', 'super-secret-wa')
            ->postJson('/api/wa/webhook', [
                'sender_number' => '6281234567890',
                'message' => 'saldo',
            ])
            ->assertStatus(200)
            ->assertJson(['ok' => true, 'status' => 'command']);

        $this->assertStringContainsString('Saldo Dompet Bersama', (string) $saldoRes->json('reply'));

        // 6. Command "batal" undoes the last WA transaction ("kulak server 500rb bca")
        $this->withHeader('X-Finbot-Secret', 'super-secret-wa')
            ->postJson('/api/wa/webhook', [
                'sender_number' => '6281234567890',
                'message' => 'batal',
            ])
            ->assertStatus(200)
            ->assertJson(['ok' => true, 'status' => 'command']);

        $bca->refresh();
        $this->assertSame($startBca, $bca->balance);
        $this->assertSame(1, Transaction::where('raw_message', 'tsel 15rb m 15150 j 17rb cash')->where('user_id', $user->id)->count());
    }

    public function test_finance_mode_uses_function_calling_to_mutate_db_and_logs(): void
    {
        $this->seed(DatabaseSeeder::class);
        config(['services.whatsapp.webhook_secret' => 'super-secret-wa']);

        $user = User::where('email', 'rozikin@finbot.local')->firstOrFail();
        $dana = Wallet::where('user_id', $user->id)->where('name', 'DANA & GoPay')->firstOrFail();
        $startDana = $dana->balance;

        $user->whatsappSetting->update([
            'ai_mode' => 'finance',
            'ai_enabled' => true,
            'ai_provider' => 'gemini',
            'ai_model' => 'gemini-3.5-flash-lite',
            'ai_api_key' => 'AQ.TestKey123',
        ]);

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent?key=AQ.TestKey123' => Http::sequence()
                ->push([
                    'candidates' => [[
                        'content' => [
                            'role' => 'model',
                            'parts' => [[
                                'functionCall' => [
                                    'name' => 'create_transaction',
                                    'args' => [
                                        'scope' => 'pribadi',
                                        'type' => 'expense',
                                        'title' => 'Bayar Listrik Rumah',
                                        'amount' => 50000,
                                        'cost_amount' => 0,
                                        'wallet_name' => 'DANA & GoPay',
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
                                'text' => '✅ Tercatat! Pengeluaran Bayar Listrik Rumah Rp 50.000 dari DANA & GoPay.',
                            ]],
                        ],
                    ]],
                ], 200),
        ]);

        $res = $this->withHeader('X-Finbot-Secret', 'super-secret-wa')
            ->postJson('/api/wa/webhook', [
                'sender_number' => '6281234567890',
                'message' => 'tadi bayar listrik rumah lima puluh ribu pakai dana',
            ])
            ->assertStatus(200)
            ->assertJson(['ok' => true, 'status' => 'processed']);

        $this->assertStringContainsString('50.000', (string) $res->json('reply'));
        $dana->refresh();
        $this->assertSame($startDana - 50000, $dana->balance);
        $this->assertDatabaseHas('transactions', ['title' => 'Bayar Listrik Rumah', 'amount' => 50000, 'source' => 'wa_ai']);
        $this->assertDatabaseHas('wa_logs', ['raw_message' => 'tadi bayar listrik rumah lima puluh ribu pakai dana', 'status' => 'processed']);
    }

    public function test_chat_mode_reads_db_without_logging_and_switches_modes_exclusively_via_wa(): void
    {
        $this->seed(DatabaseSeeder::class);
        config(['services.whatsapp.webhook_secret' => 'super-secret-wa']);

        $user = User::where('email', 'rozikin@finbot.local')->firstOrFail();
        $user->whatsappSetting->update(['ai_mode' => 'finance', 'ai_enabled' => true]);
        $cash = Wallet::where('user_id', $user->id)->where('name', 'Cash / Laci Konter')->firstOrFail();
        $startCash = $cash->balance;

        $user->whatsappSetting->update([
            'ai_mode' => 'finance',
            'ai_enabled' => true,
            'ai_provider' => 'gemini',
            'ai_model' => 'gemini-3.5-flash-lite',
            'ai_api_key' => 'AQ.TestKey123',
        ]);

        // 1. Switch to Mode Chatbot Biasa directly via WhatsApp
        $this->withHeader('X-Finbot-Secret', 'super-secret-wa')
            ->postJson('/api/wa/webhook', [
                'sender_number' => '6281234567890',
                'message' => '/mode chat',
            ])
            ->assertStatus(200)
            ->assertJson(['ok' => true, 'status' => 'command']);

        $this->assertSame('chat', $user->whatsappSetting->fresh()->ai_mode);

        // 2. Gemini calls get_wallets (read-only) & replies, with ZERO wa_logs written & ZERO rule-parser interception
        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent?key=AQ.TestKey123' => Http::sequence()
                ->push([
                    'candidates' => [[
                        'content' => [
                            'role' => 'model',
                            'parts' => [[
                                'functionCall' => [
                                    'name' => 'get_wallets',
                                    'args' => ['include_archived' => false],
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
                                'text' => 'Saldo Cash kamu saat ini Rp 1.150.000, aman buat beli bakso 15rb juga!',
                            ]],
                        ],
                    ]],
                ], 200),
        ]);

        $txCountBefore = Transaction::count();
        $waLogCountBefore = WaLog::count();

        $res = $this->withHeader('X-Finbot-Secret', 'super-secret-wa')
            ->postJson('/api/wa/webhook', [
                'sender_number' => '6281234567890',
                'message' => 'saldo cash berapa dan cukup gak buat bakso 15rb',
            ])
            ->assertStatus(200)
            ->assertJson(['ok' => true, 'status' => 'chat']);

        $this->assertStringContainsString('1.150.000', (string) $res->json('reply'));
        $this->assertSame($txCountBefore, Transaction::count());
        $this->assertSame($waLogCountBefore, WaLog::count());
        $cash->refresh();
        $this->assertSame($startCash, $cash->balance);

        // 3. Turn off both AI modes via /mode off
        $this->withHeader('X-Finbot-Secret', 'super-secret-wa')
            ->postJson('/api/wa/webhook', [
                'sender_number' => '6281234567890',
                'message' => '/mode off',
            ])
            ->assertStatus(200)
            ->assertJson(['ok' => true, 'status' => 'command']);

        $this->assertSame('off', $user->whatsappSetting->fresh()->ai_mode);
        $this->assertFalse($user->whatsappSetting->fresh()->ai_enabled);

        // 4. Direct safety check: AiDatabaseToolsService strictly blocks write tools when allowWrites=false
        $toolsService = app(\App\Services\AiDatabaseToolsService::class);
        $blocked = $toolsService->execute($user, 'create_transaction', [
            'scope' => 'pribadi',
            'type' => 'expense',
            'title' => 'Blocked',
            'amount' => 1000,
            'wallet_name' => 'Cash / Laci Konter',
        ], allowWrites: false);
        $this->assertFalse($blocked['ok']);
        $this->assertSame($txCountBefore, Transaction::count());
    }

    public function test_cross_wallet_konter_sale_deducts_source_and_credits_cash_with_profit(): void
    {
        $this->seed(DatabaseSeeder::class);
        config(['services.whatsapp.webhook_secret' => 'super-secret-wa']);

        $user = User::where('email', 'rozikin@finbot.local')->firstOrFail();
        $user->whatsappSetting->update(['ai_mode' => 'finance', 'ai_enabled' => true]);
        $cash = Wallet::where('user_id', $user->id)->where('name', 'Cash / Laci Konter')->firstOrFail();
        $dana = Wallet::where('user_id', $user->id)->where('name', 'DANA & GoPay')->firstOrFail();

        $startCash = $cash->balance;
        $startDana = $dana->balance;

        $res = $this->withHeader('X-Finbot-Secret', 'super-secret-wa')
            ->postJson('/api/wa/webhook', [
                'sender_number' => '6281234567890',
                'message' => 'Jual dana 15k masuk ke cash untung 3k',
            ])
            ->assertStatus(200)
            ->assertJson(['ok' => true, 'status' => 'processed']);

        $cash->refresh();
        $dana->refresh();

        $this->assertSame($startCash + 18000, $cash->balance);
        $this->assertSame($startDana - 15000, $dana->balance);

        $tx = Transaction::findOrFail($res->json('transaction_id'));
        $this->assertSame('konter', $tx->scope);
        $this->assertSame('sale', $tx->type);
        $this->assertSame(18000, $tx->amount);
        $this->assertSame(15000, $tx->cost_amount);
        $this->assertSame(3000, $tx->profitAmount());
        $this->assertStringContainsString('Saldo Cash / Laci Konter', (string) $res->json('reply'));
        $this->assertStringContainsString('Saldo DANA & GoPay', (string) $res->json('reply'));
    }

    public function test_fast_path_non_profit_balance_adjustments_do_not_affect_profit_or_omzet(): void
    {
        $this->seed(DatabaseSeeder::class);
        config(['services.whatsapp.webhook_secret' => 'super-secret-wa']);

        $user = User::where('email', 'rozikin@finbot.local')->firstOrFail();
        $user->whatsappSetting->update(['ai_mode' => 'finance', 'ai_enabled' => true]);
        $cash = Wallet::where('user_id', $user->id)->where('name', 'Cash / Laci Konter')->firstOrFail();
        $dana = Wallet::where('user_id', $user->id)->where('name', 'DANA & GoPay')->firstOrFail();

        $startCash = $cash->balance;
        $startDana = $dana->balance;

        // 1. Add balance without profit: "tambah dana 1050k modal tambahan"
        $resAdd = $this->withHeader('X-Finbot-Secret', 'super-secret-wa')
            ->postJson('/api/wa/webhook', [
                'sender_number' => '6281234567890',
                'message' => 'tambah dana 1050k modal tambahan',
            ])
            ->assertStatus(200)
            ->assertJson(['ok' => true, 'status' => 'processed']);

        $dana->refresh();
        $this->assertSame($startDana + 1050000, $dana->balance);
        $txAdd = Transaction::findOrFail($resAdd->json('transaction_id'));
        $this->assertSame('adjustment', $txAdd->type);
        $this->assertSame(1050000, $txAdd->balance_delta);
        $this->assertSame(1050000, $txAdd->amount);
        $this->assertStringContainsString('Non-Laba', (string) $resAdd->json('reply'));

        // 2. Subtract balance without expense: "kurang c 50k salah hitung"
        $resSub = $this->withHeader('X-Finbot-Secret', 'super-secret-wa')
            ->postJson('/api/wa/webhook', [
                'sender_number' => '6281234567890',
                'message' => 'kurang c 50k salah hitung',
            ])
            ->assertStatus(200)
            ->assertJson(['ok' => true, 'status' => 'processed']);

        $cash->refresh();
        $this->assertSame($startCash - 50000, $cash->balance);
        $txSub = Transaction::findOrFail($resSub->json('transaction_id'));
        $this->assertSame('adjustment', $txSub->type);
        $this->assertSame(-50000, $txSub->balance_delta);

        // 3. Opname target balance: "opname c 2000k"
        $resOpname = $this->withHeader('X-Finbot-Secret', 'super-secret-wa')
            ->postJson('/api/wa/webhook', [
                'sender_number' => '6281234567890',
                'message' => 'opname c 2000k',
            ])
            ->assertStatus(200)
            ->assertJson(['ok' => true, 'status' => 'processed']);

        $cash->refresh();
        $this->assertSame(2000000, $cash->balance);
        $txOp = Transaction::findOrFail($resOpname->json('transaction_id'));
        $this->assertSame('adjustment', $txOp->type);
        $this->assertSame(2000000 - ($startCash - 50000), $txOp->balance_delta);

        // 4. Deleting txAdd cleanly reverts +1.050.000 from DANA
        app(\App\Services\LedgerService::class)->deleteTransaction($user, $txAdd);
        $dana->refresh();
        $this->assertSame($startDana, $dana->balance);

        // 5. AiDatabaseToolsService adjust_wallet_balance also supports relative delta
        $toolsService = app(\App\Services\AiDatabaseToolsService::class);
        $aiAdj = $toolsService->execute($user, 'adjust_wallet_balance', [
            'wallet_name' => 'DANA',
            'delta' => 250000,
            'notes' => 'Tambah modal',
        ], allowWrites: true);
        $this->assertTrue($aiAdj['ok']);
        $this->assertSame($startDana + 250000, $aiAdj['new_balance']);
        $this->assertFalse($aiAdj['counted_as_income_or_expense']);
    }

    public function test_payable_settlement_with_comma_cuts_specified_wallet_and_records_ledger_transaction(): void
    {
        $this->seed(DatabaseSeeder::class);
        config(['services.whatsapp.webhook_secret' => 'super-secret-wa']);

        $user = User::where('email', 'rozikin@finbot.local')->firstOrFail();
        $user->whatsappSetting->update(['ai_mode' => 'finance', 'ai_enabled' => true]);

        $cash = Wallet::where('user_id', $user->id)->where('name', 'Cash / Laci Konter')->firstOrFail();
        $server = Wallet::where('user_id', $user->id)->where('is_server_balance', true)->firstOrFail();
        $server->update(['aliases' => ['ok', 'server']]);

        $startCash = $cash->balance;
        $startServer = $server->balance;

        // 1. Mbak Maryam titip 69k cash (payable +69.000 Cash)
        $this->withHeader('X-Finbot-Secret', 'super-secret-wa')
            ->postJson('/api/wa/webhook', [
                'sender_number' => '6281234567890',
                'message' => 'Mbak Maryam titip 69k',
            ])
            ->assertStatus(200)
            ->assertJson(['ok' => true, 'status' => 'processed']);

        $cash->refresh();
        $this->assertSame($startCash + 69000, $cash->balance);

        // 2. Settle payable using comma + server alias: "Mbak Maryam lunas, Ok"
        $resPay = $this->withHeader('X-Finbot-Secret', 'super-secret-wa')
            ->postJson('/api/wa/webhook', [
                'sender_number' => '6281234567890',
                'message' => 'Mbak Maryam lunas, Ok',
            ])
            ->assertStatus(200)
            ->assertJson(['ok' => true, 'status' => 'processed']);

        $cash->refresh();
        $server->refresh();

        // Cash MUST remain untouched (+69k from initial deposit); OK server wallet MUST be deducted -69k
        $this->assertSame($startCash + 69000, $cash->balance);
        $this->assertSame($startServer - 69000, $server->balance);

        // Verify a debt_payment transaction is logged in Riwayat Transaksi
        $txId = $resPay->json('transaction_id');
        $this->assertNotNull($txId);
        $tx = Transaction::findOrFail($txId);
        $this->assertSame('debt_payment', $tx->type);
        $this->assertSame($server->id, $tx->wallet_id);
        $this->assertSame(-69000, $tx->balance_delta);
        $this->assertSame(69000, $tx->amount);
        $this->assertStringContainsString('Bayar Hutang/Titipan: Mbak Maryam', $tx->title);

        $this->actingAs($user)
            ->get('/transactions')
            ->assertOk()
            ->assertSee('Bayar Hutang/Titipan: Mbak Maryam');

        // 3. Deleting the debt_payment transaction reverts wallet balance & restores Debt back to unpaid
        app(\App\Services\LedgerService::class)->deleteTransaction($user, $tx);
        $server->refresh();
        $this->assertSame($startServer, $server->balance);

        $debt = \App\Models\Debt::where('user_id', $user->id)->where('debtor_name', 'Mbak Maryam')->firstOrFail();
        $this->assertSame('unpaid', $debt->status);
        $this->assertSame(69000, $debt->remaining_amount);

        // 4. AI Database Tool record_debt_payment also handles payable cleanly without needing type arg
        $tools = app(\App\Services\AiDatabaseToolsService::class);
        $aiPay = $tools->execute($user, 'record_debt_payment', [
            'debtor_name' => 'Mbak Maryam',
            'amount' => 69000,
            'wallet_name' => 'ok',
        ], allowWrites: true);
        $this->assertTrue($aiPay['ok']);
        $this->assertSame('payable', $aiPay['type']);
        $server->refresh();
        $this->assertSame($startServer - 69000, $server->balance);
        $this->assertSame('paid', $debt->fresh()->status);
    }

    public function test_payable_settlement_with_product_code_cuts_modal_only_and_records_konter_profit(): void
    {
        $this->seed(DatabaseSeeder::class);
        config(['services.whatsapp.webhook_secret' => 'super-secret-wa']);

        $user = User::where('email', 'rozikin@finbot.local')->firstOrFail();
        $user->whatsappSetting->update(['ai_mode' => 'finance', 'ai_enabled' => true]);

        $cash = Wallet::where('user_id', $user->id)->where('name', 'Cash / Laci Konter')->firstOrFail();
        $server = Wallet::where('user_id', $user->id)->where('is_server_balance', true)->firstOrFail();

        \App\Models\Product::create([
            'user_id' => $user->id,
            'category_group' => 'XL',
            'server_code' => 'XAK69',
            'custom_code' => 'AKRAB69',
            'name' => '38GB Reguler + Kuota Area 27 Hari',
            'cost_price' => 62150,
            'sell_price' => 69000,
        ]);

        $startCash = $cash->balance;
        $startServer = $server->balance;

        // 1. Mbak Maryam titip 69k cash
        $this->withHeader('X-Finbot-Secret', 'super-secret-wa')
            ->postJson('/api/wa/webhook', [
                'sender_number' => '6281234567890',
                'message' => 'Mbak Maryam titip 69k',
            ])
            ->assertStatus(200)
            ->assertJson(['ok' => true, 'status' => 'processed']);

        $cashAfterTitip = $cash->fresh()->balance;
        $this->assertSame($startCash + 69000, $cashAfterTitip);

        // 2. Deliver AKRAB69 from server wallet: "mbak maryam lunas akrab69"
        $resProduct = $this->withHeader('X-Finbot-Secret', 'super-secret-wa')
            ->postJson('/api/wa/webhook', [
                'sender_number' => '6281234567890',
                'message' => 'mbak maryam lunas akrab69',
            ])
            ->assertStatus(200)
            ->assertJson(['ok' => true, 'status' => 'processed']);

        $cash->refresh();
        $server->refresh();

        // Cash MUST NOT increase twice; Server wallet deducts ONLY modal 62.150!
        $this->assertSame($cashAfterTitip, $cash->balance);
        $this->assertSame($startServer - 62150, $server->balance);

        $tx = Transaction::findOrFail($resProduct->json('transaction_id'));
        $this->assertSame('konter', $tx->scope);
        $this->assertSame('sale', $tx->type);
        $this->assertNull($tx->wallet_id);
        $this->assertSame(69000, $tx->amount);
        $this->assertSame(62150, $tx->cost_amount);
        $this->assertSame(6850, $tx->realizedProfitAmount());
        $this->assertStringContainsString('Potong Titipan', (string) $resProduct->json('reply'));

        $debt = \App\Models\Debt::where('user_id', $user->id)->where('debtor_name', 'Mbak Maryam')->firstOrFail();
        $this->assertSame('paid', $debt->status);
        $this->assertSame(0, $debt->remaining_amount);

        // Verify visible in /transactions without double cash wording
        $this->actingAs($user)
            ->get('/transactions')
            ->assertOk()
            ->assertSee('Bayar dari Titipan');

        // 3. Deleting the sale transaction cleanly refunds OK modal + restores payable debt back to unpaid
        app(\App\Services\LedgerService::class)->deleteTransaction($user, $tx);
        $server->refresh();
        $this->assertSame($startServer, $server->balance);
        $this->assertSame('unpaid', $debt->fresh()->status);
        $this->assertSame(69000, $debt->fresh()->remaining_amount);
    }

    public function test_payable_ambil_fast_path_supports_product_ok_wallet_transfer_and_excess_cash_or_kasbon(): void
    {
        $this->seed(DatabaseSeeder::class);
        config(['services.whatsapp.webhook_secret' => 'super-secret-wa']);

        $user = User::where('email', 'rozikin@finbot.local')->firstOrFail();
        $user->whatsappSetting->update(['ai_mode' => 'finance', 'ai_enabled' => true]);

        $cash = Wallet::where('user_id', $user->id)->where('name', 'Cash / Laci Konter')->firstOrFail();
        $server = Wallet::where('user_id', $user->id)->where('is_server_balance', true)->firstOrFail();
        $server->update(['aliases' => array_merge($server->aliases ?? [], ['ok'])]);

        $d2 = Wallet::create([
            'user_id' => $user->id,
            'name' => 'DANA2',
            'type' => 'ewallet',
            'balance' => 1000000,
            'aliases' => ['d2'],
            'is_server_balance' => false,
            'is_active' => true,
            'sort_order' => 5,
        ]);
        $brimo = Wallet::create([
            'user_id' => $user->id,
            'name' => 'Brimo',
            'type' => 'bank',
            'balance' => 2000000,
            'aliases' => ['b', 'brimo'],
            'is_server_balance' => false,
            'is_active' => true,
            'sort_order' => 6,
        ]);

        \App\Models\Product::create([
            'user_id' => $user->id,
            'category_group' => 'XL',
            'server_code' => 'XAK69',
            'custom_code' => 'AKRAB69',
            'name' => '38GB Reguler',
            'cost_price' => 62150,
            'sell_price' => 69000,
        ]);

        $startCash = $cash->balance;
        $startServer = $server->balance;
        $startD2 = $d2->balance;
        $startBrimo = $brimo->balance;

        // 1. Sarman titip 900k via DANA2 -> DANA2 +900k, payable debt 900k
        $this->withHeader('X-Finbot-Secret', 'super-secret-wa')
            ->postJson('/api/wa/webhook', [
                'sender_number' => '6281234567890',
                'message' => 'sarman titip d2 900k',
            ])
            ->assertStatus(200)
            ->assertJson(['ok' => true, 'status' => 'processed']);

        $d2->refresh();
        $this->assertSame($startD2 + 900000, $d2->balance);

        // 2. Multi-step deductions from Sarman's 900k deposit across all 4 formats:
        //    - sarman ambil akrab69 (69k, modal 62150, laba 6850, sisa 831k)
        //    - sarman ambil ok 23150, 25k (25k, modal 23150, laba 1850, sisa 806k)
        //    - sarman ambil d2 200k, 205k (205k, modal 200k, laba 5000, sisa 601k)
        //    - sarman ambil b 591k, 601k (601k, modal 591k, laba 10000, sisa 0 -> lunas)
        $this->withHeader('X-Finbot-Secret', 'super-secret-wa')
            ->postJson('/api/wa/webhook', [
                'sender_number' => '6281234567890',
                'message' => "sarman ambil akrab69\nsarman ambil ok 23150, 25k\nsarman ambil d2 200k, 205k\nsarman ambil b 591k, 601k",
            ])
            ->assertStatus(200)
            ->assertJson(['ok' => true, 'status' => 'processed']);

        $sarmanDebt = \App\Models\Debt::where('user_id', $user->id)
            ->where('type', 'payable')
            ->where('normalized_name', 'sarman')
            ->firstOrFail();

        $this->assertSame('paid', $sarmanDebt->status);
        $this->assertSame(0, $sarmanDebt->remaining_amount);
        $this->assertSame($startCash, $cash->fresh()->balance);
        $this->assertSame($startServer - 62150 - 23150, $server->fresh()->balance);
        $this->assertSame($startD2 + 900000 - 200000, $d2->fresh()->balance);
        $this->assertSame($startBrimo - 591000, $brimo->fresh()->balance);

        // 3. Siti titip 100k, then tries ambil b 150k, 155k WITHOUT excess suffix -> fails cleanly without altering balances
        $this->withHeader('X-Finbot-Secret', 'super-secret-wa')
            ->postJson('/api/wa/webhook', [
                'sender_number' => '6281234567890',
                'message' => 'siti titip d2 100k',
            ])
            ->assertStatus(200)
            ->assertJson(['ok' => true, 'status' => 'processed']);

        $d2AfterSiti = $d2->fresh()->balance;
        $brimoAfterSarman = $brimo->fresh()->balance;

        $failRes = $this->withHeader('X-Finbot-Secret', 'super-secret-wa')
            ->postJson('/api/wa/webhook', [
                'sender_number' => '6281234567890',
                'message' => 'siti ambil b 150k, 155k',
            ])
            ->assertStatus(200)
            ->assertJson(['ok' => true, 'status' => 'failed']);

        $this->assertStringContainsString('kurang Rp 55.000', (string) $failRes->json('reply'));
        $this->assertSame($brimoAfterSarman, $brimo->fresh()->balance);

        // 4. Siti retries with trailing "cash" -> 100k from titipan + 55k masuk Cash, Brimo -150k, profit +5k
        $cashRes = $this->withHeader('X-Finbot-Secret', 'super-secret-wa')
            ->postJson('/api/wa/webhook', [
                'sender_number' => '6281234567890',
                'message' => 'siti ambil b 150k, 155k cash',
            ])
            ->assertStatus(200)
            ->assertJson(['ok' => true, 'status' => 'processed']);

        $this->assertStringContainsString('Potong Titipan Rp 100.000', (string) $cashRes->json('reply'));
        $this->assertSame($startCash + 55000, $cash->fresh()->balance);
        $this->assertSame($brimoAfterSarman - 150000, $brimo->fresh()->balance);

        $sitiPayable = \App\Models\Debt::where('user_id', $user->id)
            ->where('type', 'payable')
            ->where('normalized_name', 'siti')
            ->firstOrFail();
        $this->assertSame('paid', $sitiPayable->status);
        $this->assertSame(0, $sitiPayable->remaining_amount);

        // Verify transaction row renders both Cash and Potong Titipan
        $this->actingAs($user)
            ->get('/transactions')
            ->assertOk()
            ->assertSee('Potong Titipan Rp 100.000');

        // Delete Siti's split transaction -> rolls back Cash +55k, Brimo -150k, AND restores Siti titipan to 100k unpaid
        $sitiTx = Transaction::findOrFail((int) $cashRes->json('transaction_id'));
        app(\App\Services\LedgerService::class)->deleteTransaction($user, $sitiTx);
        $this->assertSame($startCash, $cash->fresh()->balance);
        $this->assertSame($brimoAfterSarman, $brimo->fresh()->balance);
        $this->assertSame('unpaid', $sitiPayable->fresh()->status);
        $this->assertSame(100000, $sitiPayable->fresh()->remaining_amount);

        // 5. Budi titip 100k, then ambil b 150k, 155k kasbon -> 100k payable paid + 55k receivable created
        $this->withHeader('X-Finbot-Secret', 'super-secret-wa')
            ->postJson('/api/wa/webhook', [
                'sender_number' => '6281234567890',
                'message' => 'budi titip d2 100k',
            ])
            ->assertStatus(200)
            ->assertJson(['ok' => true, 'status' => 'processed']);

        $kasbonRes = $this->withHeader('X-Finbot-Secret', 'super-secret-wa')
            ->postJson('/api/wa/webhook', [
                'sender_number' => '6281234567890',
                'message' => 'budi ambil b 150k, 155k kasbon',
            ])
            ->assertStatus(200)
            ->assertJson(['ok' => true, 'status' => 'processed']);

        $budiPayable = \App\Models\Debt::where('user_id', $user->id)
            ->where('type', 'payable')
            ->where('normalized_name', 'budi')
            ->firstOrFail();
        $budiReceivable = \App\Models\Debt::where('user_id', $user->id)
            ->where('type', 'receivable')
            ->where('normalized_name', 'budi')
            ->firstOrFail();

        $this->assertSame('paid', $budiPayable->status);
        $this->assertSame(0, $budiPayable->remaining_amount);
        $this->assertSame('unpaid', $budiReceivable->status);
        $this->assertSame(55000, $budiReceivable->remaining_amount);
        $this->assertSame($startCash, $cash->fresh()->balance);
        $this->assertSame($brimoAfterSarman - 150000, $brimo->fresh()->balance);
        $this->assertSame($d2AfterSiti + 100000, $d2->fresh()->balance);
        $this->assertStringContainsString('Potong Titipan Rp 100.000', (string) $kasbonRes->json('reply'));
    }

    public function test_kode_produk_and_kode_kategori_commands_return_complete_catalogs(): void
    {
        $this->seed(DatabaseSeeder::class);
        config(['services.whatsapp.webhook_secret' => 'super-secret-wa']);

        $user = User::where('email', 'rozikin@finbot.local')->firstOrFail();

        \App\Models\Product::create([
            'user_id' => $user->id,
            'category_group' => 'XL',
            'server_code' => 'XAK69',
            'custom_code' => 'AKRAB69',
            'name' => '38GB Reguler',
            'cost_price' => 62150,
            'sell_price' => 69000,
            'is_active' => true,
        ]);

        \App\Models\Product::create([
            'user_id' => $user->id,
            'category_group' => 'Telkomsel',
            'server_code' => 'TSEL5',
            'custom_code' => null,
            'name' => 'Telkomsel 5GB',
            'cost_price' => 14500,
            'sell_price' => null,
            'is_active' => true,
        ]);

        \App\Models\Product::create([
            'user_id' => $user->id,
            'category_group' => 'Nonaktif',
            'server_code' => 'DEAD1',
            'custom_code' => null,
            'name' => 'Produk Nonaktif',
            'cost_price' => 10000,
            'sell_price' => 12000,
            'is_active' => false,
        ]);

        // 1. /kode produk returns all active products grouped by category_group, omitting inactive ones
        $prodRes = $this->withHeader('X-Finbot-Secret', 'super-secret-wa')
            ->postJson('/api/wa/webhook', [
                'sender_number' => '6281234567890',
                'message' => '/kode produk',
            ])
            ->assertStatus(200)
            ->assertJson(['ok' => true, 'status' => 'command']);

        $prodReply = (string) $prodRes->json('reply');
        $this->assertStringContainsString('Daftar Lengkap Produk & Harga', $prodReply);
        $this->assertStringContainsString('AKRAB69', $prodReply);
        $this->assertStringContainsString('XAK69', $prodReply);
        $this->assertStringContainsString('Rp 62.150', $prodReply);
        $this->assertStringContainsString('Rp 69.000', $prodReply);
        $this->assertStringContainsString('TSEL5', $prodReply);
        $this->assertStringNotContainsString('DEAD1', $prodReply);

        // 2. /kode produk xl filters by category/name/code
        $filterRes = $this->withHeader('X-Finbot-Secret', 'super-secret-wa')
            ->postJson('/api/wa/webhook', [
                'sender_number' => '6281234567890',
                'message' => '/kode produk xl',
            ])
            ->assertStatus(200)
            ->assertJson(['ok' => true, 'status' => 'command']);

        $filterReply = (string) $filterRes->json('reply');
        $this->assertStringContainsString('AKRAB69', $filterReply);
        $this->assertStringNotContainsString('TSEL5', $filterReply);

        // 3. kode kategori (tanpa garis miring) returns complete category & keyword list
        $catRes = $this->withHeader('X-Finbot-Secret', 'super-secret-wa')
            ->postJson('/api/wa/webhook', [
                'sender_number' => '6281234567890',
                'message' => 'kode kategori',
            ])
            ->assertStatus(200)
            ->assertJson(['ok' => true, 'status' => 'command']);

        $catReply = (string) $catRes->json('reply');
        $this->assertStringContainsString('Daftar Lengkap Kategori', $catReply);
        $this->assertStringContainsString('RUANG KONTER', $catReply);
        $this->assertStringContainsString('RUANG PRIBADI', $catReply);
        $this->assertStringContainsString('Makan & Minum', $catReply);
        $this->assertStringContainsString('Penjualan Pulsa & Kuota', $catReply);
    }
}
