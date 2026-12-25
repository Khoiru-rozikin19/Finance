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
    <title>@yield('title', 'Dashboard Keuangan | FinBot WA')</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&family=Roboto+Mono:wght@400;500;600&display=swap" rel="stylesheet">
    <link rel="expect" href="#main-content" blocking="render">
    <script blocking="render">
        if ('onpagereveal' in window) {
            window.addEventListener('pagereveal', (event) => {
                if (!event.viewTransition || !window.navigation?.activation) return;
                const routeRank = (pathname) => {
                    const p = (pathname || '/').replace(/\/+$/, '') || '/';
                    if (p === '/' || p === '/dashboard') return 0;
                    if (p.startsWith('/transactions')) return 1;
                    if (p.startsWith('/wallets')) return 2;
                    if (p.startsWith('/debts')) return 3;
                    if (p.startsWith('/products')) return 4;
                    if (p.startsWith('/categories') || p.startsWith('/budgets')) return 5;
                    if (p.startsWith('/whatsapp')) return 6;
                    if (p.startsWith('/settings')) return 7;
                    return 99;
                };
                try {
                    const act = window.navigation.activation;
                    const fromUrl = act.from?.url ? new URL(act.from.url) : null;
                    const toUrl = new URL(act.entry?.url || location.href);
                    if (!fromUrl) return;

                    if (fromUrl.pathname === toUrl.pathname) {
                        event.viewTransition.types.add('crossfade');
                        return;
                    }
                    if (act.navigationType === 'traverse' && act.from && act.entry && act.from.index > act.entry.index) {
                        event.viewTransition.types.add('backward');
                        return;
                    }
                    const fromRank = routeRank(fromUrl.pathname);
                    const toRank = routeRank(toUrl.pathname);
                    if (fromRank !== 99 && toRank !== 99) {
                        event.viewTransition.types.add(toRank < fromRank ? 'backward' : 'forward');
                        return;
                    }
                    event.viewTransition.types.add('forward');
                } catch (e) {}
            });
        }
    </script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
    <div id="vt-progress-bar" class="vt-progress-bar" aria-hidden="true"></div>
    <a href="#main-content" class="skip-link visually-hidden">Lewati ke konten utama</a>

    @php
        $currentUser = auth()->user();
        $activeScope = $scope ?? ($currentUser->default_scope ?? 'all');
        $activePeriod = $period ?? 'month';
        $notifList = $notifications ?? collect();
        $notifCount = $notifList->count();
        $userInitial = mb_strtoupper(mb_substr($currentUser->name ?? 'R', 0, 1));
    @endphp

    <div id="app-shell" class="m3-shell">
        <!-- Left Sidebar (264px / 76px collapsed rail, M3 low surface) -->
        <aside class="m3-sidebar">
            <div class="space-y-5">
                <!-- Brand Header -->
                <div class="flex items-center gap-3 px-1.5 pt-1">
                    <div class="w-10 h-10 rounded-full flex items-center justify-center shrink-0" style="background-color: var(--primary-container); color: var(--on-primary-container);" aria-hidden="true">
                        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                        </svg>
                    </div>
                    <div class="hide-when-collapsed min-w-0">
                        <div class="font-bold text-[13.5px] leading-tight truncate">FinBot Ledger</div>
                        <div class="text-[11px] text-muted truncate">pribadi &amp; konter pulsa</div>
                    </div>
                </div>

                <!-- 3-Way Scope Switcher (Semua | Pribadi | Konter) -->
                <nav class="hide-when-collapsed m3-segmented" aria-label="Pilih ruang laporan">
                    <a href="{{ route('dashboard', ['scope' => 'all', 'period' => $activePeriod]) }}" aria-current="{{ $activeScope === 'all' ? 'true' : 'false' }}">Semua</a>
                    <a href="{{ route('dashboard', ['scope' => 'pribadi', 'period' => $activePeriod]) }}" aria-current="{{ $activeScope === 'pribadi' ? 'true' : 'false' }}">Pribadi</a>
                    <a href="{{ route('dashboard', ['scope' => 'konter', 'period' => $activePeriod]) }}" aria-current="{{ $activeScope === 'konter' ? 'true' : 'false' }}">Konter</a>
                </nav>

                <!-- Grouped Navigation -->
                <nav aria-label="Menu Utama" class="space-y-5">
                    <div>
                        <div class="hide-when-collapsed m3-nav-label">Keuangan &amp; Konter</div>
                        <div class="space-y-1">
                            <a href="{{ route('dashboard', ['scope' => $activeScope, 'period' => $activePeriod]) }}" class="m3-nav-item" aria-current="{{ request()->routeIs('dashboard*') ? 'page' : 'false' }}">
                                <svg class="w-[18px] h-[18px] shrink-0" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6"/>
                                </svg>
                                <span class="hide-when-collapsed">Dashboard</span>
                            </a>
                            <a href="{{ route('transactions.index', ['scope' => $activeScope !== 'all' ? $activeScope : null]) }}" class="m3-nav-item" aria-current="{{ request()->routeIs('transactions.*') ? 'page' : 'false' }}">
                                <svg class="w-[18px] h-[18px] shrink-0" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/>
                                </svg>
                                <span class="hide-when-collapsed">Riwayat Transaksi</span>
                            </a>
                            <a href="{{ route('wallets.index') }}" class="m3-nav-item" aria-current="{{ request()->routeIs('wallets.*') ? 'page' : 'false' }}">
                                <svg class="w-[18px] h-[18px] shrink-0" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"/>
                                </svg>
                                <span class="hide-when-collapsed">Dompet Bersama</span>
                            </a>
                            <a href="{{ route('debts.index') }}" class="m3-nav-item" aria-current="{{ request()->routeIs('debts.*') ? 'page' : 'false' }}">
                                <svg class="w-[18px] h-[18px] shrink-0" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                                </svg>
                                <span class="hide-when-collapsed">Hutang &amp; Piutang</span>
                            </a>
                        </div>
                    </div>

                    <div>
                        <div class="hide-when-collapsed m3-nav-label">Kontrol &amp; Otomasi</div>
                        <div class="space-y-1">
                            <a href="{{ route('products.index') }}" class="m3-nav-item" aria-current="{{ request()->routeIs('products.*') ? 'page' : 'false' }}">
                                <svg class="w-[18px] h-[18px] shrink-0" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M7 7h.01M7 3h5c.512 0 1.024.195 1.414.586l7 7a2 2 0 010 2.828l-7 7a2 2 0 01-2.828 0l-7-7A1.994 1.994 0 013 12V7a4 4 0 014-4z"/>
                                </svg>
                                <span class="hide-when-collapsed">Produk &amp; Harga</span>
                            </a>
                            <a href="{{ route('categories.index') }}" class="m3-nav-item" aria-current="{{ request()->routeIs('categories.*', 'budgets.*') ? 'page' : 'false' }}">
                                <svg class="w-[18px] h-[18px] shrink-0" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M11 3.055A9.001 9.001 0 1020.945 13H11V3.055z"/>
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M20.488 9H15V3.512A9.025 9.025 0 0120.488 9z"/>
                                </svg>
                                <span class="hide-when-collapsed">Kategori &amp; Anggaran</span>
                            </a>
                            <a href="{{ route('whatsapp.index') }}" class="m3-nav-item" aria-current="{{ request()->routeIs('whatsapp.*') ? 'page' : 'false' }}">
                                <svg class="w-[18px] h-[18px] shrink-0" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z"/>
                                </svg>
                                <span class="hide-when-collapsed">Bot WhatsApp &amp; AI</span>
                            </a>
                        </div>
                    </div>

                    <div>
                        <div class="hide-when-collapsed m3-nav-label">Akun &amp; Sistem</div>
                        <div class="space-y-1">
                            <a href="{{ route('settings.edit') }}" class="m3-nav-item" aria-current="{{ request()->routeIs('settings.*') ? 'page' : 'false' }}">
                                <svg class="w-[18px] h-[18px] shrink-0" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/>
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                                </svg>
                                <span class="hide-when-collapsed">Profil &amp; Pengaturan</span>
                            </a>
                        </div>
                    </div>
                </nav>
            </div>

            <!-- Sidebar Bottom Helper Card: Account / WA Number Status -->
            <div class="hide-when-collapsed space-y-2.5 pt-4">
                <div class="rounded-2xl p-3.5 border border-[var(--outline-variant)]" style="background-color: var(--surface-lowest);">
                    <div class="flex items-center justify-between text-xs font-semibold mb-1">
                        <span>Nomor WA Terdaftar</span>
                        <span class="inline-flex items-center gap-1 text-blue-700 dark:text-blue-300">
                            <span class="w-2 h-2 rounded-full {{ $currentUser->whatsapp_number ? 'bg-emerald-500' : 'bg-amber-500' }}" aria-hidden="true"></span>
                            {{ $currentUser->whatsapp_number ? 'Terisi' : 'Belum' }}
                        </span>
                    </div>
                    <p class="font-mono-num text-[11px] text-muted leading-relaxed mb-2.5 truncate">
                        {{ $currentUser->whatsapp_number ?: 'Atur nomor WA Anda' }}
                    </p>
                    <a href="{{ route('settings.edit') }}" class="w-full min-h-8 rounded-full text-xs font-semibold inline-flex items-center justify-center no-underline" style="background-color: var(--primary-container); color: var(--on-primary-container);">
                        Atur Akun &amp; WA
                    </a>
                </div>
            </div>
        </aside>

        <!-- Right Shell Column -->
        <div class="min-w-0 flex flex-col">
            <!-- Fixed 56px Top Utility Bar -->
            <header class="m3-topbar">
                <div class="flex items-center gap-2.5 min-w-0">
                    <div class="hidden lg:flex">
                        <button id="sidebar-collapse-btn" type="button" aria-label="Ciutkan atau buka sidebar" aria-expanded="true" class="m3-icon-btn">
                            <svg class="w-5 h-5" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h10M4 18h16"/>
                            </svg>
                        </button>
                    </div>

                    <div class="flex lg:hidden items-center gap-2.5 min-w-0">
                        <button type="button" command="show-modal" commandfor="mobile-nav-dialog" aria-label="Buka menu" class="m3-icon-btn">
                            <svg class="w-5 h-5" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16"/>
                            </svg>
                        </button>
                        <span class="font-bold text-sm truncate">FinBot Ledger</span>
                    </div>
                </div>

                <!-- Right Utility Controls (Search + Notifications + Theme Toggle + Account Menu) -->
                <div id="topbar-utilities" class="flex items-center gap-1.5 sm:gap-2">
                    <span id="topbar-search-slot" class="contents">
                        @hasSection('has_search')
                            <button type="button" command="show-modal" commandfor="quick-search-dialog" class="m3-search-trigger" aria-label="Cari cepat transaksi">
                                <svg class="w-4 h-4 shrink-0" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/>
                                </svg>
                                <span class="hidden sm:inline">Cari cepat...</span>
                                <kbd class="hidden md:inline-block px-1.5 py-0.5 text-[10px] font-mono-num rounded border border-[var(--outline-variant)]" style="background-color: var(--surface-low);">Ctrl K</kbd>
                            </button>
                        @endif
                    </span>

                    <button type="button" command="show-modal" commandfor="notifications-dialog" class="m3-icon-btn" aria-label="Notifikasi sistem ({{ $notifCount }} item)">
                        <svg class="w-5 h-5" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"/>
                        </svg>
                        @if ($notifCount > 0)
                            <span class="absolute top-1.5 right-1.5 min-w-4 h-4 px-1 rounded-full text-[9px] font-bold flex items-center justify-center text-white bg-rose-600">{{ $notifCount }}</span>
                        @endif
                    </button>

                    <button id="header-theme-btn" type="button" class="m3-icon-btn" aria-label="Ganti tema terang atau gelap">
                        <svg class="w-5 h-5" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M20.354 15.354A9 9 0 018.646 3.646 9.003 9.003 0 0012 21a9.003 9.003 0 008.354-5.646z"/>
                        </svg>
                    </button>

                    <button type="button" command="show-modal" commandfor="account-menu-dialog" class="h-9 ps-1.5 pe-3 rounded-full border border-[var(--outline-variant)] inline-flex items-center gap-2 cursor-pointer" style="background-color: var(--surface-lowest);" aria-label="Menu akun {{ $currentUser->name }}">
                        <span class="w-6 h-6 rounded-full text-[11px] font-bold flex items-center justify-center" style="background-color: var(--primary); color: var(--on-primary);">{{ $userInitial }}</span>
                        <span class="hidden sm:inline text-xs font-semibold">{{ $currentUser->name }}</span>
                    </button>
                </div>
            </header>

            <!-- Main White/Lowest Canvas with Signature 24px Rounded Top-Left Corner -->
            <main id="main-content" tabindex="-1" class="m3-main-canvas px-4 sm:px-6 lg:px-8 py-6">
                @yield('content')
            </main>
        </div>
    </div>

    <!-- Mobile Fixed Bottom Navigation Bar (66px, M3 style) -->
    <nav class="m3-bottom-nav" aria-label="Navigasi Bawah Mobile">
        <a href="{{ route('dashboard', ['scope' => $activeScope, 'period' => $activePeriod]) }}" class="m3-bottom-link {{ request()->routeIs('dashboard*') ? 'is-active' : '' }}">
            <span class="m3-bottom-pill">
                <svg class="w-5 h-5" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6"/>
                </svg>
            </span>
            <span>Dashboard</span>
        </a>
        <a href="{{ route('transactions.index') }}" class="m3-bottom-link {{ request()->routeIs('transactions.*') ? 'is-active' : '' }}">
            <span class="m3-bottom-pill">
                <svg class="w-5 h-5" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2"/>
                </svg>
            </span>
            <span>Transaksi</span>
        </a>
        <a href="{{ route('wallets.index') }}" class="m3-bottom-link {{ request()->routeIs('wallets.*') ? 'is-active' : '' }}">
            <span class="m3-bottom-pill">
                <svg class="w-5 h-5" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"/>
                </svg>
            </span>
            <span>Dompet</span>
        </a>
        <a href="{{ route('categories.index') }}" class="m3-bottom-link {{ request()->routeIs('categories.*', 'budgets.*') ? 'is-active' : '' }}">
            <span class="m3-bottom-pill">
                <svg class="w-5 h-5" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M11 3.055A9.001 9.001 0 1020.945 13H11V3.055z"/>
                </svg>
            </span>
            <span>Anggaran</span>
        </a>
        <a href="{{ route('settings.edit') }}" class="m3-bottom-link {{ request()->routeIs('settings.*') ? 'is-active' : '' }}">
            <span class="m3-bottom-pill">
                <svg class="w-5 h-5" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/>
                </svg>
            </span>
            <span>Akun</span>
        </a>
    </nav>

    <!-- Mobile Navigation Drawer Dialog -->
    <dialog id="mobile-nav-dialog" closedby="any" class="drawer-dialog" aria-labelledby="mobile-nav-title">
        <div class="flex items-center justify-between mb-4">
            <h1 id="mobile-nav-title" class="text-base font-bold">Menu FinBot</h1>
            <form method="dialog">
                <button type="submit" aria-label="Tutup menu" class="m3-icon-btn border border-[var(--outline-variant)]">✕</button>
            </form>
        </div>

        <div class="mb-5">
            <div class="m3-nav-label px-0">Ruang Laporan</div>
            <div class="m3-segmented">
                <a href="{{ route('dashboard', ['scope' => 'all', 'period' => $activePeriod]) }}" aria-current="{{ $activeScope === 'all' ? 'true' : 'false' }}">Semua</a>
                <a href="{{ route('dashboard', ['scope' => 'pribadi', 'period' => $activePeriod]) }}" aria-current="{{ $activeScope === 'pribadi' ? 'true' : 'false' }}">Pribadi</a>
                <a href="{{ route('dashboard', ['scope' => 'konter', 'period' => $activePeriod]) }}" aria-current="{{ $activeScope === 'konter' ? 'true' : 'false' }}">Konter</a>
            </div>
        </div>

        <nav aria-label="Menu Mobile" class="space-y-1.5">
            <a href="{{ route('dashboard', ['scope' => $activeScope, 'period' => $activePeriod]) }}" class="m3-nav-item" aria-current="{{ request()->routeIs('dashboard*') ? 'page' : 'false' }}">Dashboard</a>
            <a href="{{ route('transactions.index') }}" class="m3-nav-item" aria-current="{{ request()->routeIs('transactions.*') ? 'page' : 'false' }}">Riwayat Transaksi</a>
            <a href="{{ route('wallets.index') }}" class="m3-nav-item" aria-current="{{ request()->routeIs('wallets.*') ? 'page' : 'false' }}">Dompet Bersama</a>
            <a href="{{ route('debts.index') }}" class="m3-nav-item" aria-current="{{ request()->routeIs('debts.*') ? 'page' : 'false' }}">Hutang &amp; Piutang</a>
            <a href="{{ route('products.index') }}" class="m3-nav-item" aria-current="{{ request()->routeIs('products.*') ? 'page' : 'false' }}">Produk &amp; Harga</a>
            <a href="{{ route('categories.index') }}" class="m3-nav-item" aria-current="{{ request()->routeIs('categories.*', 'budgets.*') ? 'page' : 'false' }}">Kategori &amp; Anggaran</a>
            <a href="{{ route('whatsapp.index') }}" class="m3-nav-item" aria-current="{{ request()->routeIs('whatsapp.*') ? 'page' : 'false' }}">Bot WhatsApp &amp; AI</a>
            <a href="{{ route('settings.edit') }}" class="m3-nav-item" aria-current="{{ request()->routeIs('settings.*') ? 'page' : 'false' }}">Profil &amp; Pengaturan</a>
        </nav>

        <div class="mt-6 pt-4 border-t border-[var(--outline-variant)]">
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="m3-nav-item w-full text-start text-rose-700 dark:text-rose-400 cursor-pointer">
                    Keluar (Logout)
                </button>
            </form>
        </div>
    </dialog>

    <!-- Notifications Dialog (Bell button - dedicated purpose!) -->
    <dialog id="notifications-dialog" closedby="any" class="app-dialog" aria-labelledby="notifications-title">
        <div class="p-5 sm:p-6 space-y-4">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <h1 id="notifications-title" class="text-base font-bold">Notifikasi &amp; Peringatan</h1>
                    <p class="text-xs text-muted mt-0.5">Status anggaran, parsing WA gagal, dan koneksi bot.</p>
                </div>
                <form method="dialog">
                    <button type="submit" aria-label="Tutup notifikasi" class="m3-icon-btn border border-[var(--outline-variant)]">✕</button>
                </form>
            </div>

            <div class="space-y-2.5 max-h-80 overflow-y-auto">
                @forelse ($notifList as $item)
                    @php
                        $badgeColor = match ($item['level']) {
                            'danger' => 'bg-rose-500/15 text-rose-700 dark:text-rose-300',
                            'warning' => 'bg-amber-500/15 text-amber-700 dark:text-amber-300',
                            default => 'bg-blue-500/15 text-blue-700 dark:text-blue-300',
                        };
                        $badgeLabel = match ($item['level']) {
                            'danger' => 'Perlu Cek',
                            'warning' => 'Peringatan',
                            default => 'Info',
                        };
                    @endphp
                    <div class="m3-row-card space-y-1">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-xs font-bold">{{ $item['title'] }}</span>
                            <span class="px-2 py-0.5 rounded-full text-[10px] font-semibold {{ $badgeColor }}">{{ $badgeLabel }}</span>
                        </div>
                        <p class="text-xs text-muted">{{ $item['detail'] }}</p>
                    </div>
                @empty
                    <div class="m3-row-card text-center py-6 text-xs text-muted">
                        Semua anggaran aman dan belum ada peringatan baru.
                    </div>
                @endforelse
            </div>

            <div class="flex justify-end pt-1">
                <form method="dialog">
                    <button type="submit" class="m3-btn-primary">Tutup</button>
                </form>
            </div>
        </div>
    </dialog>

    <!-- Account Menu Dialog (Top-right Avatar - dedicated purpose!) -->
    <dialog id="account-menu-dialog" closedby="any" class="app-dialog" aria-labelledby="account-menu-title">
        <div class="p-5 sm:p-6 space-y-4">
            <div class="flex items-start justify-between gap-3">
                <div class="flex items-center gap-3">
                    <span class="w-10 h-10 rounded-full text-sm font-bold flex items-center justify-center shrink-0" style="background-color: var(--primary); color: var(--on-primary);">{{ $userInitial }}</span>
                    <div>
                        <h1 id="account-menu-title" class="text-base font-bold leading-tight">{{ $currentUser->name }}</h1>
                        <p class="text-xs text-muted">{{ $currentUser->email }}</p>
                    </div>
                </div>
                <form method="dialog">
                    <button type="submit" aria-label="Tutup menu akun" class="m3-icon-btn border border-[var(--outline-variant)]">✕</button>
                </form>
            </div>

            <div class="m3-row-card space-y-1 text-xs">
                <div class="text-muted">Nomor WA Utama (Bot Whitelist)</div>
                <div class="font-mono-num font-semibold">{{ $currentUser->whatsapp_number ?: 'Belum diatur' }}</div>
            </div>

            <div class="grid grid-cols-1 gap-2">
                <a href="{{ route('settings.edit') }}" class="m3-btn-tonal justify-center no-underline">
                    <span>Profil, Nomor WA &amp; Kata Sandi</span>
                </a>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button type="submit" class="w-full min-h-10 rounded-full text-xs font-semibold border border-rose-500/30 text-rose-700 dark:text-rose-300 hover:bg-rose-500/10 cursor-pointer">
                        Keluar dari Akun (Logout)
                    </button>
                </form>
            </div>
        </div>
    </dialog>

    <div id="page-dialogs">
        @yield('dialogs')
    </div>
    <script type="speculationrules">
        {
            "prefetch": [{
                "where": {
                    "and": [
                        { "href_matches": "/*" },
                        { "not": { "href_matches": "/logout" } },
                        { "not": { "href_matches": "/logout/*" } },
                        { "not": { "href_matches": "/*export*" } }
                    ]
                },
                "eagerness": "moderate"
            }]
        }
    </script>
</body>
</html>
