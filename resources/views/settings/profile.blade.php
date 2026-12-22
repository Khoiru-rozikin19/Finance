@extends('layouts.app')

@section('title', 'Profil & Pengaturan | FinBot Ledger')

@section('content')
<div class="max-w-5xl mx-auto space-y-6">
    <section class="flex flex-col sm:flex-row sm:items-end justify-between gap-4" aria-labelledby="settings-page-title">
        <div class="space-y-1">
            <div class="text-[11px] font-bold uppercase tracking-wider" style="color: var(--primary);">AKUN &amp; KONFIGURASI</div>
            <h1 id="settings-page-title" class="text-[22px] sm:text-2xl font-bold tracking-tight">Profil, Nomor WA &amp; Keamanan</h1>
            <p class="text-[12.5px] text-muted">Atur identitas akun, nomor WhatsApp yang diizinkan mencatat transaksi, dan kata sandi login.</p>
        </div>

        <a href="{{ route('dashboard') }}" class="m3-btn-tonal no-underline self-start sm:self-auto">
            <span aria-hidden="true">←</span>
            <span>Kembali ke Dashboard</span>
        </a>
    </section>

    <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
        <!-- Profile & WhatsApp Whitelist Card -->
        <section class="m3-tonal-card lg:col-span-7 space-y-4" aria-labelledby="profile-form-heading">
            <div>
                <h2 id="profile-form-heading" class="text-[15.75px] font-bold">Data Pemilik &amp; Nomor WhatsApp</h2>
                <p class="text-[11.5px] text-muted">Nomor WA di sini akan otomatis disinkronkan ke whitelist Bot WhatsApp.</p>
            </div>

            @if (session('status_profile'))
                <div role="status" class="rounded-2xl p-3 text-xs font-medium bg-emerald-500/15 text-emerald-800 dark:text-emerald-200 border border-emerald-500/30">
                    {{ session('status_profile') }}
                </div>
            @endif

            @if ($errors->hasAny(['name', 'email', 'whatsapp_number', 'default_scope']))
                <div role="alert" class="rounded-2xl p-3 text-xs bg-rose-500/10 text-rose-800 dark:text-rose-200 border border-rose-500/30 space-y-1">
                    @foreach (['name', 'email', 'whatsapp_number', 'default_scope'] as $field)
                        @error($field)
                            <div>{{ $message }}</div>
                        @enderror
                    @endforeach
                </div>
            @endif

            <form method="POST" action="{{ route('settings.profile.update') }}" class="space-y-4" data-validate-form>
                @csrf
                @method('PUT')

                <div class="field-wrap">
                    <label for="profile-name" class="block text-xs font-semibold mb-1">Nama Tampilan <span aria-hidden="true">*</span></label>
                    <input
                        id="profile-name"
                        name="name"
                        type="text"
                        value="{{ old('name', $user->name) }}"
                        required
                        autocomplete="name"
                        class="m3-input"
                        data-error="profile-name-error"
                    >
                    <div id="profile-name-error" class="field-error">Nama tampilan tidak boleh kosong.</div>
                </div>

                <div class="field-wrap">
                    <label for="profile-email" class="block text-xs font-semibold mb-1">Email Login <span aria-hidden="true">*</span></label>
                    <input
                        id="profile-email"
                        name="email"
                        type="email"
                        value="{{ old('email', $user->email) }}"
                        required
                        autocomplete="email"
                        autocorrect="off"
                        autocapitalize="none"
                        spellcheck="false"
                        class="m3-input"
                        data-error="profile-email-error"
                    >
                    <div id="profile-email-error" class="field-error">Masukkan alamat email yang valid.</div>
                </div>

                <div class="field-wrap">
                    <label for="profile-wa" class="block text-xs font-semibold mb-1">Nomor WhatsApp Utama</label>
                    <span id="profile-wa-hint" class="block text-[11px] text-muted mb-1">Contoh: 081234567890 atau 6281234567890 (otomatis diformat ke 62...).</span>
                    <input
                        id="profile-wa"
                        name="whatsapp_number"
                        type="tel"
                        inputmode="tel"
                        value="{{ old('whatsapp_number', $user->whatsapp_number) }}"
                        autocomplete="tel"
                        aria-describedby="profile-wa-hint"
                        placeholder="081234567890"
                        class="m3-input font-mono-num"
                    >
                </div>

                <fieldset class="space-y-2">
                    <legend class="text-xs font-semibold mb-1">Ruang Default Saat Membuka Dashboard</legend>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                        @foreach (['all' => 'Semua (Gabungan)', 'pribadi' => 'Pribadi Saja', 'konter' => 'Konter Pulsa'] as $val => $label)
                            <label class="m3-row-card flex items-center gap-2.5 cursor-pointer text-xs">
                                <input type="radio" name="default_scope" value="{{ $val }}" {{ old('default_scope', $user->default_scope) === $val ? 'checked' : '' }}>
                                <span class="font-semibold">{{ $label }}</span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>

                <div class="flex justify-end pt-1">
                    <button type="submit" class="m3-btn-primary">Simpan Perubahan Profil</button>
                </div>
            </form>
        </section>

        <!-- Right Column: Theme + Password + Bot Status -->
        <div class="lg:col-span-5 space-y-5">
            <!-- Password Change -->
            <section class="m3-tonal-card space-y-4" aria-labelledby="password-form-heading">
                <div>
                    <h2 id="password-form-heading" class="text-[15.75px] font-bold">Ubah Kata Sandi</h2>
                    <p class="text-[11.5px] text-muted">Gunakan minimal 8 karakter untuk menjaga keamanan catatan keuanganmu.</p>
                </div>

                @if (session('status_password'))
                    <div role="status" class="rounded-2xl p-3 text-xs font-medium bg-emerald-500/15 text-emerald-800 dark:text-emerald-200 border border-emerald-500/30">
                        {{ session('status_password') }}
                    </div>
                @endif

                @if ($errors->hasAny(['current_password', 'password']))
                    <div role="alert" class="rounded-2xl p-3 text-xs bg-rose-500/10 text-rose-800 dark:text-rose-200 border border-rose-500/30 space-y-1">
                        @foreach (['current_password', 'password'] as $field)
                            @error($field)
                                <div>{{ $message }}</div>
                            @enderror
                        @endforeach
                    </div>
                @endif

                <form method="POST" action="{{ route('settings.password.update') }}" class="space-y-3" data-validate-form>
                    @csrf
                    @method('PUT')

                    <div class="field-wrap">
                        <label for="current-password" class="block text-xs font-semibold mb-1">Kata Sandi Saat Ini</label>
                        <input id="current-password" name="current_password" type="password" required autocomplete="current-password" class="m3-input">
                    </div>

                    <div class="field-wrap">
                        <label for="new-password" class="block text-xs font-semibold mb-1">Kata Sandi Baru</label>
                        <input id="new-password" name="password" type="password" required minlength="8" autocomplete="new-password" class="m3-input" placeholder="Minimal 8 karakter">
                    </div>

                    <div class="field-wrap">
                        <label for="new-password-confirm" class="block text-xs font-semibold mb-1">Konfirmasi Kata Sandi Baru</label>
                        <input id="new-password-confirm" name="password_confirmation" type="password" required minlength="8" autocomplete="new-password" class="m3-input" placeholder="Ulangi kata sandi baru">
                    </div>

                    <div class="flex justify-end pt-1">
                        <button type="submit" class="m3-btn-primary">Perbarui Kata Sandi</button>
                    </div>
                </form>
            </section>

            <!-- Color Scheme Preferences -->
            <section class="m3-tonal-card space-y-3" aria-labelledby="theme-pref-heading">
                <div>
                    <h2 id="theme-pref-heading" class="text-[15.75px] font-bold">Mode Tampilan</h2>
                    <p class="text-[11.5px] text-muted">Tema biru tonal dengan mode terang dan gelap.</p>
                </div>

                <fieldset class="space-y-2">
                    <legend class="visually-hidden">Pilih mode warna</legend>
                    <label class="m3-row-card flex items-center gap-3 cursor-pointer">
                        <input type="radio" name="theme-preference" value="system" checked>
                        <div>
                            <div class="text-xs font-semibold">Ikuti Sistem (Default)</div>
                            <div class="text-[11px] text-muted">Otomatis mengikuti tema perangkat.</div>
                        </div>
                    </label>
                    <label class="m3-row-card flex items-center gap-3 cursor-pointer">
                        <input type="radio" name="theme-preference" value="light">
                        <div>
                            <div class="text-xs font-semibold">Mode Terang (Light Blue)</div>
                            <div class="text-[11px] text-muted">Latar putih bersih dengan aksen biru.</div>
                        </div>
                    </label>
                    <label class="m3-row-card flex items-center gap-3 cursor-pointer">
                        <input type="radio" name="theme-preference" value="dark">
                        <div>
                            <div class="text-xs font-semibold">Mode Gelap (Dark Navy)</div>
                            <div class="text-[11px] text-muted">Nyaman untuk dilihat di malam hari.</div>
                        </div>
                    </label>
                </fieldset>
            </section>
        </div>
    </div>
</div>
@endsection
