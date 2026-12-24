<?php

namespace App\Services;

use App\Models\OrderReminder;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Throwable;

class OrderReminderService
{
    public const TZ = 'Asia/Jakarta';

    public function createFromCommand(
        User $user,
        string $senderNumber,
        string $customerName,
        string $description,
        string $timeExpression,
        ?CarbonImmutable $now = null,
    ): OrderReminder {
        $cleanName = DebtService::formatDisplayName($customerName);
        $cleanDesc = trim($description);
        $scheduledAt = $this->parseWibTime($timeExpression, $now);

        if ($cleanName === '' || $cleanDesc === '') {
            throw new InvalidArgumentException('Nama pemesan dan deskripsi pesanan wajib diisi.');
        }

        if (! $scheduledAt) {
            throw new InvalidArgumentException(
                "Format jam \"{$timeExpression}\" belum dikenali. Contoh: `7wib`, `07:30`, `19wib`, atau `besok 8wib`."
            );
        }

        $recipient = WhatsappBotService::normalizePhone($senderNumber)
            ?: WhatsappBotService::normalizePhone((string) $user->whatsapp_number)
            ?: trim($senderNumber);

        return OrderReminder::create([
            'user_id' => $user->id,
            'customer_name' => $cleanName,
            'normalized_name' => DebtService::normalizeName($cleanName),
            'description' => $cleanDesc,
            'recipient_number' => $recipient,
            'scheduled_at' => $scheduledAt,
            'next_remind_at' => $scheduledAt,
            'reminder_count' => 0,
            'status' => 'pending',
        ]);
    }

    public function parseWibTime(string $raw, ?CarbonImmutable $now = null): ?CarbonImmutable
    {
        $nowWib = $now?->setTimezone(self::TZ) ?? CarbonImmutable::now(self::TZ);
        $lower = mb_strtolower(trim($raw));
        if ($lower === '') {
            return null;
        }

        $forceTomorrow = str_contains($lower, 'besok');
        $cleaned = preg_replace('/(?:\b|(?<=\d))(besok|hari\s+ini|nanti|pukul|jam|puk|wib|pagi|siang|sore|malam)\b/iu', ' ', $lower) ?? $lower;
        $cleaned = trim((string) (preg_replace('/\s+/', ' ', $cleaned) ?? $cleaned));

        if (! preg_match('/^(\d{1,2})(?:[:.](\d{1,2}))?$/', $cleaned, $m)) {
            return null;
        }

        $hour = (int) $m[1];
        $minute = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : 0;

        if ($hour < 0 || $hour > 23 || $minute < 0 || $minute > 59) {
            return null;
        }

        // Handle "sore"/"malam" 12h convenience if user wrote e.g. "7 malam wib" -> 19:00
        if ((str_contains($lower, 'malam') || str_contains($lower, 'sore')) && $hour >= 1 && $hour <= 11) {
            $hour += 12;
        }

        $target = $nowWib->setTime($hour, $minute, 0);

        if ($forceTomorrow || $target->lessThanOrEqualTo($nowWib)) {
            $target = $target->addDay();
        }

        return $target;
    }

