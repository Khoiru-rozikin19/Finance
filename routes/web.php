<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\CategoryBudgetController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DebtController;
use App\Http\Controllers\ProductController;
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

    Route::get('/products', [ProductController::class, 'index'])->name('products.index');
    Route::get('/products/search', [ProductController::class, 'searchJson'])->name('products.search');
    Route::post('/products', [ProductController::class, 'store'])->name('products.store');
    Route::post('/products/import-pdf', [ProductController::class, 'importPdf'])->name('products.importPdf');
    Route::post('/products/bulk-markup', [ProductController::class, 'bulkMarkup'])->name('products.bulkMarkup');
    Route::delete('/products/bulk', [ProductController::class, 'bulkDestroy'])->name('products.bulkDestroy');
    Route::put('/products/{product}', [ProductController::class, 'update'])->name('products.update');
    Route::delete('/products/{product}', [ProductController::class, 'destroy'])->name('products.destroy');

    Route::get('/debts', [DebtController::class, 'index'])->name('debts.index');
    Route::post('/debts', [DebtController::class, 'store'])->name('debts.store');
    Route::post('/debts/{debt}/pay', [DebtController::class, 'pay'])->name('debts.pay');
    Route::delete('/debts/{debt}', [DebtController::class, 'destroy'])->name('debts.destroy');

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
    Route::post('/whatsapp/profiles', [WhatsappController::class, 'storeProfile'])->name('whatsapp.profiles.store');
    Route::post('/whatsapp/models/preview', [WhatsappController::class, 'previewModelsForKey'])->name('whatsapp.profiles.previewModels');
    Route::get('/whatsapp/profiles/{aiProfile}/models', [WhatsappController::class, 'listAvailableModels'])->name('whatsapp.profiles.models');
    Route::put('/whatsapp/profiles/{aiProfile}', [WhatsappController::class, 'updateProfile'])->name('whatsapp.profiles.update');
    Route::post('/whatsapp/profiles/{aiProfile}/default', [WhatsappController::class, 'setDefaultProfile'])->name('whatsapp.profiles.default');
    Route::delete('/whatsapp/profiles/{aiProfile}', [WhatsappController::class, 'destroyProfile'])->name('whatsapp.profiles.destroy');

    Route::post('/logout', [LoginController::class, 'logout'])->name('logout');
});
