<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <script>
        try {
            document.querySelector('meta[name="color-scheme"]').content = localStorage.getItem("color-scheme") ?? "light dark";
        } catch (e) {}
    </script>
    <title>Masuk | FinBot Ledger</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&family=Roboto+Mono:wght@400;500;600&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-dvh flex flex-col justify-between px-4 py-6 sm:px-6" style="background-color: var(--surface-low);">
    <header class="w-full max-w-md mx-auto flex items-center justify-between pt-2">
        <div class="flex items-center gap-2.5">
            <div class="w-9 h-9 rounded-full flex items-center justify-center" style="background-color: var(--primary-container); color: var(--on-primary-container);" aria-hidden="true">
                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                </svg>
            </div>
            <div>
                <div class="font-bold text-sm leading-tight">FinBot Ledger</div>
                <div class="text-[11px] text-muted">Catatan Pribadi &amp; Konter Pulsa</div>
            </div>
        </div>

        <button id="header-theme-btn" type="button" class="m3-icon-btn border border-[var(--outline-variant)]" style="background-color: var(--surface-lowest);" aria-label="Ganti tema terang atau gelap">
            <svg class="w-5 h-5" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9">
                <path stroke-linecap="round" stroke-linejoin="round" d="M20.354 15.354A9 9 0 018.646 3.646 9.003 9.003 0 0012 21a9.003 9.003 0 008.354-5.646z"/>
            </svg>
        </button>
    </header>

    <main class="w-full max-w-md mx-auto my-8">
        <section class="rounded-[28px] p-6 sm:p-8 border border-[var(--outline-variant)] space-y-6" style="background-color: var(--surface-lowest);" aria-labelledby="login-heading">
            <div class="space-y-1.5">
                <span class="inline-block px-2.5 py-0.5 rounded-full text-[10.5px] font-bold uppercase tracking-wide" style="background-color: var(--primary-container); color: var(--on-primary-container);">
                    AKSES PRIBADI
                </span>
                <h1 id="login-heading" class="text-xl sm:text-2xl font-bold tracking-tight">Masuk ke Dashboard</h1>
                <p class="text-xs text-muted leading-relaxed">Pantau saldo dompet bersama, omzet konter pulsa, dan pencatatan Bot WhatsApp.</p>
            </div>

            @if ($errors->any())
                <div role="alert" class="rounded-2xl p-3.5 text-xs border border-rose-500/40 bg-rose-500/10 text-rose-800 dark:text-rose-200 space-y-1">
                    <div class="font-bold">Gagal masuk</div>
                    <ul class="list-disc ps-4 space-y-0.5">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <form method="POST" action="{{ route('login.attempt') }}" class="space-y-4" data-validate-form>
                @csrf

                <div class="field-wrap">
                    <label for="email" class="block text-xs font-semibold mb-1">Alamat Email <span aria-hidden="true">*</span></label>
                    <input
                        id="email"
                        name="email"
                        type="email"
                        value="{{ old('email') }}"
                        required
                        autofocus
                        autocomplete="username"
                        autocorrect="off"
                        autocapitalize="none"
                        spellcheck="false"
                        enterkeyhint="next"
                        data-error="login-email-error"
                        class="m3-input"
                        placeholder="nama@email.com"
                    >
                    <div id="login-email-error" class="field-error">
                        <span role="img" aria-label="Error">⚠</span> Masukkan alamat email yang valid.
                    </div>
                </div>

                <div class="field-wrap">
                    <div class="flex items-center justify-between mb-1">
                        <label for="password" class="block text-xs font-semibold">Kata Sandi <span aria-hidden="true">*</span></label>
                    </div>
                    <div class="relative">
                        <input
                            id="password"
                            name="password"
                            type="password"
                            required
                            autocomplete="current-password"
                            enterkeyhint="done"
                            data-error="login-password-error"
                            class="m3-input pe-12"
                            placeholder="Masukkan kata sandi"
                        >
                        <button
                            type="button"
                            data-toggle-password="password"
                            aria-pressed="false"
                            aria-label="Tampilkan kata sandi"
                            class="absolute inset-y-0 end-1 my-auto h-10 w-10 rounded-full inline-flex items-center justify-center text-muted hover:text-[var(--on-surface)] cursor-pointer"
                        >
                            <svg class="w-4 h-4" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                                <path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
                            </svg>
                        </button>
                    </div>
                    <div id="login-password-error" class="field-error">
                        <span role="img" aria-label="Error">⚠</span> Kata sandi wajib diisi.
                    </div>
                </div>

                <div class="flex items-center gap-2.5 pt-1">
                    <input id="remember" name="remember" type="checkbox" value="1" class="w-4 h-4 rounded" {{ old('remember') ? 'checked' : '' }}>
                    <label for="remember" class="text-xs font-medium cursor-pointer">Ingat sesi login saya di browser ini</label>
                </div>

                <button type="submit" class="m3-btn-primary w-full justify-center min-h-12 text-sm">
                    <span>Masuk ke Dashboard</span>
                    <span aria-hidden="true">→</span>
                </button>
            </form>

            @if (app()->environment('local'))
                <div class="rounded-2xl p-3.5 text-xs border border-[var(--outline-variant)] space-y-1" style="background-color: var(--surface-low);">
                    <div class="font-bold text-blue-700 dark:text-blue-300">Akun Awal (Lingkungan Lokal)</div>
                    <div class="font-mono-num">Email: <strong>rozikin@finbot.local</strong></div>
                    <div class="font-mono-num">Sandi: <strong>password123</strong></div>
                    <div class="text-[11px] text-muted">Setelah masuk, Anda bisa langsung mengubah email &amp; kata sandi di menu <em>Profil &amp; Pengaturan</em>.</div>
                </div>
            @endif
        </section>
    </main>

    <footer class="w-full max-w-md mx-auto text-center text-[11px] text-muted pb-2">
        FinBot Ledger · Khusus penggunaan pribadi &amp; pembukuan konter pulsa.
    </footer>
</body>
</html>