    /**
     * @return array{
     *     ok: bool,
     *     ambiguous: bool,
     *     completed: Collection<int, OrderReminder>,
     *     candidates: Collection<int, OrderReminder>,
     * }
     */
    public function completeByQuery(User $user, string $query, ?CarbonImmutable $now = null): array
    {
        $nowWib = $now?->setTimezone(self::TZ) ?? CarbonImmutable::now(self::TZ);
        $clean = trim($query);

        $pending = $user->orderReminders()
            ->where('status', 'pending')
            ->orderBy('scheduled_at')
            ->get();

        if ($pending->isEmpty()) {
            return [
                'ok' => false,
                'ambiguous' => false,
                'completed' => collect(),
                'candidates' => collect(),
            ];
        }

        $matches = collect();
        if (preg_match('/^#?(\d+)$/', $clean, $m)) {
            $matches = $pending->where('id', (int) $m[1])->values();
        } else {
            $needle = DebtService::normalizeName($clean);
            if ($needle !== '') {
                $matches = $pending->where('normalized_name', $needle)->values();
                if ($matches->isEmpty()) {
                    $matches = $pending->filter(
                        fn (OrderReminder $r) => str_contains($r->normalized_name, $needle) || str_contains($needle, $r->normalized_name)
                    )->values();
                }
            }
        }

        if ($matches->isEmpty()) {
            return [
                'ok' => false,
                'ambiguous' => false,
                'completed' => collect(),
                'candidates' => $pending,
            ];
        }

        if ($matches->pluck('normalized_name')->unique()->count() > 1) {
            return [
                'ok' => false,
                'ambiguous' => true,
                'completed' => collect(),
                'candidates' => $matches,
            ];
        }

        $ids = $matches->pluck('id')->all();
        OrderReminder::where('user_id', $user->id)
            ->whereIn('id', $ids)
            ->where('status', 'pending')
            ->update([
                'status' => 'completed',
                'completed_at' => $nowWib,
                'next_remind_at' => null,
            ]);

        $completed = OrderReminder::where('user_id', $user->id)->whereIn('id', $ids)->get();

        return [
            'ok' => true,
            'ambiguous' => false,
            'completed' => $completed,
            'candidates' => collect(),
        ];
    }

    /**
     * Collect all due pending reminders ready to send right now.
     *
     * @return list<array{id: int, to: string, message: string, attempt: int}>
     */
    public function getDuePayloads(?CarbonImmutable $now = null): array
    {
        $nowWib = $now?->setTimezone(self::TZ) ?? CarbonImmutable::now(self::TZ);

        $due = OrderReminder::query()
            ->with('user')
            ->where('status', 'pending')
            ->whereNotNull('next_remind_at')
            ->where('next_remind_at', '<=', $nowWib)
            ->orderBy('next_remind_at')
            ->limit(25)
            ->get();

        $out = [];
        foreach ($due as $reminder) {
            $to = WhatsappBotService::normalizePhone((string) $reminder->recipient_number)
                ?: WhatsappBotService::normalizePhone((string) $reminder->user?->whatsapp_number);

            if ($to === '') {
                continue;
            }

            $attempt = (int) $reminder->reminder_count + 1;
            $out[] = [
                'id' => $reminder->id,
                'to' => $to,
                'attempt' => $attempt,
                'message' => $this->buildReminderMessage($reminder, $attempt, $nowWib),
            ];
        }

        return $out;
    }

    public function markDispatched(OrderReminder $reminder, ?CarbonImmutable $now = null): OrderReminder
    {
        $nowWib = $now?->setTimezone(self::TZ) ?? CarbonImmutable::now(self::TZ);

        return DB::transaction(function () use ($reminder, $nowWib): OrderReminder {
            $locked = OrderReminder::whereKey($reminder->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'pending') {
                return $locked;
            }

            $base = $locked->next_remind_at
                ? CarbonImmutable::parse($locked->next_remind_at)->setTimezone(self::TZ)
                : $nowWib;

            $next = $base->addHour();
            while ($next->lessThanOrEqualTo($nowWib)) {
                $next = $next->addHour();
            }

            $locked->update([
                'reminder_count' => (int) $locked->reminder_count + 1,
                'last_reminded_at' => $nowWib,
                'next_remind_at' => $next,
            ]);

            return $locked->fresh() ?? $locked;
        });
    }

