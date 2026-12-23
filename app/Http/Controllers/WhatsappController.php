<?php

namespace App\Http\Controllers;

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
        $gatewayStatus = $this->fetchGatewayStatus($setting->gateway_url);

        return view('whatsapp.index', [
            'user' => $user,
            'setting' => $setting,
            'wallets' => $wallets,
            'waLogs' => $waLogs,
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
            'ai_provider' => ['required', Rule::in(['none', 'gemini', 'groq'])],
            'ai_model' => ['nullable', 'string', 'max:80'],
            'ai_api_key' => ['nullable', 'string', 'max:300'],
            'gateway_url' => ['required', 'url', 'max:180'],
        ]);

        $allowed = collect(preg_split('/[,\n;]+/', (string) ($validated['allowed_numbers_text'] ?? '')) ?: [])
            ->map(fn (string $num) => WhatsappBotService::normalizePhone($num))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $aiMode = $validated['ai_provider'] === 'none' ? 'off' : $validated['ai_mode'];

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
            $updates['ai_mode'] = 'off';
            $updates['ai_enabled'] = false;
        } elseif (! empty(trim((string) ($validated['ai_api_key'] ?? '')))) {
            $updates['ai_api_key'] = trim((string) $validated['ai_api_key']);
        }

        $setting->update($updates);
        $aiParser->clearMemory($user);

        return redirect()
            ->route('whatsapp.index')
            ->with('status_wa', 'Pengaturan Bot WhatsApp & Mode AI berhasil disimpan.');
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
