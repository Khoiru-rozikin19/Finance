<?php

use App\Http\Controllers\Api\WhatsappWebhookController;
use Illuminate\Support\Facades\Route;

Route::post('/wa/webhook', [WhatsappWebhookController::class, 'handle'])->name('api.wa.webhook');
