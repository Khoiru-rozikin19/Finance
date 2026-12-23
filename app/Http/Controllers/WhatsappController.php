<?php

namespace App\Http\Controllers;

use App\Models\AiProfile;
use App\Services\AiParserService;
use App\Services\WhatsappBotService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

class WhatsappController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $setting = $user->whatsappSetting()->firstOrCreate(
            ['user_id' => $user->id],
            [
                'allowed_numbers' => $user->whatsapp_number ? [$user->whatsapp_number] : [],
                'ai_provider' => 'none',
                'ai_enabled' => false,
                'connection_status' => 'disconnected',
                'gateway_url' => (string) config('services.whatsapp.gateway_url', 'http://127.0.0.1:3001'),
                'webhook_secret' => Str::random(32),
            ]
        );

        if (empty($setting->webhook_secret)) {
            $setting->update(['webhook_secret' => Str::random(32)]);
        }

        $wallets = $user->wallets()->where('is_active', true)->get();
        $waLogs = $user->waLogs()->with('transaction.category')->latest()->limit(15)->get();
        $aiProfiles = $user->aiProfiles()->get();
        $gatewayStatus = $this->fetchGatewayStatus($setting->gateway_url);

        return view('whatsapp.index', [
            'user' => $user,
            'setting' => $setting,
            'wallets' => $wallets,
            'waLogs' => $waLogs,
            'aiProfiles' => $aiProfiles,
            'gatewayStatus' => $gatewayStatus,
            'envWebhookSecretConfigured' => ! empty(config('services.whatsapp.webhook_secret')),
        ]);
    }

    public function gatewayStatus(Request $request): JsonResponse
    {
        $user = $request->user();
        $setting = $user->whatsappSetting;
        $url = $setting?->gateway_url ?: (string) config('services.whatsapp.gateway_url', 'http://127.0.0.1:3001');

        $payload = $this->fetchGatewayStatus($url);

        if ($setting && ($payload['reachable'] ?? false)) {
            $mappedStatus = match ($payload['status'] ?? '') {
                'ready' => 'connected',
                'qr' => 'qr_pending',
                default => 'disconnected',
            };

            $updates = ['connection_status' => $mappedStatus];
            if ($mappedStatus === 'connected') {
                $updates['last_connected_at'] = now();
            }
            $setting->update($updates);
        }

        return response()->json($payload);
    }

    public function disconnectGateway(Request $request): RedirectResponse
    {
        $setting = $request->user()->whatsappSetting;
        $url = rtrim($setting?->gateway_url ?: (string) config('services.whatsapp.gateway_url', 'http://127.0.0.1:3001'), '/');

        try {
            Http::timeout(5)->post("{$url}/disconnect");
            $setting?->update(['connection_status' => 'disconnected']);

            return redirect()->route('whatsapp.index')->with('status_wa', 'Sesi WhatsApp di-reset. Silakan scan QR baru jika ingin menghubungkan ulang.');
        } catch (Throwable) {
            return redirect()->route('whatsapp.index')->withErrors(['gateway' => 'Gateway Baileys belum berjalan atau tidak dapat dihubungi di '.$url]);
        }
    }

    public function updateSettings(Request $request, AiParserService $aiParser): RedirectResponse
    {
        $user = $request->user();
        $setting = $user->whatsappSetting()->firstOrCreate(['user_id' => $user->id]);

        $validated = $request->validate([
            'allowed_numbers_text' => ['nullable', 'string', 'max:500'],
            'default_server_wallet_id' => [
                'nullable',
                Rule::exists('wallets', 'id')->where('user_id', $user->id),
            ],
            'ai_mode' => ['required', Rule::in(['off', 'finance', 'chat'])],
            'ai_provider' => ['required', Rule::in(['none', 'gemini', 'groq', 'deepseek', 'openrouter'])],
            'ai_model' => ['nullable', 'string', 'max:120'],
            'ai_api_key' => ['nullable', 'string', 'max:300'],
            'gateway_url' => ['required', 'url', 'max:180'],
        ]);

        $allowed = collect(preg_split('/[,\n;]+/', (string) ($validated['allowed_numbers_text'] ?? '')) ?: [])
            ->map(fn (string $num) => WhatsappBotService::normalizePhone($num))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $hasActiveProfile = $user->aiProfiles()->where('is_active', true)->get()->contains(fn (AiProfile $p) => ! empty($p->api_key));
        $aiMode = ($validated['ai_provider'] === 'none' && ! $hasActiveProfile) ? 'off' : $validated['ai_mode'];

        $updates = [
            'allowed_numbers' => $allowed,
            'default_server_wallet_id' => $validated['default_server_wallet_id'] ?: null,
            'ai_provider' => $validated['ai_provider'],
            'ai_model' => trim((string) ($validated['ai_model'] ?? '')) ?: null,
            'ai_mode' => $aiMode,
            'ai_enabled' => $aiMode !== 'off',
            'gateway_url' => rtrim($validated['gateway_url'], '/'),
        ];

        if ($request->boolean('clear_api_key')) {
            $updates['ai_api_key'] = null;
            if (! $hasActiveProfile) {
                $updates['ai_mode'] = 'off';
                $updates['ai_enabled'] = false;
            }
        } elseif (! empty(trim((string) ($validated['ai_api_key'] ?? '')))) {
            $updates['ai_api_key'] = trim((string) $validated['ai_api_key']);
        }

        $setting->update($updates);
        $this->syncDefaultProfileFromSettings($user, $setting);
        $aiParser->clearMemory($user);

        return redirect()
            ->route('whatsapp.index')
            ->with('status_wa', 'Pengaturan Bot WhatsApp & Mode AI berhasil disimpan.');
    }

    public function storeProfile(Request $request, AiParserService $aiParser): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'alias' => [
                'required',
                'string',
                'max:32',
                'regex:/^[a-zA-Z0-9._-]+$/',
                Rule::unique('ai_profiles', 'alias')->where('user_id', $user->id),
            ],
            'label' => ['required', 'string', 'max:80'],
            'provider' => ['required', Rule::in(['gemini', 'groq', 'deepseek', 'openrouter'])],
            'model' => ['required', 'string', 'max:120'],
            'api_key' => ['required', 'string', 'max:300'],
            'make_default' => ['nullable', 'boolean'],
        ], [
            'alias.unique' => 'Alias @ tersebut sudah dipakai profil model lain.',
            'alias.regex' => 'Alias hanya boleh huruf, angka, titik, garis bawah, atau strip (tanpa spasi/@).',
            'api_key.required' => 'API Key untuk model ini wajib diisi.',
        ]);

        $hasAnyProfile = $user->aiProfiles()->exists();
        $makeDefault = $request->boolean('make_default') || ! $hasAnyProfile;

        if ($makeDefault) {
            $user->aiProfiles()->update(['is_default' => false]);
        }

        $profile = AiProfile::create([
            'user_id' => $user->id,
            'alias' => mb_strtolower(trim($validated['alias'])),
            'label' => trim($validated['label']),
            'provider' => $validated['provider'],
            'model' => trim($validated['model']),
            'api_key' => trim($validated['api_key']),
            'supports_vision' => AiProfile::providerSupportsVision($validated['provider']),
            'is_default' => $makeDefault,
            'is_active' => true,
            'sort_order' => ((int) $user->aiProfiles()->max('sort_order')) + 1,
        ]);

        if ($makeDefault) {
            $this->syncSettingsFromDefaultProfile($user, $profile);
        }
        $aiParser->clearMemory($user);

        return redirect()
            ->route('whatsapp.index')
            ->with('status_wa', "Profil AI \"{$profile->label}\" (@{$profile->alias}) berhasil ditambahkan.");
    }

    public function updateProfile(Request $request, AiProfile $aiProfile, AiParserService $aiParser): RedirectResponse
    {
        $user = $request->user();
        if ($aiProfile->user_id !== $user->id) {
            abort(403);
        }

        $validated = $request->validate([
            'alias' => [
                'required',
                'string',
                'max:32',
                'regex:/^[a-zA-Z0-9._-]+$/',
                Rule::unique('ai_profiles', 'alias')->where('user_id', $user->id)->ignore($aiProfile->id),
            ],
            'label' => ['required', 'string', 'max:80'],
            'provider' => ['required', Rule::in(['gemini', 'groq', 'deepseek', 'openrouter'])],
            'model' => ['required', 'string', 'max:120'],
            'api_key' => ['nullable', 'string', 'max:300'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $updates = [
            'alias' => mb_strtolower(trim($validated['alias'])),
            'label' => trim($validated['label']),
            'provider' => $validated['provider'],
            'model' => trim($validated['model']),
            'supports_vision' => AiProfile::providerSupportsVision($validated['provider']),
            'is_active' => $request->has('is_active') ? $request->boolean('is_active') : $aiProfile->is_active,
        ];

        if (! empty(trim((string) ($validated['api_key'] ?? '')))) {
            $updates['api_key'] = trim((string) $validated['api_key']);
        }

        $aiProfile->update($updates);

        if ($aiProfile->is_default) {
            $this->syncSettingsFromDefaultProfile($user, $aiProfile->fresh() ?? $aiProfile);
        }
        $aiParser->clearMemory($user);

        return redirect()
            ->route('whatsapp.index')
            ->with('status_wa', "Profil AI \"{$aiProfile->label}\" (@{$aiProfile->alias}) diperbarui.");
    }

    public function setDefaultProfile(Request $request, AiProfile $aiProfile, AiParserService $aiParser): RedirectResponse
    {
        $user = $request->user();
        if ($aiProfile->user_id !== $user->id) {
            abort(403);
        }

        $user->aiProfiles()->update(['is_default' => false]);
        $aiProfile->update(['is_default' => true, 'is_active' => true]);
        $this->syncSettingsFromDefaultProfile($user, $aiProfile);
        $aiParser->clearMemory($user);

        return redirect()
            ->route('whatsapp.index')
            ->with('status_wa', "Model AI utama dipindahkan ke \"{$aiProfile->label}\" (@{$aiProfile->alias}).");
    }

    public function destroyProfile(Request $request, AiProfile $aiProfile, AiParserService $aiParser): RedirectResponse
    {
        $user = $request->user();
        if ($aiProfile->user_id !== $user->id) {
            abort(403);
        }

        $wasDefault = $aiProfile->is_default;
        $label = $aiProfile->label;
        $aiProfile->delete();

        if ($wasDefault) {
            $next = $user->aiProfiles()->where('is_active', true)->first();
            if ($next) {
                $next->update(['is_default' => true]);
                $this->syncSettingsFromDefaultProfile($user, $next);
            }
        }
        $aiParser->clearMemory($user);

        return redirect()
            ->route('whatsapp.index')
            ->with('status_wa', "Profil AI \"{$label}\" dihapus.");
    }

    public function previewModelsForKey(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'provider' => ['required', Rule::in(['gemini', 'groq', 'deepseek', 'openrouter'])],
            'api_key' => ['required', 'string', 'max:300'],
        ], [
            'api_key.required' => 'Tempel API Key terlebih dahulu sebelum mengecek daftar model.',
        ]);

        return $this->fetchProviderModelsJson($validated['provider'], trim($validated['api_key']));
    }

    public function listAvailableModels(Request $request, AiProfile $aiProfile): JsonResponse
    {
        if ($aiProfile->user_id !== $request->user()->id) {
            abort(403);
        }

        $apiKey = trim((string) $aiProfile->api_key);
        if ($apiKey === '') {
            return response()->json(['ok' => false, 'error' => 'API Key profil ini belum diisi.'], 422);
        }

        return $this->fetchProviderModelsJson($aiProfile->provider, $apiKey);
    }

    private function fetchProviderModelsJson(string $provider, string $apiKey): JsonResponse
    {
        try {
            if ($provider === 'gemini') {
                $res = Http::timeout(10)->get('https://generativelanguage.googleapis.com/v1beta/models?key='.urlencode($apiKey));
                if (! $res->successful()) {
                    $msg = (string) data_get($res->json(), 'error.message', "Gemini HTTP {$res->status()}");

                    return response()->json(['ok' => false, 'error' => $msg], 422);
                }

                $models = collect($res->json('models', []))
                    ->filter(fn ($m) => in_array('generateContent', (array) ($m['supportedGenerationMethods'] ?? []), true))
                    ->map(fn ($m) => str_replace('models/', '', (string) ($m['name'] ?? '')))
                    ->filter()
                    ->values()
                    ->take(25)
                    ->all();

                return response()->json(['ok' => true, 'models' => $models]);
            }

            $modelsEndpoint = match ($provider) {
                'deepseek' => 'https://api.deepseek.com/v1/models',
                'openrouter' => 'https://openrouter.ai/api/v1/models',
                default => 'https://api.groq.com/openai/v1/models',
            };

            $res = Http::timeout(10)->withToken($apiKey)->get($modelsEndpoint);
            if (! $res->successful()) {
                $msg = (string) data_get($res->json(), 'error.message', "HTTP {$res->status()}");

                return response()->json(['ok' => false, 'error' => $msg], 422);
            }

            $models = collect($res->json('data', []))
                ->map(fn ($m) => (string) ($m['id'] ?? ''))
                ->filter(fn ($id) => $id !== ''
                    && ! str_contains($id, 'whisper')
                    && ! str_contains($id, 'tts')
                    && ! str_contains($id, 'guard')
                    && ! str_contains($id, 'safeguard'))
                ->values()
                ->take(30)
                ->all();

            return response()->json(['ok' => true, 'models' => $models]);
        } catch (Throwable $e) {
            return response()->json(['ok' => false, 'error' => 'Gagal menghubungi API provider: '.$e->getMessage()], 500);
        }
    }

    private function syncDefaultProfileFromSettings(\App\Models\User $user, \App\Models\WhatsappSetting $setting): void
    {
        if (empty($setting->ai_api_key) || $setting->ai_provider === 'none') {
            return;
        }

        $default = $user->aiProfiles()->where('is_default', true)->first();
        $modelName = $setting->ai_model ?: ($setting->ai_provider === 'groq' ? 'llama-3.3-70b-versatile' : 'gemini-3.5-flash-lite');

        if ($default) {
            $default->update([
                'provider' => $setting->ai_provider,
                'model' => $modelName,
                'api_key' => $setting->ai_api_key,
                'supports_vision' => AiProfile::providerSupportsVision($setting->ai_provider),
            ]);

            return;
        }

        $alias = match ($setting->ai_provider) {
            'groq' => 'llama',
            'deepseek' => 'deepseek',
            'openrouter' => 'openrouter',
            default => 'gemini',
        };

        AiProfile::updateOrCreate(
            ['user_id' => $user->id, 'alias' => $alias],
            [
                'label' => match ($setting->ai_provider) {
                    'groq' => 'Llama 3.3 (Groq)',
                    'deepseek' => 'DeepSeek V4.1 Flash',
                    'openrouter' => 'OpenRouter AI',
                    default => 'Gemini 3.5 Flash Lite',
                },
                'provider' => $setting->ai_provider,
                'model' => $modelName,
                'api_key' => $setting->ai_api_key,
                'supports_vision' => AiProfile::providerSupportsVision($setting->ai_provider),
                'is_default' => true,
                'is_active' => true,
                'sort_order' => 1,
            ]
        );
    }

    private function syncSettingsFromDefaultProfile(\App\Models\User $user, AiProfile $profile): void
    {
        $setting = $user->whatsappSetting()->firstOrCreate(['user_id' => $user->id]);
        $updates = [
            'ai_provider' => $profile->provider,
            'ai_model' => $profile->model,
            'ai_api_key' => $profile->api_key,
        ];

        if ($setting->effectiveAiMode() === 'off') {
            $updates['ai_mode'] = 'finance';
            $updates['ai_enabled'] = true;
        }

        $setting->update($updates);
    }

    public function testSimulator(Request $request, WhatsappBotService $bot): RedirectResponse
    {
        $validated = $request->validate([
            'message' => ['required', 'string', 'max:500'],
            'save_to_db' => ['nullable', 'boolean'],
        ], [
            'message.required' => 'Tulis contoh pesan WhatsApp yang ingin diuji.',
        ]);

        $user = $request->user();
        $dryRun = ! $request->boolean('save_to_db');
        $sender = $user->whatsapp_number ?: '628000000000';

        $result = $bot->handleIncomingMessage(
            user: $user,
            senderNumber: $sender,
            rawText: $validated['message'],
            dryRun: $dryRun
        );

        return redirect()
            ->route('whatsapp.index')
            ->with('wa_test_result', $result['reply'])
            ->with('wa_test_input', $validated['message']);
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchGatewayStatus(string $gatewayUrl): array
    {
        $url = rtrim($gatewayUrl, '/');

        try {
            $res = Http::timeout(2)->get("{$url}/status");
            if ($res->successful()) {
                $data = $res->json() ?? [];
                $data['reachable'] = true;

                return $data;
            }
        } catch (Throwable) {
            // Gateway offline or not yet started
        }

        return [
            'reachable' => false,
            'status' => 'offline',
            'qr_data_url' => null,
            'phone' => null,
        ];
    }
}
