<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OrderReminder;
use App\Models\User;
use App\Services\OrderReminderService;
use App\Services\WhatsappBotService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WhatsappWebhookController extends Controller
{
    public function handle(Request $request, WhatsappBotService $bot): JsonResponse
    {
        $validated = $request->validate([
            'sender_number' => ['required', 'string', 'max:40'],
            'message' => ['nullable', 'string', 'max:2000'],
            'image_base64' => ['nullable', 'string'],
            'mime_type' => ['nullable', 'string', 'max:80'],
            'is_self' => ['nullable', 'boolean'],
        ]);

        $providedSecret = (string) $request->header('X-Finbot-Secret', '');
        $envSecret = (string) config('services.whatsapp.webhook_secret', '');

        if ($envSecret !== '' && ! hash_equals($envSecret, $providedSecret)) {
            return response()->json(['ok' => false, 'error' => 'Unauthorized webhook secret'], 401);
        }

        $sender = (string) $validated['sender_number'];
        $user = $bot->resolveUserByPhone($sender);

        // If user scans QR with their own phone and messages themselves ("Message Yourself"),
        // allow single-owner fallback when gateway marks `is_self = true` AND webhook secret matches.
        if (! $user && $request->boolean('is_self')) {
            $user = User::with('whatsappSetting')->orderBy('id')->first();
        }

        if (! $user) {
            return response()->json([
                'ok' => false,
                'status' => 'ignored',
                'reply' => null,
                'error' => 'Nomor pengirim tidak terdaftar di whitelist.',
            ], 200);
        }

        if ($envSecret === '') {
            $userSecret = (string) ($user->whatsappSetting?->webhook_secret ?? '');
            if ($userSecret === '' || ! hash_equals($userSecret, $providedSecret)) {
                return response()->json(['ok' => false, 'error' => 'Unauthorized webhook secret'], 401);
            }
        }

        $result = $bot->handleIncomingMessage(
            user: $user,
            senderNumber: WhatsappBotService::normalizePhone($sender) ?: $sender,
            rawText: (string) ($validated['message'] ?? ''),
            imageBase64: $validated['image_base64'] ?? null,
            mimeType: (string) ($validated['mime_type'] ?? 'image/jpeg'),
            dryRun: false
        );

        return response()->json([
            'ok' => true,
            'status' => $result['status'],
            'reply' => $result['reply'],
            'transaction_id' => $result['transaction']?->id,
        ]);
    }

    public function tickReminders(Request $request, OrderReminderService $reminders): JsonResponse
    {
        $providedSecret = (string) $request->header('X-Finbot-Secret', '');
        $envSecret = (string) config('services.whatsapp.webhook_secret', '');

        if ($envSecret !== '' && ! hash_equals($envSecret, $providedSecret)) {
            return response()->json(['ok' => false, 'error' => 'Unauthorized'], 401);
        }

        return response()->json([
            'ok' => true,
            'reminders' => $reminders->getDuePayloads(),
        ]);
    }

    public function ackReminderSent(Request $request, OrderReminder $reminder, OrderReminderService $reminders): JsonResponse
    {
        $providedSecret = (string) $request->header('X-Finbot-Secret', '');
        $envSecret = (string) config('services.whatsapp.webhook_secret', '');

        if ($envSecret !== '' && ! hash_equals($envSecret, $providedSecret)) {
            return response()->json(['ok' => false, 'error' => 'Unauthorized'], 401);
        }

        $updated = $reminders->markDispatched($reminder);

        return response()->json([
            'ok' => true,
            'id' => $updated->id,
            'reminder_count' => $updated->reminder_count,
            'next_remind_at' => $updated->next_remind_at?->toIso8601String(),
        ]);
    }
}
