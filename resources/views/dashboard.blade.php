@extends('layouts.app')

@section('title', 'Dashboard Keuangan | FinBot Ledger')
@section('has_search', '1')

@section('content')
@php
    $scopeLabel = match ($scope) {
        'pribadi' => 'RUANG KEUANGAN PRIBADI',
        'konter' => 'RUANG USAHA KONTER PULSA',
        default => 'SEMUA ARUS KAS (GABUNGAN)',
    };
    $scopeDescription = match ($scope) {
        'pribadi' => 'Menampilkan pemasukan & pengeluaran pribadi dari kas dompet bersama',
        'konter' => 'Menampilkan omzet penjualan pulsa/PPOB, modal server, biaya konter, dan laba bersih',
        default => 'Semua saldo dompet bersama, penjualan konter pulsa, dan pengeluaran pribadi dalam satu layar',
    };
@endphp

<div class="max-w-7xl mx-auto space-y-6">
    <!-- Hero Greeting Block -->
    <section class="flex flex-col md:flex-row md:items-end justify-between gap-4" aria-labelledby="page-title">
        <div class="space-y-1.5">
            <div class="text-[11px] font-bold uppercase tracking-wider" style="color: var(--primary);">{{ $scopeLabel }}</div>
            <h1 id="page-title" tabindex="-1" class="text-[22px] sm:text-2xl font-bold tracking-tight">Halo, {{ $user->name }}</h1>
            <p class="text-[12.5px] text-muted">
                {{ $scopeDescription }} · <span class="font-semibold" style="color: var(--on-surface);">{{ $periodLabel }}</span>.
            </p>
            <div class="pt-2 flex flex-wrap items-center gap-2.5">
                <button type="button" command="show-modal" commandfor="tx-create-dialog" class="m3-btn-primary">
                    <span>+ Catat Transaksi</span>
                </button>
                <a href="{{ route('transactions.index', ['scope' => $scope !== 'all' ? $scope : null]) }}" class="m3-btn-tonal no-underline">
                    <span>Kelola Semua Transaksi</span>
                </a>
            </div>
        </div>

        <nav class="flex flex-wrap items-center gap-1.5" aria-label="Pilih periode laporan">
            @foreach (['month' => 'Bulan Ini', 'week' => '7 Hari', 'today' => 'Hari Ini'] as $key => $label)
                <a
                    href="{{ route('dashboard', ['scope' => $scope, 'period' => $key]) }}"
                    aria-current="{{ $period === $key ? 'true' : 'false' }}"
                    class="m3-chip inline-flex items-center no-underline {{ $period === $key ? 'is-active' : '' }}"
                >{{ $label }}</a>
            @endforeach
        </nav>
    </section>

    @if (session('status_tx'))
        <div role="status" class="rounded-2xl p-3.5 text-xs font-medium bg-emerald-500/15 text-emerald-800 dark:text-emerald-200 border border-emerald-500/30">
            {{ session('status_tx') }}
        </div>
    @endif

    <!-- 4-Column Metric Stat Cards -->
    <section aria-labelledby="kpi-heading">
        <h2 id="kpi-heading" class="visually-hidden">Ringkasan Angka Keuangan</h2>
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-3.5 sm:gap-4">
            <article class="m3-metric-card">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-xs font-medium text-muted">Total Saldo Nyata</span>
                    <span class="w-7 h-7 rounded-full inline-flex items-center justify-center text-xs" style="background-color: var(--primary-container); color: var(--on-primary-container);" aria-hidden="true">💳</span>
                </div>
                <div>
                    <div class="flex items-end justify-between gap-2">
                        <div class="font-mono-num text-base sm:text-xl font-bold tracking-tight">Rp {{ number_format($summary['total_balance'], 0, ',', '.') }}</div>
                        <a href="#dompet-saya" aria-label="Lihat semua dompet" class="text-sm text-muted hover:text-[var(--primary)]">→</a>
                    </div>
                    @if ($summary['server_balance'] > 0)
                        <div class="text-[10.5px] text-muted mt-0.5 font-mono-num">Termasuk server: Rp {{ number_format($summary['server_balance'], 0, ',', '.') }}</div>
                    @endif
                </div>
            </article>

            <article class="m3-metric-card">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-xs font-medium text-muted">{{ $scope === 'konter' ? 'Omzet Penjualan' : 'Uang Masuk' }}</span>
                    <span class="w-7 h-7 rounded-full inline-flex items-center justify-center text-xs bg-emerald-500/15 text-emerald-700 dark:text-emerald-300" aria-hidden="true">↓</span>
                </div>
                <div class="flex items-end justify-between gap-2">
                    <div class="font-mono-num text-base sm:text-xl font-bold tracking-tight text-emerald-700 dark:text-emerald-400">Rp {{ number_format($summary['income_period'], 0, ',', '.') }}</div>
                    <a href="#riwayat-transaksi" aria-label="Lihat pemasukan" class="text-sm text-muted hover:text-[var(--primary)]">→</a>
                </div>
            </article>

            @if ($scope === 'konter')
                <article class="m3-metric-card">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-xs font-medium text-muted">Laba Bersih Konter</span>
                        <span class="w-7 h-7 rounded-full inline-flex items-center justify-center text-xs bg-blue-500/15 text-blue-700 dark:text-blue-300" aria-hidden="true">★</span>
                    </div>
                    <div>
                        <div class="flex items-end justify-between gap-2">
                            <div class="font-mono-num text-base sm:text-xl font-bold tracking-tight {{ $summary['konter_net_profit'] >= 0 ? 'text-blue-700 dark:text-blue-300' : 'text-rose-700 dark:text-rose-400' }}">
                                {{ $summary['konter_net_profit'] >= 0 ? '+' : '-' }}Rp {{ number_format(abs($summary['konter_net_profit']), 0, ',', '.') }}
                            </div>
                            <a href="#riwayat-transaksi" aria-label="Lihat detail penjualan konter" class="text-sm text-muted hover:text-[var(--primary)]">→</a>
                        </div>
                        <div class="text-[10.5px] text-muted mt-0.5 font-mono-num">Biaya konter: Rp {{ number_format($summary['expense_period'], 0, ',', '.') }}</div>
                    </div>
                </article>
            @else
                <article class="m3-metric-card">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-xs font-medium text-muted">{{ $scope === 'pribadi' ? 'Belanja Pribadi' : 'Total Pengeluaran' }}</span>
                        <span class="w-7 h-7 rounded-full inline-flex items-center justify-center text-xs bg-rose-500/15 text-rose-700 dark:text-rose-300" aria-hidden="true">↑</span>
                    </div>
                    <div class="flex items-end justify-between gap-2">
                        <div class="font-mono-num text-base sm:text-xl font-bold tracking-tight text-rose-700 dark:text-rose-400">Rp {{ number_format($summary['expense_period'], 0, ',', '.') }}</div>
                        <a href="#anggaran-kategori" aria-label="Lihat anggaran pengeluaran" class="text-sm text-muted hover:text-[var(--primary)]">→</a>
                    </div>
                </article>
            @endif

            <article class="m3-metric-card">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-xs font-medium text-muted">Via Bot WA &amp; AI</span>
                    <span class="w-7 h-7 rounded-full inline-flex items-center justify-center text-xs bg-sky-500/15 text-sky-700 dark:text-sky-300" aria-hidden="true">💬</span>
                </div>
                <div class="flex items-end justify-between gap-2">
                    <div class="font-mono-num text-base sm:text-xl font-bold tracking-tight">{{ $summary['wa_tx_count'] }} Chat</div>
                    <a href="#bot-wa-panel" aria-label="Lihat log Bot WA" class="text-sm text-muted hover:text-[var(--primary)]">→</a>
                </div>
            </article>
        </div>
    </section>

    <!-- 2-Column Highlight Cards (Distinct Actions, No Duplicate Modals!) -->
    <section aria-labelledby="highlight-heading">
        <h2 id="highlight-heading" class="visually-hidden">Ringkasan Fitur &amp; Status Tahap 1</h2>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <article class="m3-promo-card m3-promo-blue">
                <div class="flex items-start justify-between gap-3">
                    <div class="space-y-1.5">
                        <span class="inline-block px-2.5 py-0.5 rounded-full text-[10.5px] font-bold uppercase tracking-wide text-white bg-blue-700">KONTER PULSA DETAIL</span>
                        <h3 class="text-[15.5px] font-bold">Laba Kotor Penjualan Eceran</h3>
                        <p class="text-xs text-muted leading-relaxed">
                            Setiap penjualan mencatat <strong>harga jual</strong> dan <strong>modal server</strong> sekaligus. Laba kotor periode ini: <strong class="font-mono-num text-blue-700 dark:text-blue-300">+Rp {{ number_format($summary['sale_gross_profit'], 0, ',', '.') }}</strong>.
                        </p>
                    </div>
                    <div class="w-10 h-10 rounded-full shrink-0 flex items-center justify-center" style="background-color: var(--surface-lowest); color: var(--primary);" aria-hidden="true">
                        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/>
                        </svg>
                    </div>
                </div>
                <div>
                    <a href="#riwayat-transaksi" class="m3-btn-primary no-underline">
                        <span>Periksa Detail Penjualan</span>
                        <span aria-hidden="true">→</span>
                    </a>
                </div>
            </article>

            <article class="m3-promo-card m3-promo-sky">
                <div class="flex items-start justify-between gap-3">
                    <div class="space-y-1.5">
                        <span class="inline-block px-2.5 py-0.5 rounded-full text-[10.5px] font-bold uppercase tracking-wide text-white bg-sky-600">SIMULASI FORMAT CHAT</span>
                        <h3 class="text-[15.5px] font-bold">Uji Coba Format Pesan Bot WA</h3>
                        <p class="text-xs text-muted leading-relaxed">
                            Coba format seperti <em>"tsel 20rb m 20150 j 22rb cash"</em> atau <em>"kulak server 1jt bca"</em> sebelum integrasi Baileys di Tahap 3.
                        </p>
                    </div>
                    <div class="w-10 h-10 rounded-full shrink-0 flex items-center justify-center" style="background-color: var(--surface-lowest); color: var(--primary);" aria-hidden="true">
                        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z"/>
                        </svg>
                    </div>
                </div>
                <div>
                    <button type="button" command="show-modal" commandfor="wa-sim-dialog" class="m3-btn-primary">
                        <span>Buka Simulasi Chat WA</span>
                        <span aria-hidden="true">→</span>
                    </button>
                </div>
            </article>
        </div>
    </section>

    <!-- Cashflow Chart & Shared Wallets -->
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
        <section class="m3-tonal-card lg:col-span-7 flex flex-col justify-between gap-4" aria-labelledby="cashflow-heading">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 id="cashflow-heading" class="text-[15.75px] font-bold">Arus Kas Bulan Ini</h2>
                    <p class="text-[11.5px] text-muted">Data langsung dari tabel transaksi (ruang: {{ ucfirst($scope) }})</p>
                </div>
                <div class="flex items-center gap-4 text-xs font-medium">
                    <span class="inline-flex items-center gap-1.5">
                        <span class="w-2.5 h-2.5 rounded-sm bg-blue-600" aria-hidden="true"></span> Masuk / Omzet
                    </span>
                    <span class="inline-flex items-center gap-1.5">
                        <span class="w-2.5 h-2.5 rounded-sm bg-rose-500" aria-hidden="true"></span> Keluar
                    </span>
                </div>
            </div>

            @php
                $maxVal = max(1, ...array_map(fn($c) => max($c['income'], $c['expense']), $cashflow));
            @endphp
            <figure class="space-y-3">
                <div class="grid grid-cols-4 gap-3 sm:gap-5 items-end h-48 pt-3 px-2 border-b border-[var(--outline-variant)]">
                    @foreach ($cashflow as $week)
                        @php
                            $inPct = round(($week['income'] / $maxVal) * 100);
                            $exPct = round(($week['expense'] / $maxVal) * 100);
                        @endphp
                        <div class="flex flex-col items-center gap-2 h-full justify-end">
                            <div class="flex items-end gap-1.5 sm:gap-2 w-full justify-center h-36">
                                <div class="w-5 sm:w-7 bar-fill-income" style="block-size: {{ max(4, $inPct) }}%" title="Masuk {{ $week['label'] }}: Rp {{ number_format($week['income'], 0, ',', '.') }}"></div>
                                <div class="w-5 sm:w-7 bar-fill-expense" style="block-size: {{ max(4, $exPct) }}%" title="Keluar {{ $week['label'] }}: Rp {{ number_format($week['expense'], 0, ',', '.') }}"></div>
                            </div>
                            <span class="text-[11px] font-medium text-muted pb-1.5">{{ $week['label'] }}</span>
                        </div>
                    @endforeach
                </div>
                <figcaption class="text-xs text-muted flex flex-wrap justify-between gap-2">
                    <span>Masuk bulan ini: <strong class="font-mono-num text-blue-700 dark:text-blue-300">Rp {{ number_format(array_sum(array_column($cashflow, 'income')), 0, ',', '.') }}</strong></span>
                    <span>Keluar bulan ini: <strong class="font-mono-num text-rose-700 dark:text-rose-400">Rp {{ number_format(array_sum(array_column($cashflow, 'expense')), 0, ',', '.') }}</strong></span>
                </figcaption>
            </figure>
        </section>

        <section id="dompet-saya" class="m3-tonal-card lg:col-span-5 space-y-3.5" aria-labelledby="wallets-heading">
            <div class="flex items-center justify-between gap-2">
                <div>
                    <h2 id="wallets-heading" class="text-[15.75px] font-bold">Dompet Bersama</h2>
                    <p class="text-[11.5px] text-muted">Termasuk kata kunci alias untuk Bot WA</p>
                </div>
                <a href="{{ route('wallets.index') }}" class="text-xs font-semibold hover:underline no-underline" style="color: var(--primary);">Kelola →</a>
            </div>

            <div class="space-y-2.5">
                @forelse ($wallets as $w)
                    @php
                        $lastTxTime = $w->transactions->first()?->transacted_at?->diffForHumans() ?? 'Belum ada transaksi';
                        $aliasesText = collect($w->aliases ?? [])->take(3)->implode(', ');
                    @endphp
                    <div class="rounded-2xl p-3 border border-[var(--outline-variant)] flex items-center justify-between gap-3" style="background-color: var(--surface-lowest);">
                        <div class="min-w-0">
                            <div class="flex items-center gap-1.5">
                                <span class="font-semibold text-[13px] truncate">{{ $w->name }}</span>
                                @if ($w->is_server_balance)
                                    <span class="px-1.5 py-0.5 rounded-full text-[9.5px] font-bold bg-sky-500/15 text-sky-700 dark:text-sky-300">Server</span>
                                @endif
                            </div>
                            <div class="text-[11px] text-muted truncate">
                                {{ $w->typeLabel() }} · {{ $lastTxTime }}
                                @if ($aliasesText !== '')
                                    · Alias: <span class="font-mono-num">{{ $aliasesText }}</span>
                                @endif
                            </div>
                        </div>
                        <div class="font-mono-num font-bold text-[13px] whitespace-nowrap">
                            Rp {{ number_format($w->balance, 0, ',', '.') }}
                        </div>
                    </div>
                @empty
                    <div class="m3-row-card text-xs text-muted text-center py-6">
                        Belum ada dompet tercatat di database.
                    </div>
                @endforelse
            </div>
        </section>
    </div>

    <!-- Budgets + Live Bot WA Logs -->
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
        <section id="anggaran-kategori" class="m3-tonal-card lg:col-span-6 space-y-4" aria-labelledby="budget-heading">
            <div class="flex items-start justify-between gap-2">
                <div>
                    <h2 id="budget-heading" class="text-[15.75px] font-bold">Batas Anggaran Bulan Ini</h2>
                    <p class="text-[11.5px] text-muted">Dihitung otomatis dari transaksi pengeluaran di database</p>
                </div>
                <a href="{{ route('categories.index') }}" class="text-xs font-semibold hover:underline no-underline shrink-0" style="color: var(--primary);">Atur →</a>
            </div>

            <div class="space-y-3.5">
                @forelse ($budgets as $b)
                    @php
                        $pct = $b['pct'];
                        $barColor = $pct >= 90 ? 'bg-rose-500' : ($pct >= 75 ? 'bg-amber-500' : 'bg-blue-600');
                    @endphp
                    <div class="space-y-1.5">
                        <div class="flex items-center justify-between gap-2 text-xs">
                            <span class="font-semibold">
                                {{ $b['category'] }}
                                <span class="font-normal text-muted">({{ $b['scope'] === 'konter' ? 'Konter' : 'Pribadi' }} · {{ $b['count'] }}x)</span>
                            </span>
                            <span class="font-mono-num">
                                <strong>Rp {{ number_format($b['spent'], 0, ',', '.') }}</strong>
                                <span class="text-muted">/ Rp {{ number_format($b['limit'], 0, ',', '.') }}</span>
                            </span>
                        </div>
                        <div class="w-full h-2 rounded-full bg-slate-500/15 overflow-hidden" role="progressbar" aria-valuenow="{{ $pct }}" aria-valuemin="0" aria-valuemax="100" aria-label="Anggaran {{ $b['category'] }}">
                            <div class="h-full rounded-full {{ $barColor }}" style="inline-size: {{ $pct }}%"></div>
                        </div>
                    </div>
                @empty
                    <div class="m3-row-card text-xs text-muted text-center py-6">
                        Belum ada batas anggaran untuk ruang ini di bulan berjalan.
                    </div>
                @endforelse
            </div>
        </section>

        <section id="bot-wa-panel" class="m3-tonal-card lg:col-span-6 space-y-3.5 flex flex-col justify-between" aria-labelledby="wa-heading">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <h2 id="wa-heading" class="text-[15.75px] font-bold">Log Pesan Bot WhatsApp</h2>
                    <p class="text-[11.5px] text-muted">Rekaman pesan masuk &amp; status parsing dari database</p>
                </div>
                <span class="px-2.5 py-0.5 rounded-full text-[10.5px] font-semibold {{ ($waSetting?->connection_status === 'connected') ? 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-300' : 'bg-amber-500/15 text-amber-700 dark:text-amber-300' }}">
                    {{ ($waSetting?->connection_status === 'connected') ? 'Terhubung' : 'Tahap 3' }}
                </span>
            </div>

            <div id="wa-live-feed" class="space-y-2.5">
                @forelse ($waLogs as $log)
                    @php
                        $isFailed = $log->status === 'failed';
                        $payload = $log->parsed_payload ?? [];
                    @endphp
                    <div class="rounded-2xl p-3 border border-[var(--outline-variant)] text-xs space-y-1" style="background-color: var(--surface-lowest);">
                        <div class="flex items-center justify-between gap-2 text-muted">
                            <span class="font-mono-num">{{ $log->sender_number }} · {{ $log->created_at?->diffForHumans() }}</span>
                            <span class="font-semibold {{ $isFailed ? 'text-rose-700 dark:text-rose-400' : 'text-emerald-700 dark:text-emerald-400' }}">
                                {{ $isFailed ? 'Gagal Parse' : 'Tercatat' }}
                            </span>
                        </div>
                        <div class="font-semibold text-[13px]">"{{ $log->raw_message }}"</div>
                        @if ($isFailed)
                            <div class="text-rose-700 dark:text-rose-400">⚠ {{ $log->error_message }}</div>
                        @elseif ($log->transaction)
                            <div class="text-muted">
                                → {{ $log->transaction->category?->name ?? '-' }}
                                · <span class="font-mono-num">Rp {{ number_format($log->transaction->amount, 0, ',', '.') }}</span>
                                @if ($log->transaction->type === 'sale')
                                    (Laba: <strong class="font-mono-num text-blue-700 dark:text-blue-300">+Rp {{ number_format($log->transaction->profitAmount(), 0, ',', '.') }}</strong>)
                                @endif
                            </div>
                        @elseif (! empty($payload['amount']))
                            <div class="text-muted">→ Nominal terdeteksi: Rp {{ number_format((int) $payload['amount'], 0, ',', '.') }}</div>
                        @endif
                    </div>
                @empty
                    <div class="m3-row-card text-xs text-muted text-center py-6">
                        Belum ada log pesan WhatsApp.
                    </div>
                @endforelse
            </div>
        </section>
    </div>

    <!-- Recent Transactions Table -->
    <section id="riwayat-transaksi" class="space-y-4" aria-labelledby="tx-table-heading">
        <div class="flex flex-col md:flex-row md:items-center justify-between gap-3">
            <div>
                <h2 id="tx-table-heading" class="text-[15.75px] font-bold">Transaksi Terbaru</h2>
                <p id="tx-count-label" class="text-[11.5px] text-muted">{{ $transactions->count() }} transaksi ditampilkan</p>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <div class="flex flex-wrap items-center gap-1.5" role="group" aria-label="Filter jenis transaksi">
                    <button type="button" data-tx-filter="all" aria-pressed="true" class="m3-chip is-active">Semua</button>
                    <button type="button" data-tx-filter="sale" aria-pressed="false" class="m3-chip">Penjualan Konter</button>
                    <button type="button" data-tx-filter="expense" aria-pressed="false" class="m3-chip">Pengeluaran</button>
                    <button type="button" data-tx-filter="income" aria-pressed="false" class="m3-chip">Pemasukan</button>
                    <button type="button" data-tx-filter="transfer" aria-pressed="false" class="m3-chip">Kulak/Transfer</button>
                    <button type="button" data-tx-filter="wa" aria-pressed="false" class="m3-chip">Via WA</button>
                </div>

                <div class="min-w-[12rem] flex-1 sm:flex-none">
                    <label for="tx-search" class="visually-hidden">Cari transaksi</label>
                    <input id="tx-search" type="search" placeholder="Cari transaksi / dompet..." class="w-full min-h-9 px-3.5 py-1.5 rounded-full text-xs border border-[var(--outline-variant)]" style="background-color: var(--surface-low);">
                </div>
            </div>
        </div>

        <div tabindex="0" role="region" aria-labelledby="tx-table-heading" class="table-wrapper">
            <table class="tx-table">
                <caption class="visually-hidden">Daftar transaksi keuangan dan konter pulsa terbaru</caption>
                <thead>
                    <tr>
                        <th scope="col">Keterangan</th>
                        <th scope="col">Ruang &amp; Kategori</th>
                        <th scope="col">Dompet</th>
                        <th scope="col">Sumber</th>
                        <th scope="col">Nominal &amp; Laba</th>
                    </tr>
                </thead>
                <tbody id="tx-tbody">
                    @foreach ($transactions as $tx)
                        @php
                            $sign = in_array($tx->type, ['income', 'sale'], true) ? '+' : ($tx->type === 'expense' ? '-' : '');
                            $amtColor = match ($tx->type) {
                                'income', 'sale' => 'text-emerald-700 dark:text-emerald-400',
                                'transfer' => 'text-blue-700 dark:text-blue-400',
                                default => 'text-rose-700 dark:text-rose-400',
                            };
                            $walletDisplay = $tx->wallet?->name ?? '-';
                            if ($tx->type === 'transfer' && $tx->targetWallet) {
                                $walletDisplay = $walletDisplay.' → '.$tx->targetWallet->name;
                            }
                        @endphp
                        <tr data-tx-row data-type="{{ $tx->type }}" data-source="{{ $tx->sourceLabel() }}">
                            <th scope="row">
                                <div class="font-semibold text-[13px]">{{ $tx->title }}</div>
                                <div class="font-mono-num text-[11px] text-muted mt-0.5">
                                    {{ $tx->transacted_at->format('d M, H:i') }}
                                    @if ($tx->raw_message)
                                        · "{{ $tx->raw_message }}"
                                    @endif
                                </div>
                            </th>
                            <td>
                                <div class="flex flex-wrap items-center gap-1">
                                    <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold uppercase {{ $tx->scope === 'konter' ? 'bg-indigo-500/15 text-indigo-700 dark:text-indigo-300' : 'bg-slate-500/15 text-slate-700 dark:text-slate-300' }}">
                                        {{ $tx->scope }}
                                    </span>
                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-blue-500/10 text-blue-700 dark:text-blue-300">
                                        {{ $tx->category?->name ?? 'Tanpa Kategori' }}
                                    </span>
                                </div>
                            </td>
                            <td class="text-xs font-medium">
                                <div>{{ $walletDisplay }}</div>
                                @if ($tx->type === 'sale' && $tx->targetWallet)
                                    <div class="text-[10.5px] text-muted">Modal: {{ $tx->targetWallet->name }}</div>
                                @endif
                            </td>
                            <td>
                                @if ($tx->isFromWhatsapp())
                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-emerald-500/15 text-emerald-700 dark:text-emerald-300">
                                        {{ $tx->sourceLabel() }}
                                    </span>
                                @else
                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-medium bg-slate-500/10">
                                        {{ $tx->sourceLabel() }}
                                    </span>
                                @endif
                            </td>
                            <td class="font-mono-num text-[13px] font-bold whitespace-nowrap {{ $amtColor }}">
                                <div>{{ $sign }}Rp {{ number_format($tx->amount, 0, ',', '.') }}</div>
                                @if ($tx->type === 'sale' && $tx->cost_amount > 0)
                                    <div class="text-[10.5px] font-normal text-muted">
                                        Modal Rp {{ number_format($tx->cost_amount, 0, ',', '.') }} · Laba <strong class="text-blue-700 dark:text-blue-300">+Rp {{ number_format($tx->profitAmount(), 0, ',', '.') }}</strong>
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    <tr id="tx-empty-row" hidden>
                        <td colspan="5" class="text-center py-8 text-xs text-muted">
                            Tidak ada transaksi yang cocok dengan filter atau pencarian.
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>

    <!-- Bottom Banner: Points to Next Stage / Profile Setup -->
    <section class="m3-banner flex flex-col sm:flex-row sm:items-center justify-between gap-4" aria-labelledby="banner-heading">
        <div class="flex items-center gap-3.5">
            <div class="w-11 h-11 rounded-full shrink-0 flex items-center justify-center" style="background-color: var(--primary); color: var(--on-primary);" aria-hidden="true">
                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/>
                </svg>
            </div>
            <div>
                <h2 id="banner-heading" class="text-[14.5px] font-bold">Tahap 2 Aktif: Kelola Dompet, Anggaran &amp; Transaksi Lengkap</h2>
                <p class="text-xs opacity-85">Catat penjualan konter, kelola dompet &amp; alias WA langsung dari web sebelum integrasi Bot WA di Tahap 3.</p>
            </div>
        </div>
        <a href="{{ route('wallets.index') }}" class="m3-btn-primary shrink-0 no-underline">
            <span>Kelola Dompet &amp; Alias</span>
        </a>
    </section>
