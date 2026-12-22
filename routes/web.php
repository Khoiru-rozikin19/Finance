<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\CategoryBudgetController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\TransactionController;
use App\Http\Controllers\WalletController;
use App\Http\Controllers\WhatsappController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'showLoginForm'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])->name('login.attempt');
});

Route::middleware('auth')->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard.alias');

    Route::get('/transactions', [TransactionController::class, 'index'])->name('transactions.index');
    Route::get('/transactions/export', [TransactionController::class, 'exportCsv'])->name('transactions.export');
    Route::post('/transactions', [TransactionController::class, 'store'])->name('transactions.store');
    Route::put('/transactions/{transaction}', [TransactionController::class, 'update'])->name('transactions.update');
    Route::delete('/transactions/{transaction}', [TransactionController::class, 'destroy'])->name('transactions.destroy');

    Route::get('/wallets', [WalletController::class, 'index'])->name('wallets.index');
    Route::post('/wallets', [WalletController::class, 'store'])->name('wallets.store');
    Route::put('/wallets/{wallet}', [WalletController::class, 'update'])->name('wallets.update');
    Route::post('/wallets/{wallet}/adjust', [WalletController::class, 'adjust'])->name('wallets.adjust');
    Route::delete('/wallets/{wallet}', [WalletController::class, 'destroy'])->name('wallets.destroy');

    Route::get('/categories', [CategoryBudgetController::class, 'index'])->name('categories.index');
    Route::post('/categories', [CategoryBudgetController::class, 'storeCategory'])->name('categories.store');
    Route::put('/categories/{category}', [CategoryBudgetController::class, 'updateCategory'])->name('categories.update');
    Route::delete('/categories/{category}', [CategoryBudgetController::class, 'destroyCategory'])->name('categories.destroy');

    Route::post('/budgets', [CategoryBudgetController::class, 'upsertBudget'])->name('budgets.upsert');
    Route::delete('/budgets/{budget}', [CategoryBudgetController::class, 'destroyBudget'])->name('budgets.destroy');

    Route::get('/settings', [ProfileController::class, 'edit'])->name('settings.edit');
    Route::put('/settings/profile', [ProfileController::class, 'updateProfile'])->name('settings.profile.update');
    Route::put('/settings/password', [ProfileController::class, 'updatePassword'])->name('settings.password.update');

    Route::get('/whatsapp', [WhatsappController::class, 'index'])->name('whatsapp.index');
    Route::get('/whatsapp/status', [WhatsappController::class, 'gatewayStatus'])->name('whatsapp.status');
    Route::post('/whatsapp/disconnect', [WhatsappController::class, 'disconnectGateway'])->name('whatsapp.disconnect');
    Route::put('/whatsapp/settings', [WhatsappController::class, 'updateSettings'])->name('whatsapp.settings.update');
    Route::post('/whatsapp/simulate', [WhatsappController::class, 'testSimulator'])->name('whatsapp.simulate');

    Route::post('/logout', [LoginController::class, 'logout'])->name('logout');
});
