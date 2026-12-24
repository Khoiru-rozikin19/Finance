<?php

use App\Http\Controllers\Api\WhatsappWebhookController;
use Illuminate\Support\Facades\Route;

Route::post('/wa/webhook', [WhatsappWebhookController::class, 'handle'])->name('api.wa.webhook');
Route::post('/wa/reminders/tick', [WhatsappWebhookController::class, 'tickReminders'])->name('api.wa.reminders.tick');
Route::post('/wa/reminders/{reminder}/sent', [WhatsappWebhookController::class, 'ackReminderSent'])->name('api.wa.reminders.sent');