</div>
@endsection

@section('dialogs')
    @include('transactions._create_dialog')
    <!-- Quick Search Dialog (Ctrl+K) -->
    <dialog id="quick-search-dialog" closedby="any" class="app-dialog" aria-labelledby="quick-search-title">
        <div class="p-5 sm:p-6 space-y-4">
            <div class="flex items-center justify-between gap-3">
                <h1 id="quick-search-title" class="text-base font-bold">Cari Cepat Transaksi</h1>
                <form method="dialog">
                    <button type="submit" aria-label="Tutup pencarian" class="m3-icon-btn border border-[var(--outline-variant)]">✕</button>
                </form>
            </div>
            <div>
                <label for="quick-search-input" class="visually-hidden">Kata kunci transaksi</label>
                <input id="quick-search-input" type="search" autofocus placeholder="Ketik nama produk, dompet, atau chat WA..." class="w-full min-h-10 px-4 py-2 rounded-full text-sm border border-[var(--outline-variant)]" style="background-color: var(--surface-low);">
            </div>
            <div id="quick-search-results" class="space-y-2 max-h-72 overflow-y-auto"></div>
        </div>
    </dialog>

    <!-- WhatsApp Chat Simulator Dialog (Single clean simulator trigger) -->
    <dialog id="wa-sim-dialog" closedby="any" class="app-dialog" aria-labelledby="wa-sim-title">
        <div class="p-5 sm:p-6 space-y-4">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <h1 id="wa-sim-title" class="text-base font-bold">Uji Coba Simulasi Chat Bot WA</h1>
                    <p class="text-xs text-muted mt-0.5">Preview cara bot menerjemahkan chat pribadi &amp; penjualan konter (belum tersimpan permanen ke DB sampai Tahap 3).</p>
                </div>
                <form method="dialog">
                    <button type="submit" aria-label="Tutup simulasi" class="m3-icon-btn border border-[var(--outline-variant)]">✕</button>
                </form>
            </div>

            <div class="space-y-2">
                <span class="text-xs font-medium text-muted">Contoh format konter &amp; pribadi:</span>
                <div class="flex flex-wrap gap-1.5">
                    <button type="button" data-wa-sample="tsel 20rb m 20150 j 22rb cash" class="m3-chip text-xs">tsel 20rb m 20150 j 22rb cash</button>
                    <button type="button" data-wa-sample="kulak server 1jt bca" class="m3-chip text-xs">kulak server 1jt bca</button>
                    <button type="button" data-wa-sample="makan siang 18rb cash" class="m3-chip text-xs">makan siang 18rb cash</button>
                </div>
            </div>

            <form id="wa-sim-form" class="space-y-3">
                <div>
                    <label for="wa-sim-input" class="block text-xs font-semibold mb-1.5">Pesan WhatsApp Anda</label>
                    <input id="wa-sim-input" type="text" required autofocus placeholder="Contoh: token 50rb 50300 53000 dana" class="w-full min-h-10 px-4 py-2 rounded-full text-sm border border-[var(--outline-variant)]" style="background-color: var(--surface-low);">
                </div>

                <div id="wa-sim-result" hidden class="m3-row-card"></div>

                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" data-close-dialog class="m3-chip px-4">Tutup</button>
                    <button type="submit" class="m3-btn-primary">Coba Parse</button>
                </div>
            </form>
        </div>
    </dialog>
@endsection
