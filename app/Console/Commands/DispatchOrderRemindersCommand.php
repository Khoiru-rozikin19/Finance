<?php

namespace App\Console\Commands;

use App\Services\OrderReminderService;
use Illuminate\Console\Command;

class DispatchOrderRemindersCommand extends Command
{
    protected $signature = 'reminders:dispatch';

    protected $description = 'Kirim notifikasi pengingat pesanan WhatsApp yang sudah jatuh tempo';

    public function handle(OrderReminderService $reminders): int
    {
        $sent = $reminders->dispatchViaGateway();
        $this->info("Sent {$sent} order reminder(s).");

        return self::SUCCESS;
    }
}
