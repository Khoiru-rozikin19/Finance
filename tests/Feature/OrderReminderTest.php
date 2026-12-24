<?php

namespace Tests\Feature;

use App\Models\Debt;
use App\Models\OrderReminder;
use App\Models\Transaction;
use App\Models\User;
use App\Services\OrderReminderService;
use App\Services\WhatsappBotService;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderReminderTest extends TestCase
{
    use RefreshDatabase;

    public function test_order_reminder_lifecycle_hourly_variations_and_zero_financial_mutation(): void
    {
        $this->seed(DatabaseSeeder::class);
        $user = User::where('email', 'rozikin@finbot.local')->firstOrFail();

        $txCountBefore = Transaction::where('user_id', $user->id)->count();
        $debtCountBefore = Debt::where('user_id', $user->id)->count();
        $totalBalanceBefore = (int) $user->wallets()->sum('balance');

        // Freeze test time at 2026-12-24 21:41 WIB
        CarbonImmutable::setTestNow(CarbonImmutable::create(2026, 12, 24, 21, 41, 0, 'Asia/Jakarta'));

        $bot = app(WhatsappBotService::class);
        $createRes = $bot->handleIncomingMessage(
            $user,
            '6285136481637',
            'pesanan, Mbak Maryam, paket akrab69 sudah titip uang, 7wib'
        );

        $this->assertSame('command', $createRes['status']);
        $this->assertStringContainsString('Mbak Maryam', $createRes['reply']);
        $this->assertStringContainsString('07:00 WIB', $createRes['reply']);

        // Strictly no financial impact whatsoever
        $this->assertSame($txCountBefore, Transaction::where('user_id', $user->id)->count());
        $this->assertSame($debtCountBefore, Debt::where('user_id', $user->id)->count());
        $this->assertSame($totalBalanceBefore, (int) $user->wallets()->sum('balance'));

        $order = OrderReminder::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('pending', $order->status);
        $this->assertSame('6285136481637', $order->recipient_number);
        $this->assertSame(
            '2026-12-25 07:00:00',
            CarbonImmutable::parse($order->scheduled_at)->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s')
        );

        $secret = (string) config('services.whatsapp.webhook_secret', '');
        $headers = $secret !== '' ? ['X-Finbot-Secret' => $secret] : [];

        // Before 07:00 WIB -> nothing due
        CarbonImmutable::setTestNow(CarbonImmutable::create(2026, 12, 25, 6, 59, 0, 'Asia/Jakarta'));
        $this->postJson('/api/wa/reminders/tick', [], $headers)
            ->assertOk()
            ->assertJsonPath('reminders', []);

        // Simulate 07:00, 08:00, and 09:00 WIB hourly notifications -> each message must be distinct!
        $messages = [];
        foreach ([7, 8, 9] as $idx => $hour) {
            CarbonImmutable::setTestNow(CarbonImmutable::create(2026, 12, 25, $hour, 0, 5, 'Asia/Jakarta'));
            $tickRes = $this->postJson('/api/wa/reminders/tick', [], $headers)
                ->assertOk()
                ->assertJsonCount(1, 'reminders');

            $payload = $tickRes->json('reminders.0');
            $this->assertSame($order->id, $payload['id']);
            $this->assertSame('6285136481637', $payload['to']);
            $this->assertSame($idx + 1, $payload['attempt']);
            $this->assertStringContainsString('Mbak Maryam', $payload['message']);
            $this->assertStringContainsString('paket akrab69 sudah titip uang', $payload['message']);
            $messages[] = $payload['message'];

            $ackRes = $this->postJson("/api/wa/reminders/{$order->id}/sent", [], $headers)
                ->assertOk();
            $this->assertSame($idx + 1, $ackRes->json('reminder_count'));

            $order->refresh();
            $expectedNextHour = $hour + 1;
            $this->assertSame(
                sprintf('2026-12-25 %02d:00:00', $expectedNextHour),
                CarbonImmutable::parse($order->next_remind_at)->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s')
            );
        }

        // Verify all 3 hourly reminder messages have distinct phrasing (not monotonous!)
        $this->assertCount(3, array_unique($messages));

        // Active order list command "pesanan"
        $listRes = $bot->handleIncomingMessage($user, '6285136481637', 'pesanan');
        $this->assertSame('command', $listRes['status']);
        $this->assertStringContainsString('Mbak Maryam', $listRes['reply']);
        $this->assertStringContainsString('Sudah diingatkan 3x', $listRes['reply']);

        // Complete the order: "pesanan Mbak Maryam selesai"
        $doneRes = $bot->handleIncomingMessage($user, '6285136481637', 'pesanan mbak maryam selesai');
        $this->assertSame('command', $doneRes['status']);
        $this->assertStringContainsString('Pesanan Selesai', $doneRes['reply']);

        $order->refresh();
        $this->assertSame('completed', $order->status);
        $this->assertNull($order->next_remind_at);

        // Next hour at 10:00 WIB -> NO more reminders!
        CarbonImmutable::setTestNow(CarbonImmutable::create(2026, 12, 25, 10, 0, 5, 'Asia/Jakarta'));
        $this->postJson('/api/wa/reminders/tick', [], $headers)
            ->assertOk()
            ->assertJsonPath('reminders', []);

        // /kode command lists order reminder section too
        $kodeRes = $bot->handleIncomingMessage($user, '6285136481637', '/kode');
        $this->assertStringContainsString('Pengingat Pesanan', $kodeRes['reply']);

        CarbonImmutable::setTestNow();
    }
}
