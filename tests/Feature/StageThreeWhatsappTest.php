<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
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
                'ai_provider' => 'gemini',
                'ai_model' => 'gemini-3.5-flash-lite',
                'ai_api_key' => 'secret-gemini-key-test',
                'ai_enabled' => '1',
                'gateway_url' => 'http://127.0.0.1:3001',
            ])
            ->assertRedirect(route('whatsapp.index'));

        $setting = WhatsappSetting::where('user_id', $user->id)->firstOrFail();
        $this->assertSame(['6281234567890', '6289988776655'], $setting->allowed_numbers);
        $this->assertTrue($setting->ai_enabled);
        $this->assertSame('gemini', $setting->ai_provider);
        $this->assertSame('secret-gemini-key-test', $setting->ai_api_key);
        $this->assertNotSame('secret-gemini-key-test', $setting->getRawOriginal('ai_api_key'));
    }

    public function test_webhook_rejects_unauthorized_secret_and_processes_konter_and_personal_chats(): void
    {
        $this->seed(DatabaseSeeder::class);
        config(['services.whatsapp.webhook_secret' => 'super-secret-wa']);

        $user = User::where('email', 'rozikin@finbot.local')->firstOrFail();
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

    public function test_gemini_ai_fallback_uses_query_key_and_reports_errors(): void
    {
        $this->seed(DatabaseSeeder::class);
        $user = User::where('email', 'rozikin@finbot.local')->firstOrFail();
        $dana = Wallet::where('user_id', $user->id)->where('name', 'DANA & GoPay')->firstOrFail();

        $user->whatsappSetting->update([
            'ai_enabled' => true,
            'ai_provider' => 'gemini',
            'ai_model' => 'gemini-3.5-flash-lite',
            'ai_api_key' => 'AQ.TestKey123',
        ]);

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent?key=AQ.TestKey123' => Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'intent' => 'transaction',
                                'scope' => 'pribadi',
                                'type' => 'expense',
                                'title' => 'Bayar Listrik',
                                'amount' => 50000,
                                'cost_amount' => 0,
                                'wallet_id' => $dana->id,
                                'target_wallet_id' => null,
                                'category_id' => null,
                            ]),
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        $this->actingAs($user)
            ->post('/whatsapp/simulate', [
                'message' => 'tadi bayar listrik lima puluh ribu pakai dana',
            ])
            ->assertRedirect(route('whatsapp.index'))
            ->assertSessionHas('wa_test_result', fn (string $r) => str_contains($r, 'wa_ai') && str_contains($r, '50.000'));
    }

    public function test_gemini_answers_report_questions_and_general_chat_without_mutating_balances(): void
    {
        $this->seed(DatabaseSeeder::class);
        config(['services.whatsapp.webhook_secret' => 'super-secret-wa']);

        $user = User::where('email', 'rozikin@finbot.local')->firstOrFail();
        $cash = Wallet::where('user_id', $user->id)->where('name', 'Cash / Laci Konter')->firstOrFail();
        $startCash = $cash->balance;

        $user->whatsappSetting->update([
            'ai_enabled' => true,
            'ai_provider' => 'gemini',
            'ai_model' => 'gemini-3.5-flash-lite',
            'ai_api_key' => 'AQ.TestKey123',
        ]);

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent?key=AQ.TestKey123' => Http::response([
                'candidates' => [[
                    'content' => [
                        'parts' => [[
                            'text' => json_encode([
                                'intent' => 'reply',
                                'reply' => 'Laba bersih konter dan saldo Cash Rp 1.150.000 masih aman untuk modal pulsa 20rb!',
                            ]),
                        ]],
                    ],
                ]],
            ], 200),
        ]);

        $txCountBefore = Transaction::count();

        // Question containing numbers ("20rb") must NOT be misparsed as a transaction!
        $res = $this->withHeader('X-Finbot-Secret', 'super-secret-wa')
            ->postJson('/api/wa/webhook', [
                'sender_number' => '6281234567890',
                'message' => 'apakah saldo cash cukup untuk modal pulsa 20rb hari ini?',
            ])
            ->assertStatus(200)
            ->assertJson(['ok' => true, 'status' => 'chat']);

        $this->assertStringContainsString('1.150.000', (string) $res->json('reply'));
        $this->assertSame($txCountBefore, Transaction::count());
        $cash->refresh();
        $this->assertSame($startCash, $cash->balance);
    }

    public function test_cross_wallet_konter_sale_deducts_source_and_credits_cash_with_profit(): void
    {
        $this->seed(DatabaseSeeder::class);
        config(['services.whatsapp.webhook_secret' => 'super-secret-wa']);

        $user = User::where('email', 'rozikin@finbot.local')->firstOrFail();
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
}
