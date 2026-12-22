<?php

namespace App\Http\Controllers;

use App\Models\Wallet;
use App\Models\WhatsappSetting;
use App\Services\LedgerService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class WalletController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();

        $wallets = $user->wallets()
            ->withCount('transactions')
            ->get();

        $activeWallets = $wallets->where('is_active', true);
        $archivedWallets = $wallets->where('is_active', false);

        return view('wallets.index', [
            'user' => $user,
            'activeWallets' => $activeWallets,
            'archivedWallets' => $archivedWallets,
            'totalBalance' => (int) $activeWallets->sum('balance'),
            'serverBalance' => (int) $activeWallets->where('is_server_balance', true)->sum('balance'),
            'waSetting' => $user->whatsappSetting,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'type' => ['required', Rule::in(['bank', 'ewallet', 'cash', 'server_pulsa', 'savings'])],
            'balance' => ['required', 'integer', 'min:0'],
            'aliases_text' => ['nullable', 'string', 'max:300'],
            'is_server_balance' => ['nullable', 'boolean'],
        ], [
            'name.required' => 'Nama dompet wajib diisi.',
            'type.in' => 'Jenis dompet tidak valid.',
            'balance.required' => 'Saldo awal wajib diisi (minimal 0).',
            'balance.integer' => 'Saldo awal harus berupa angka bulat.',
        ]);

        $aliases = $this->parseKeywords($validated['aliases_text'] ?? '');
        $isServer = $request->boolean('is_server_balance') || $validated['type'] === 'server_pulsa';
        $nextOrder = ((int) $user->wallets()->max('sort_order')) + 1;

        $wallet = Wallet::create([
            'user_id' => $user->id,
            'name' => trim($validated['name']),
            'type' => $validated['type'],
            'balance' => (int) $validated['balance'],
            'aliases' => $aliases,
            'is_server_balance' => $isServer,
            'is_active' => true,
            'sort_order' => $nextOrder,
        ]);

        if ($isServer) {
            $waSetting = WhatsappSetting::firstOrCreate(['user_id' => $user->id]);
            if (! $waSetting->default_server_wallet_id) {
                $waSetting->update(['default_server_wallet_id' => $wallet->id]);
            }
        }

        return redirect()
            ->route('wallets.index')
            ->with('status_wallet', "Dompet \"{$wallet->name}\" berhasil ditambahkan.");
    }

    public function update(Request $request, Wallet $wallet): RedirectResponse
    {
        $user = $request->user();
        if ($wallet->user_id !== $user->id) {
            abort(403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'type' => ['required', Rule::in(['bank', 'ewallet', 'cash', 'server_pulsa', 'savings'])],
            'aliases_text' => ['nullable', 'string', 'max:300'],
            'is_server_balance' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ], [
            'name.required' => 'Nama dompet wajib diisi.',
        ]);

        $isServer = $request->boolean('is_server_balance') || $validated['type'] === 'server_pulsa';

        $wallet->update([
            'name' => trim($validated['name']),
            'type' => $validated['type'],
            'aliases' => $this->parseKeywords($validated['aliases_text'] ?? ''),
            'is_server_balance' => $isServer,
            'is_active' => $request->has('is_active') ? $request->boolean('is_active') : $wallet->is_active,
        ]);

        return redirect()
            ->route('wallets.index')
            ->with('status_wallet', "Dompet \"{$wallet->name}\" berhasil diperbarui.");
    }

    public function adjust(Request $request, Wallet $wallet, LedgerService $ledger): RedirectResponse
    {
        $validated = $request->validate([
            'actual_balance' => ['required', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:250'],
        ], [
            'actual_balance.required' => 'Nominal saldo aktual wajib diisi.',
            'actual_balance.integer' => 'Nominal harus berupa angka bulat.',
        ]);

        $tx = $ledger->adjustWalletBalance(
            $request->user(),
            $wallet,
            (int) $validated['actual_balance'],
            $validated['notes'] ?? null
        );

        $msg = $tx
            ? "Saldo \"{$wallet->name}\" disesuaikan ke Rp ".number_format((int) $validated['actual_balance'], 0, ',', '.').' dan dicatat di riwayat.'
            : "Saldo \"{$wallet->name}\" sudah sama dengan saldo saat ini.";

        return redirect()
            ->route('wallets.index')
            ->with('status_wallet', $msg);
    }

    public function destroy(Request $request, Wallet $wallet): RedirectResponse
    {
        if ($wallet->user_id !== $request->user()->id) {
            abort(403);
        }

        $hasHistory = $wallet->transactions()->exists()
            || $request->user()->transactions()->where('target_wallet_id', $wallet->id)->exists();

        if ($hasHistory) {
            $wallet->update(['is_active' => false]);

            return redirect()
                ->route('wallets.index')
                ->with('status_wallet', "Dompet \"{$wallet->name}\" memiliki riwayat transaksi, jadi diarsipkan agar pembukuan lama tetap utuh.");
        }

        $name = $wallet->name;
        $wallet->delete();

        return redirect()
            ->route('wallets.index')
            ->with('status_wallet', "Dompet \"{$name}\" berhasil dihapus.");
    }

    /**
     * @return list<string>
     */
    private function parseKeywords(string $raw): array
    {
        return collect(preg_split('/[,\n;]+/', mb_strtolower($raw)) ?: [])
            ->map(fn (string $v) => trim($v))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }
}