    public function buildReminderMessage(OrderReminder $reminder, int $attemptNumber, ?CarbonImmutable $now = null): string
    {
        $nowWib = $now?->setTimezone(self::TZ) ?? CarbonImmutable::now(self::TZ);
        $userName = trim((string) ($reminder->user?->name ?? ''));
        $shortCall = ($userName !== '' && str_ends_with(mb_strtolower($userName), 'kin'))
            ? 'Kin'
            : ($userName !== '' ? $userName : 'Kin');

        $schedWib = CarbonImmutable::parse($reminder->scheduled_at)->setTimezone(self::TZ);
        $schedTimeStr = $schedWib->format('H:i').' WIB';
        $nowTimeStr = $nowWib->format('H:i').' WIB';
        $name = $reminder->customer_name;
        $desc = $reminder->description;
        $doneCmd = 'pesanan '.mb_strtolower($name).' selesai';

        $elapsedHours = max(1, $attemptNumber - 1);

        $templateIndex = ($attemptNumber - 1) % 6;
        [$header, $intro] = match ($templateIndex) {
            0 => [
                "🔔 *Waktunya Proses Pesanan, {$shortCall}!*",
                "Halo {$shortCall}, sekarang sudah pukul *{$nowTimeStr}*. Ada pesanan pelanggan yang dijadwalkan untuk segera diproses:",
            ],
            1 => [
                "⏰ *Pengingat Pesanan (Sudah +1 Jam)*",
                "Jangan sampai terlewat ya {$shortCall}, pesanan dari *{$name}* sejak pukul {$schedTimeStr} sepertinya belum ditandai selesai:",
            ],
            2 => [
                "📌 *Halo {$shortCall}, Cek Pesanan Ini Yuk!*",
                "Sudah sekitar {$elapsedHours} jam dari jadwal ({$schedTimeStr}). Kalau pesanan *{$name}* sudah beres diproses, jangan lupa konfirmasi selesai ya:",
            ],
            3 => [
                "🛎️ *Follow-Up Pesanan Pelanggan*",
                "{$shortCall}, sekadar ngingetin lagi biar pelanggan nggak kelamaan nunggu — antrean pesanan berikut masih aktif:",
            ],
            4 => [
                "📣 *Update Status Pesanan, {$shortCall}?*",
                "Masih ada pesanan atas nama *{$name}* sejak pukul {$schedTimeStr} yang menunggu penyelesaianmu:",
            ],
            default => [
                "✨ *Reminder Berkala Pesanan (#{$attemptNumber})*",
                "Halo {$shortCall}, memastikan lagi pukul {$nowTimeStr} apakah pesanan *{$name}* di bawah ini sudah berhasil diproses:",
            ],
        };

        return implode("\n", [
            $header,
            $intro,
            '',
            "• *Pemesan:* {$name}",
            "• *Pesanan:* {$desc}",
            "• *Jadwal Awal:* {$schedTimeStr} (Pengingat ke-{$attemptNumber})",
            '',
            "Kalau sudah beres, balas: `{$doneCmd}`",
        ]);
    }

    public function dispatchViaGateway(?CarbonImmutable $now = null): int
    {
        $due = $this->getDuePayloads($now);
        if ($due === []) {
            return 0;
        }

        $gatewayUrl = rtrim((string) config('services.whatsapp.gateway_url', 'http://127.0.0.1:3001'), '/');
        $secret = (string) config('services.whatsapp.webhook_secret', '');
        $sentCount = 0;

        foreach ($due as $item) {
            try {
                $pending = Http::timeout(8);
                if ($secret !== '') {
                    $pending = $pending->withHeaders(['X-Finbot-Secret' => $secret]);
                }
                $res = $pending->post("{$gatewayUrl}/send", [
                    'to' => $item['to'],
                    'message' => $item['message'],
                ]);

                if ($res->successful() && (bool) $res->json('ok', false)) {
                    $reminder = OrderReminder::find($item['id']);
                    if ($reminder) {
                        $this->markDispatched($reminder, $now);
                        $sentCount++;
                    }
                }
            } catch (Throwable) {
                continue;
            }
        }

        return $sentCount;
    }
}
