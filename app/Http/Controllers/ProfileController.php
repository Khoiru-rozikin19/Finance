<?php

namespace App\Http\Controllers;

use App\Models\WhatsappSetting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

class ProfileController extends Controller
{
    public function edit(Request $request): View
    {
        $user = $request->user();
        $waSetting = $user->whatsappSetting()->firstOrCreate(
            ['user_id' => $user->id],
            [
                'allowed_numbers' => $user->whatsapp_number ? [$user->whatsapp_number] : [],
                'ai_provider' => 'none',
                'ai_enabled' => false,
                'connection_status' => 'disconnected',
            ]
        );

        return view('settings.profile', [
            'user' => $user,
            'waSetting' => $waSetting,
        ]);
    }

    public function updateProfile(Request $request): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'email', 'max:150', Rule::unique('users', 'email')->ignore($user->id)],
            'whatsapp_number' => ['nullable', 'string', 'max:30'],
            'default_scope' => ['required', Rule::in(['all', 'pribadi', 'konter'])],
        ], [
            'name.required' => 'Nama tampilan wajib diisi.',
            'email.required' => 'Alamat email wajib diisi.',
            'email.email' => 'Format email tidak valid.',
            'email.unique' => 'Email ini sudah digunakan akun lain.',
            'default_scope.in' => 'Mode ruang default tidak valid.',
        ]);

        $normalizedWa = $this->normalizeWhatsappNumber($validated['whatsapp_number'] ?? null);

        $user->update([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'whatsapp_number' => $normalizedWa,
            'default_scope' => $validated['default_scope'],
        ]);

        // Keep primary WA number synced in whatsapp_settings allowed_numbers for Phase 3 bot readiness
        $waSetting = WhatsappSetting::firstOrCreate(
            ['user_id' => $user->id],
            ['allowed_numbers' => [], 'ai_provider' => 'none', 'ai_enabled' => false]
        );
        $allowed = collect($waSetting->allowed_numbers ?? [])
            ->filter()
            ->when($normalizedWa, fn ($c) => $c->prepend($normalizedWa))
            ->unique()
            ->values()
            ->all();
        $waSetting->update(['allowed_numbers' => $allowed]);

        return redirect()
            ->route('settings.edit')
            ->with('status_profile', 'Profil & nomor WhatsApp berhasil disimpan.');
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::min(8)],
        ], [
            'current_password.required' => 'Kata sandi saat ini wajib diisi.',
            'current_password.current_password' => 'Kata sandi saat ini tidak cocok.',
            'password.required' => 'Kata sandi baru wajib diisi.',
            'password.confirmed' => 'Konfirmasi kata sandi baru tidak cocok.',
            'password.min' => 'Kata sandi baru minimal 8 karakter.',
        ]);

        $request->user()->update([
            'password' => Hash::make($validated['password']),
        ]);

        return redirect()
            ->route('settings.edit')
            ->with('status_password', 'Kata sandi berhasil diperbarui.');
    }

    private function normalizeWhatsappNumber(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if ($digits === '') {
            return null;
        }

        if (str_starts_with($digits, '0')) {
            return '62'.substr($digits, 1);
        }

        if (str_starts_with($digits, '8')) {
            return '62'.$digits;
        }

        return $digits;
    }
}
