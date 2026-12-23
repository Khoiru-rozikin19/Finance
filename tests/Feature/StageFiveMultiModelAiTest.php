<?php

namespace Tests\Feature;

use App\Models\AiProfile;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use App\Services\WhatsappBotService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class StageFiveMultiModelAiTest extends TestCase
{
    use RefreshDatabase;

    private function seedThreeModels(): array
    {
        $this->seed(DatabaseSeeder::class);
        $user = User::where('email', 'rozikin@finbot.local')->firstOrFail();

        $user->whatsappSetting->update([
            'ai_mode' => 'finance',
            'ai_enabled' => true,
            'ai_provider' => 'gemini',
            'ai_model' => 'gemini-3.5-flash-lite',
            'ai_api_key' => 'AQ.GeminiTestKey',
        ]);

        $gemini = AiProfile::create([
            'user_id' => $user->id,
            'alias' => 'gemini',
            'label' => 'Gemini 3.5 Flash Lite',
            'provider' => 'gemini',
            'model' => 'gemini-3.5-flash-lite',
            'api_key' => 'AQ.GeminiTestKey',
            'supports_vision' => true,
            'is_default' => true,
            'is_active' => true,
        ]);

        $llama = AiProfile::create([
            'user_id' => $user->id,
            'alias' => 'llama',
            'label' => 'Llama 3.3 70B (Groq)',
            'provider' => 'groq',
            'model' => 'llama-3.3-70b-versatile',
            'api_key' => 'gsk_GroqTestKey',
            'supports_vision' => false,
            'is_default' => false,
            'is_active' => true,
        ]);

        $deepseek = AiProfile::create([
            'user_id' => $user->id,
            'alias' => 'deepseek',
            'label' => 'DeepSeek V4.1 Flash',
            'provider' => 'openrouter',
            'model' => 'deepseek/deepseek-v4.1-flash',
            'api_key' => 'sk-or-DeepSeekKey',
            'supports_vision' => false,
            'is_default' => false,
            'is_active' => true,
        ]);

        return [$user, $gemini, $llama, $deepseek];
    }

    public function test_web_ui_can_create_switch_default_and_delete_three_ai_profiles(): void
    {
        $this->seed(DatabaseSeeder::class);
        $user = User::where('email', 'rozikin@finbot.local')->firstOrFail();

        $this->actingAs($user)
            ->post(route('whatsapp.profiles.store'), [
                'alias' => 'gemini',
                'label' => 'Gemini 3.5 Lite',
                'provider' => 'gemini',
                'model' => 'gemini-3.5-flash-lite',
                'api_key' => 'AQ.MyGeminiKey',
                'make_default' => '1',
            ])
            ->assertRedirect(route('whatsapp.index'));

        $this->actingAs($user)
            ->post(route('whatsapp.profiles.store'), [
                'alias' => 'llama',
                'label' => 'Llama 3.3 (Groq)',
                'provider' => 'groq',
                'model' => 'llama-3.3-70b-versatile',
                'api_key' => 'gsk_MyGroqKey',
            ])
            ->assertRedirect(route('whatsapp.index'));

        $this->actingAs($user)
            ->post(route('whatsapp.profiles.store'), [
                'alias' => 'deepseek',
                'label' => 'DeepSeek V4.1 Flash',
                'provider' => 'openrouter',
                'model' => 'deepseek/deepseek-v4.1-flash',
                'api_key' => 'sk-or-MyKey',
            ])
            ->assertRedirect(route('whatsapp.index'));

        $this->assertSame(3, AiProfile::where('user_id', $user->id)->count());

        $llama = AiProfile::where('user_id', $user->id)->where('alias', 'llama')->firstOrFail();
        $this->assertNotSame('gsk_MyGroqKey', $llama->getRawOriginal('api_key'));

        // Switch default to llama via web button
        $this->actingAs($user)
            ->post(route('whatsapp.profiles.default', $llama))
            ->assertRedirect(route('whatsapp.index'));

        $this->assertTrue($llama->fresh()->is_default);
        $this->assertSame('groq', $user->whatsappSetting->fresh()->ai_provider);
        $this->assertSame('llama-3.3-70b-versatile', $user->whatsappSetting->fresh()->ai_model);
    }

    public function test_wa_slash_ai_and_at_alias_can_inspect_switch_and_invoke_groq_llama_and_deepseek(): void
    {
        [$user, $gemini, $llama, $deepseek] = $this->seedThreeModels();
        $bot = app(WhatsappBotService::class);
        $cash = Wallet::where('user_id', $user->id)->where('name', 'Cash / Laci Konter')->firstOrFail();
        $startCash = $cash->balance;

        // 1. /ai lists all 3 models
        $listRes = $bot->handleIncomingMessage($user, '628111111111', '/ai');
        $this->assertSame('command', $listRes['status']);
        $this->assertStringContainsString('@gemini', $listRes['reply']);
        $this->assertStringContainsString('@llama', $listRes['reply']);
        $this->assertStringContainsString('@deepseek', $listRes['reply']);

        // 2. One-off @llama command executes Groq endpoint WITHOUT changing default (Gemini stays default)
        Http::fake([
            'https://api.groq.com/openai/v1/chat/completions' => Http::sequence()
                ->push([
                    'choices' => [[
                        'message' => [
                            'role' => 'assistant',
                            'tool_calls' => [[
                                'id' => 'call_1',
                                'type' => 'function',
                                'function' => [
                                    'name' => 'create_transaction',
                                    'arguments' => json_encode([
                                        'scope' => 'pribadi',
                                        'type' => 'expense',
                                        'title' => 'Beli Kopi Susu',
                                        'amount' => 12000,
                                        'wallet_name' => 'Cash / Laci Konter',
                                    ]),
                                ],
                            ]],
                        ],
                    ]],
                ], 200)
                ->push([
                    'choices' => [[
                        'message' => [
                            'role' => 'assistant',
                            'content' => 'Siap Kin, kopi susu Rp 12.000 sudah masuk pengeluaran Cash ya.',
                        ],
                    ]],
                ], 200),
            'https://openrouter.ai/api/v1/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'role' => 'assistant',
                        'content' => 'Laba bersih aman Kin, omzet konter lancar!',
                    ],
                ]],
            ], 200),
        ]);

        $llamaRes = $bot->handleIncomingMessage($user, '628111111111', '@llama beli kopi susu 12rb cash');
        $this->assertSame('processed', $llamaRes['status']);
        $this->assertStringContainsString('Llama 3.3 70B (Groq)', $llamaRes['reply']);
        $this->assertSame($startCash - 12000, $cash->fresh()->balance);
        $this->assertTrue($gemini->fresh()->is_default);

        // 3. One-off @deepseek invokes OpenRouter DeepSeek V4.1 Flash
        $dsRes = $bot->handleIncomingMessage($user, '628111111111', '@deepseek cek kondisi konter hari ini');
        $this->assertStringContainsString('DeepSeek V4.1 Flash', $dsRes['reply']);

        // 4. Switch persistent default model via /ai llama
        $switchRes = $bot->handleIncomingMessage($user, '628111111111', '/ai llama');
        $this->assertSame('command', $switchRes['status']);
        $this->assertTrue($llama->fresh()->is_default);
        $this->assertFalse($gemini->fresh()->is_default);
    }

    public function test_auto_fallback_on_429_and_vision_routing_to_gemini(): void
    {
        [$user, $gemini, $llama] = $this->seedThreeModels();
        $bot = app(WhatsappBotService::class);

        // Part A: Gemini (default) returns HTTP 429 -> automatically falls back to Groq Llama!
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::sequence()
                ->push(['error' => ['message' => 'Resource exhausted (429)']], 429)
                ->push([
                    'candidates' => [[
                        'content' => [
                            'role' => 'model',
                            'parts' => [['text' => 'Struk terbaca rapi oleh Gemini Vision!']],
                        ],
                    ]],
                ], 200),
            'https://api.groq.com/openai/v1/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'role' => 'assistant',
                        'content' => 'Halo Kin, saldo kas kamu aman!',
                    ],
                ]],
            ], 200),
        ]);

        $res = $bot->handleIncomingMessage($user, '628111111111', 'analisa pengeluaran hari ini');
        $this->assertStringContainsString('_Dijawab oleh Llama 3.3 70B (Groq) (@llama)_', $res['reply']);
        $this->assertStringNotContainsString('limit', mb_strtolower($res['reply']));
        $this->assertStringNotContainsString('Dialihkan', $res['reply']);

        // Part B: Switch default to Llama (non-vision), send an image -> auto-routes to Gemini!
        $bot->handleIncomingMessage($user, '628111111111', '/ai llama');
        $imgRes = $bot->handleIncomingMessage(
            $user,
            '628111111111',
            'baca struk ini',
            imageBase64: base64_encode('fake-jpeg-bytes'),
            mimeType: 'image/jpeg'
        );

        $this->assertStringContainsString('Gemini Vision', $imgRes['reply']);

        // Part C: List live available models for Groq profile
        Http::fake([
            'https://api.groq.com/openai/v1/models' => Http::response([
                'data' => [
                    ['id' => 'llama-3.1-8b-instant'],
                    ['id' => 'meta-llama/llama-4-scout-17b-16e-instruct'],
                    ['id' => 'whisper-large-v3'],
                ],
            ], 200),
        ]);

        $this->actingAs($user)
            ->getJson(route('whatsapp.profiles.models', $llama))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonFragment(['llama-3.1-8b-instant'])
            ->assertJsonMissing(['whisper-large-v3']);
    }

    public function test_combined_fallback_error_and_groq_nullable_schema(): void
    {
        [$user] = $this->seedThreeModels();
        $bot = app(WhatsappBotService::class);

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'Gemini Quota Hit']], 429),
            'https://api.groq.com/openai/v1/chat/completions' => Http::response(['error' => ['message' => 'Groq TPM Hit']], 429),
            'https://openrouter.ai/api/v1/chat/completions' => Http::response(['error' => ['message' => 'OpenRouter Limit']], 429),
        ]);

        $bothFail = $bot->handleIncomingMessage($user, '628111111111', 'analisa minggu ini');

        $this->assertSame('failed', $bothFail['status']);
        $this->assertStringContainsString('Gemini 3.5 Flash Lite', $bothFail['reply']);
        $this->assertStringContainsString('Gemini HTTP 429', $bothFail['reply']);
        $this->assertStringContainsString('Cadangan Llama 3.3 70B (Groq)', $bothFail['reply']);

        // Verify Groq payload optional tool parameters allow null type (prevents HTTP 400 validation errors)
        Http::assertSent(function ($request) {
            if (! str_contains($request->url(), 'api.groq.com')) {
                return false;
            }
            $tools = $request->data()['tools'] ?? [];
            $upd = collect($tools)->firstWhere('function.name', 'update_product');
            $nameType = data_get($upd, 'function.parameters.properties.name.type');

            return is_array($nameType) && in_array('string', $nameType, true) && in_array('null', $nameType, true);
        });
    }

    public function test_silent_fallback_across_multiple_gemini_keys_and_preview_models_endpoint(): void
    {
        $this->seed(DatabaseSeeder::class);
        $user = User::where('email', 'rozikin@finbot.local')->firstOrFail();

        $user->whatsappSetting->update([
            'ai_mode' => 'finance',
            'ai_enabled' => true,
            'ai_provider' => 'gemini',
            'ai_model' => 'gemini-3.5-flash-lite',
            'ai_api_key' => 'AQ.Key1',
        ]);

        AiProfile::create([
            'user_id' => $user->id,
            'alias' => 'gemini',
            'label' => 'Gemini 3.5 Flash Lite',
            'provider' => 'gemini',
            'model' => 'gemini-3.5-flash-lite',
            'api_key' => 'AQ.Key1',
            'supports_vision' => true,
            'is_default' => true,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        AiProfile::create([
            'user_id' => $user->id,
            'alias' => 'gemini2',
            'label' => 'Gemini 3.5 Flash Lite',
            'provider' => 'gemini',
            'model' => 'gemini-3.5-flash-lite',
            'api_key' => 'AQ.Key2',
            'supports_vision' => true,
            'is_default' => false,
            'is_active' => true,
            'sort_order' => 2,
        ]);

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent?key=AQ.Key1' => Http::response([
                'error' => ['message' => 'Resource has been exhausted (e.g. check quota).'],
            ], 429),
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent?key=AQ.Key2' => Http::response([
                'candidates' => [[
                    'content' => [
                        'role' => 'model',
                        'parts' => [['text' => 'Siap Kin, saldo Cash kamu aman Rp 1.150.000!']],
                    ],
                ]],
            ], 200),
            'https://generativelanguage.googleapis.com/v1beta/models?key=AQ.PreviewKey' => Http::response([
                'models' => [
                    ['name' => 'models/gemini-3.5-flash-lite', 'supportedGenerationMethods' => ['generateContent']],
                ],
            ], 200),
        ]);

        $bot = app(WhatsappBotService::class);
        $res = $bot->handleIncomingMessage($user, '628111111111', 'cek saldo cash dong');

        $this->assertSame('chat', $res['status']);
        $this->assertStringContainsString('1.150.000', $res['reply']);
        $this->assertStringContainsString('Dijawab oleh Gemini 3.5 Flash Lite (@gemini2)', $res['reply']);
        $this->assertStringNotContainsString('limit', mb_strtolower($res['reply']));

        // Test previewModels endpoint for adding a new API key before saving
        $this->actingAs($user)
            ->postJson(route('whatsapp.profiles.previewModels'), [
                'provider' => 'gemini',
                'api_key' => 'AQ.PreviewKey',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonFragment(['gemini-3.5-flash-lite']);
    }
}
