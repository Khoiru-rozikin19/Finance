@extends('layouts.app')

@section('title', 'Dashboard Keuangan | FinBot Ledger')
@section('has_search', '1')

@section('content')
@php
    $scopeLabel = match ($scope) {
        'pribadi' => 'KEUANGAN PRIBADI',
        'konter' => 'USAHA KONTER PULSA',
        default => 'RINGKASAN KESELURUHAN',
    };
    $scopeDescription = match ($scope) {
        'pribadi' => 'Pemasukan, belanja pribadi, dan posisi kas di dompet bersama',
        'konter' => 'Omzet penjualan pulsa/kuota, modal server, biaya konter, dan laba bersih',
        default => 'Gabungan seluruh dompet bersama, omzet konter pulsa, dan arus kas pribadi',
    };

    $cashflowInTotal = array_sum(array_column($cashflow, 'income'));
    $cashflowOutTotal = array_sum(array_column($cashflow, 'expense'));
    $cashflowProfitTotal = array_sum(array_column($cashflow, 'profit'));
    $cashflowPendingProfitTotal = array_sum(array_column($cashflow, 'pending_profit'));
    $cashflowDebtTotal = array_sum(array_column($cashflow, 'debt'));
    $cashflowDebtRemainingTotal = array_sum(array_column($cashflow, 'debt_remaining'));
    $cashflowNetTotal = $cashflowInTotal - $cashflowOutTotal;

    $cfBarMax = max(1, ...array_map(fn ($c) => max($c['income'], $c['expense']), $cashflow));
    $cfLineMax = max(1, ...array_map(fn ($c) => max($c['profit'], $c['debt']), $cashflow));
    $cfLineMin = min(0, ...array_map(fn ($c) => $c['profit'], $cashflow));
    $cfLineSpan = max(1, $cfLineMax - $cfLineMin);

    $defaultWeekIdx = min(3, max(0, (int) floor((now()->day - 1) / 7)));
    $defaultWeek = $cashflow[$defaultWeekIdx] ?? $cashflow[0];

    $fmtShortRp = function (int $val): string {
        if ($val === 0) {
            return 'Rp 0';
        }
        $prefix = $val < 0 ? '-Rp ' : 'Rp ';
        $abs = abs($val);
        if ($abs >= 1_000_000) {
            $num = $abs / 1_000_000;
            $dec = ($abs % 1_000_000) === 0 ? 0 : 1;

            return $prefix.number_format($num, $dec, ',', '.').'jt';
        }
        if ($abs >= 1_000) {
            return $prefix.number_format((int) round($abs / 1_000), 0, ',', '.').'rb';
        }

        return $prefix.number_format($abs, 0, ',', '.');
    };

    $totalWalletPositive = max(1, (int) $wallets->where('balance', '>', 0)->sum('balance'));
    $waConnected = ($waSetting?->connection_status === 'connected');
@endphp

<div class="max-w-7xl mx-auto space-y-5">
    <!-- Hero Greeting & Period Bar -->
    <section class="m3-hero-card flex flex-col lg:flex-row lg:items-center justify-between gap-4" aria-labelledby="page-title">
        <div class="space-y-1.5 min-w-0">
            <div class="flex flex-wrap items-center gap-2">
                <span class="m3-eyebrow-pill">{{ $scopeLabel }}</span>
                <span class="text-[11px] font-semibold text-muted">{{ $periodLabel }}</span>
            </div>
            <h1 id="page-title" tabindex="-1" class="text-xl sm:text-2xl font-bold tracking-tight">Halo, {{ $user->name }}</h1>
            <p class="text-[12.5px] text-muted">{{ $scopeDescription }}</p>
        </div>

        <div class="flex flex-col sm:flex-row sm:items-center gap-2.5 shrink-0">
            <nav class="m3-segmented" aria-label="Pilih periode laporan">
                @foreach (['month' => 'Bulan Ini', 'week' => '7 Hari', 'today' => 'Hari Ini'] as $key => $label)
                    <a
                        href="{{ route('dashboard', ['scope' => $scope, 'period' => $key]) }}"
                        aria-current="{{ $period === $key ? 'true' : 'false' }}"
                    >{{ $label }}</a>
                @endforeach
            </nav>

            <div class="flex flex-wrap items-center gap-2">
                <button type="button" command="show-modal" commandfor="tx-create-dialog" class="m3-btn-primary">
                    <span>+ Catat Transaksi</span>
                </button>
                <a href="{{ route('transactions.index', ['scope' => $scope !== 'all' ? $scope : null]) }}" class="m3-btn-tonal no-underline">
                    <span>Riwayat →</span>
                </a>
            </div>
        </div>
    </section>

    @if (session('status_tx'))
        <div role="status" class="rounded-2xl p-3.5 text-xs font-medium bg-emerald-500/15 text-emerald-800 dark:text-emerald-200 border border-emerald-500/30">
            {{ session('status_tx') }}
        </div>
    @endif

    <!-- 4-Column Executive KPI Grid -->
    <section aria-labelledby="kpi-heading">
        <h2 id="kpi-heading" class="visually-hidden">Ringkasan Angka Keuangan</h2>
        <div class="dash-kpi-grid {{ $scope !== 'pribadi' ? 'dash-kpi-grid--split' : '' }}">
            <article class="dash-kpi-card {{ $scope !== 'pribadi' ? 'max-lg:col-span-2' : '' }} m3-card-blue">
                <header class="flex items-center justify-between gap-2">
                    <span class="text-xs font-semibold text-muted">Total Saldo Nyata</span>
                    <span class="w-7 h-7 rounded-full inline-flex items-center justify-center text-xs" style="background-color: var(--primary-container); color: var(--on-primary-container);" aria-hidden="true">💳</span>
                </header>
                <div class="flex items-baseline justify-between gap-2">
                    <div class="font-mono-num text-lg sm:text-xl font-bold tracking-tight">Rp {{ number_format($summary['total_balance'], 0, ',', '.') }}</div>
                    <a href="{{ route('wallets.index') }}" aria-label="Kelola semua dompet" class="text-xs font-semibold no-underline hover:underline" style="color: var(--primary);">Dompet →</a>
                </div>
                <footer class="text-[11px] text-muted font-mono-num space-y-0.5">
                    @if ($summary['server_balance'] > 0)
                        <div>Server pulsa: Rp {{ number_format($summary['server_balance'], 0, ',', '.') }}</div>
                    @endif
                    @if ($summary['open_receivable'] > 0)
                        <div>
                            <a href="{{ route('debts.index') }}" class="font-semibold text-amber-700 dark:text-amber-300 no-underline hover:underline">
                                + Piutang pelanggan (terpisah): Rp {{ number_format($summary['open_receivable'], 0, ',', '.') }} →
                            </a>
                        </div>
                    @endif
                </footer>
            </article>

            @if ($scope === 'pribadi')
                <article class="dash-kpi-card m3-card-emerald">
                    <header class="flex items-center justify-between gap-2">
                        <span class="text-xs font-semibold text-muted">Uang Masuk</span>
                        <span class="w-7 h-7 rounded-full inline-flex items-center justify-center text-xs bg-emerald-500/15 text-emerald-700 dark:text-emerald-300" aria-hidden="true">↓</span>
                    </header>
                    <div class="flex items-baseline justify-between gap-2">
                        <div class="font-mono-num text-lg sm:text-xl font-bold tracking-tight text-emerald-700 dark:text-emerald-400">Rp {{ number_format($summary['income_period'], 0, ',', '.') }}</div>
                        <a href="{{ route('transactions.index', ['scope' => 'pribadi']) }}" aria-label="Lihat detail pemasukan" class="text-xs font-semibold text-emerald-700 dark:text-emerald-300 no-underline hover:underline">Detail →</a>
                    </div>
                    <footer class="text-[11px] text-muted font-mono-num space-y-0.5">
                        @if (($summary['receivable_paid_period'] ?? 0) > 0)
                            <div>
                                <a href="{{ route('debts.index', ['tab' => 'paid']) }}" class="font-semibold text-emerald-700 dark:text-emerald-300 no-underline hover:underline">
                                    + Pelunasan piutang masuk: Rp {{ number_format($summary['receivable_paid_period'], 0, ',', '.') }} →
                                </a>
                            </div>
                        @else
                            <div>{{ $summary['tx_count_period'] }} transaksi di periode ini</div>
                        @endif
                    </footer>
                </article>
            @else
                <article class="dash-kpi-card dash-kpi-card--split m3-card-emerald">
                    <header class="flex items-center justify-between gap-2">
                        <span class="text-xs font-semibold text-muted">Arus Keuangan</span>
                        <div class="flex items-center gap-2 shrink-0">
                            <a href="{{ route('transactions.index', ['scope' => $scope !== 'all' ? $scope : null]) }}" aria-label="Lihat detail arus keuangan" class="text-xs font-semibold text-emerald-700 dark:text-emerald-300 no-underline hover:underline">Detail →</a>
                            <span class="w-7 h-7 rounded-full inline-flex items-center justify-center text-xs bg-emerald-500/15 text-emerald-700 dark:text-emerald-300" aria-hidden="true">⇅</span>
                        </div>
                    </header>
                    <div class="grid grid-cols-2 divide-x divide-emerald-500/25 gap-2.5 items-center">
                        <div class="min-w-0">
                            <div class="text-[11px] font-medium text-muted">Masuk / Omzet</div>
                            <div class="font-mono-num text-[15px] sm:text-base xl:text-lg font-bold tracking-tight text-emerald-700 dark:text-emerald-400 whitespace-nowrap">
                                Rp {{ number_format($summary['income_period'], 0, ',', '.') }}
                            </div>
                        </div>
                        <div class="min-w-0 ps-2.5">
                            <div class="text-[11px] font-medium text-muted">Modal Keluar</div>
                            <div class="font-mono-num text-[15px] sm:text-base xl:text-lg font-bold tracking-tight text-rose-700 dark:text-rose-400 whitespace-nowrap">
                                Rp {{ number_format($summary['modal_period'], 0, ',', '.') }}
                            </div>
                        </div>
                    </div>
                    <footer class="text-[11px] text-muted font-mono-num space-y-0.5">
                        @if (($summary['receivable_paid_period'] ?? 0) > 0)
                            <div>
                                <a href="{{ route('debts.index', ['tab' => 'paid']) }}" class="font-semibold text-emerald-700 dark:text-emerald-300 no-underline hover:underline">
                                    + Pelunasan piutang masuk: Rp {{ number_format($summary['receivable_paid_period'], 0, ',', '.') }} →
                                </a>
                            </div>
                        @else
                            <div>{{ $summary['tx_count_period'] }} transaksi di periode ini</div>
                        @endif
                    </footer>
                </article>
            @endif

            @if ($scope === 'konter')
                <article class="dash-kpi-card m3-card-cyan">
                    <header class="flex items-center justify-between gap-2">
                        <span class="text-xs font-semibold text-muted">Laba Bersih Konter</span>
                        <span class="w-7 h-7 rounded-full inline-flex items-center justify-center text-xs bg-blue-500/15 text-blue-700 dark:text-blue-300" aria-hidden="true">★</span>
                    </header>
                    <div class="flex items-baseline justify-between gap-2">
                        <div class="font-mono-num text-lg sm:text-xl font-bold tracking-tight {{ $summary['konter_net_profit'] >= 0 ? 'text-blue-700 dark:text-blue-300' : 'text-rose-700 dark:text-rose-400' }}">
                            {{ $summary['konter_net_profit'] >= 0 ? '+' : '-' }}Rp {{ number_format(abs($summary['konter_net_profit']), 0, ',', '.') }}
                        </div>
                        <button type="button" command="show-modal" commandfor="kpi-dialog-konter-profit" aria-label="Lihat rincian Laba Bersih Konter" class="text-xs font-semibold text-blue-700 dark:text-blue-300 hover:underline cursor-pointer bg-transparent border-0 p-0">Rincian →</button>
                    </div>
                    <footer class="text-[11px] text-muted font-mono-num">
                        Biaya konter: Rp {{ number_format($summary['expense_period'], 0, ',', '.') }}
                        @if (($summary['konter_income'] ?? 0) > 0)
                            · Jasa non-modal: +Rp {{ number_format($summary['konter_income'], 0, ',', '.') }}
                        @endif
                        @if (($summary['sale_pending_debt_profit'] ?? 0) > 0)
                            · Di piutang: +Rp {{ number_format($summary['sale_pending_debt_profit'], 0, ',', '.') }}
                        @endif
                    </footer>
                </article>
            @else
                <article class="dash-kpi-card m3-card-rose">
                    <header class="flex items-center justify-between gap-2">
                        <span class="text-xs font-semibold text-muted">{{ $scope === 'pribadi' ? 'Belanja Pribadi' : 'Total Pengeluaran' }}</span>
                        <span class="w-7 h-7 rounded-full inline-flex items-center justify-center text-xs bg-rose-500/15 text-rose-700 dark:text-rose-300" aria-hidden="true">↑</span>
                    </header>
                    <div class="flex items-baseline justify-between gap-2">
                        <div class="font-mono-num text-lg sm:text-xl font-bold tracking-tight text-rose-700 dark:text-rose-400">Rp {{ number_format($summary['expense_period'], 0, ',', '.') }}</div>
                        <a href="{{ route('transactions.index', ['scope' => $scope !== 'all' ? $scope : null, 'type' => 'expense']) }}" aria-label="Lihat detail pengeluaran" class="text-xs font-semibold text-rose-700 dark:text-rose-300 no-underline hover:underline">Detail →</a>
                    </div>
                    <footer class="text-[11px] text-muted">
                        @if ($scope === 'all' && $summary['konter_net_profit'] !== 0)
                            Laba konter: <strong class="font-mono-num text-blue-700 dark:text-blue-300">+Rp {{ number_format($summary['konter_net_profit'], 0, ',', '.') }}</strong>
                        @else
                            <a href="#anggaran-kategori" class="text-muted no-underline hover:underline">Cek batas anggaran →</a>
                        @endif
                    </footer>
                </article>
            @endif

            <article class="dash-kpi-card m3-card-violet">
                <header class="flex items-center justify-between gap-2">
                    <span class="text-xs font-semibold text-muted">Otomasi Bot WA</span>
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold {{ $waConnected ? 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-300' : 'bg-amber-500/15 text-amber-700 dark:text-amber-300' }}">
                        {{ $waConnected ? 'Online' : 'Offline' }}
                    </span>
                </header>
                <div class="flex items-baseline justify-between gap-2">
                    <div class="font-mono-num text-lg sm:text-xl font-bold tracking-tight">{{ $summary['wa_tx_count'] }} Transaksi</div>
                    <a href="{{ route('whatsapp.index') }}" aria-label="Pengaturan Bot WA" class="text-xs font-semibold no-underline hover:underline" style="color: var(--primary);">Atur →</a>
                </div>
                <footer class="text-[11px] text-muted truncate">
                    Model AI: <span class="font-semibold">{{ $activeAiProfile?->label ?? 'Rule / Nonaktif' }}</span>
                </footer>
            </article>
        </div>
    </section>

    <!-- Main Financial Picture: Cashflow Chart (7) + Wallets Distribution (5) -->
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
        <section class="m3-tonal-card lg:col-span-7 flex flex-col justify-between gap-3.5" aria-labelledby="cashflow-heading">
            @php
                $svgW = 640;
                $xStart = 56;
                $xEnd = 584;
                $colW = ($xEnd - $xStart) / 4; // 132
                $yTop = 16;
                $yBottom = 186;
                $plotH = $yBottom - $yTop; // 170
                $yZeroLine = $yBottom - (($cfLineMin < 0 ? (0 - $cfLineMin) / $cfLineSpan : 0) * $plotH);

                $profitPts = [];
                $debtPts = [];
                foreach ($cashflow as $idx => $wk) {
                    $cx = round($xStart + ($idx + 0.5) * $colW, 1);
                    $py = round($yBottom - ((($wk['profit'] - $cfLineMin) / $cfLineSpan) * $plotH), 1);
                    $dy = round($yBottom - ((($wk['debt'] - $cfLineMin) / $cfLineSpan) * $plotH), 1);
                    $profitPts[] = [$cx, $py];
                    $debtPts[] = [$cx, $dy];
                }

                $buildSmoothPath = function (array $pts): string {
                    if ($pts === []) {
                        return '';
                    }
                    $d = "M {$pts[0][0]},{$pts[0][1]}";
                    for ($i = 0; $i < count($pts) - 1; $i++) {
                        [$x0, $y0] = $pts[$i];
                        [$x1, $y1] = $pts[$i + 1];
                        $dx = round(($x1 - $x0) * 0.42, 1);
                        $d .= " C ".($x0 + $dx).",{$y0} ".($x1 - $dx).",{$y1} {$x1},{$y1}";
                    }

                    return $d;
                };

                $profitCurvePath = $buildSmoothPath($profitPts);
                $profitAreaPath = $profitCurvePath
                    .' L '.$profitPts[count($profitPts) - 1][0].','.round($yZeroLine, 1)
                    .' L '.$profitPts[0][0].','.round($yZeroLine, 1).' Z';
                $debtCurvePath = $buildSmoothPath($debtPts);

                $roundedTopBarPath = function (float $x, float $y, float $w, float $bottom, float $r = 5.0): string {
                    $h = max(0.0, $bottom - $y);
                    $rad = min($r, $w / 2, $h);
                    if ($h <= 0.1) {
                        return '';
                    }
                    $yBody = $y + $rad;

                    return "M {$x},{$bottom} L {$x},{$yBody} Q {$x},{$y} ".($x + $rad).",{$y} L ".($x + $w - $rad).",{$y} Q ".($x + $w).",{$y} ".($x + $w).",{$yBody} L ".($x + $w).",{$bottom} Z";
                };
            @endphp

            <header class="flex flex-wrap items-start justify-between gap-2.5">
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <h2 id="cashflow-heading" class="text-[15.75px] font-bold">Arus Kas Bulan Ini</h2>
                        <span class="px-2 py-0.5 rounded-full text-[10px] font-semibold bg-blue-500/10 text-blue-700 dark:text-blue-300">
                            4 Metrik Mingguan
                        </span>
                    </div>
                    <p class="text-[11.5px] text-muted mt-0.5">
                        Kas riil masuk vs keluar (modal + biaya), tren laba, &amp; hutang/kasbon ({{ ucfirst($scope) }})
                    </p>
                </div>

                <div class="flex items-center gap-1 p-0.5 rounded-full border border-[var(--outline-variant)] bg-[var(--surface-high)] text-[11px] font-semibold" role="group" aria-label="Mode tampilan grafik">
                    <button type="button" data-cf-mode="all" aria-pressed="true" class="px-2.5 py-1 rounded-full cursor-pointer transition bg-[var(--surface-lowest)] text-[var(--on-surface)] shadow-xs">
                        Semua Seri
                    </button>
                    <button type="button" data-cf-mode="profit-debt" aria-pressed="false" class="px-2.5 py-1 rounded-full cursor-pointer transition text-muted">
                        Fokus Laba &amp; Hutang
                    </button>
                </div>
            </header>

            <div class="flex flex-wrap items-center justify-between gap-2 text-[11px] font-medium">
                <div class="flex flex-wrap items-center gap-x-3.5 gap-y-1">
                    <span class="inline-flex items-center gap-1.5">
                        <span class="w-2.5 h-2.5 rounded-sm bg-emerald-500" aria-hidden="true"></span> Masuk Riil
                    </span>
                    <span class="inline-flex items-center gap-1.5">
                        <span class="w-2.5 h-2.5 rounded-sm bg-rose-500" aria-hidden="true"></span> Keluar (Modal+Biaya)
                    </span>
                    <span class="inline-flex items-center gap-1.5">
                        <span class="w-3 h-0.5 rounded-full bg-blue-600 inline-block" aria-hidden="true"></span> Laba
                    </span>
                    <span class="inline-flex items-center gap-1.5">
                        <span class="w-3 h-0.5 rounded-full bg-amber-500 inline-block" aria-hidden="true"></span> Hutang/Kasbon
                    </span>
                </div>
            </div>

            <figure
                class="cf-chart-shell space-y-2.5"
                data-cf-chart
                data-cf-active-mode="all"
                data-cf-weeks='@json($cashflow)'
            >
                <!-- Interactive Week Inspector Readout -->
                <div class="rounded-xl border border-[var(--outline-variant)] px-3 py-2 flex flex-col gap-1.5" style="background-color: var(--surface-lowest);">
                    <div class="flex items-center justify-between gap-2 text-[11px]">
                        <div class="font-bold flex items-center gap-1.5">
                            <span id="cf-inspector-label">{{ $defaultWeek['label'] }}</span>
                            <span id="cf-inspector-range" class="font-normal text-muted">({{ $defaultWeek['range'] }})</span>
                        </div>
                        <span class="text-[10px] text-muted">Arahkan / ketuk minggu di grafik</span>
                    </div>
                    <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 text-[11px]">
                        <div>
                            <div class="text-muted text-[10px]">Masuk</div>
                            <div id="cf-inspector-in" class="font-mono-num font-bold text-emerald-700 dark:text-emerald-400">Rp {{ number_format($defaultWeek['income'], 0, ',', '.') }}</div>
                            <div id="cf-inspector-in-sub" class="text-[9.5px] text-muted font-mono-num">
                                @if (($defaultWeek['receivable_paid'] ?? 0) > 0)
                                    +Lunas piutang Rp {{ number_format($defaultWeek['receivable_paid'], 0, ',', '.') }}
                                @else
                                    Tunai/dompet
                                @endif
                            </div>
                        </div>
                        <div>
                            <div class="text-muted text-[10px]">Keluar</div>
                            <div id="cf-inspector-out" class="font-mono-num font-bold text-rose-700 dark:text-rose-400">Rp {{ number_format($defaultWeek['expense'], 0, ',', '.') }}</div>
                            <div id="cf-inspector-out-sub" class="text-[9.5px] text-muted font-mono-num">Modal Rp {{ number_format($defaultWeek['modal'], 0, ',', '.') }}</div>
                        </div>
                        <div>
                            <div class="text-muted text-[10px]">Laba</div>
                            <div id="cf-inspector-profit" class="font-mono-num font-bold text-blue-700 dark:text-blue-300">{{ $defaultWeek['profit'] >= 0 ? '+' : '-' }}Rp {{ number_format(abs($defaultWeek['profit']), 0, ',', '.') }}</div>
                            <div id="cf-inspector-profit-sub" class="text-[9.5px] text-muted font-mono-num">
                                @if (($defaultWeek['pending_profit'] ?? 0) > 0)
                                    Tertahan +Rp {{ number_format($defaultWeek['pending_profit'], 0, ',', '.') }}
                                @else
                                    Laba bersih lunas
                                @endif
                            </div>
                        </div>
                        <div>
                            <div class="text-muted text-[10px]">Hutang Baru</div>
                            <div id="cf-inspector-debt" class="font-mono-num font-bold text-amber-700 dark:text-amber-300">Rp {{ number_format($defaultWeek['debt'], 0, ',', '.') }}</div>
                            <div id="cf-inspector-debt-sub" class="text-[9.5px] text-muted font-mono-num">
                                @if (($defaultWeek['debt_remaining'] ?? 0) > 0)
                                    Sisa Rp {{ number_format($defaultWeek['debt_remaining'], 0, ',', '.') }}
                                @else
                                    {{ $defaultWeek['debt'] > 0 ? 'Sudah lunas' : 'Tidak ada kasbon' }}
                                @endif
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Dual-Axis SVG Combo Chart Stage -->
                <div class="cf-svg-stage">
                    <svg viewBox="0 0 640 218" class="w-full h-auto block select-none" role="img" aria-label="Grafik arus kas mingguan bulan ini">
                        <defs>
                            <linearGradient id="cfGradIn" x1="0" y1="0" x2="0" y2="1">
                                <stop offset="0%" stop-color="#10b981"/>
                                <stop offset="100%" stop-color="#059669" stop-opacity="0.82"/>
                            </linearGradient>
                            <linearGradient id="cfGradOut" x1="0" y1="0" x2="0" y2="1">
                                <stop offset="0%" stop-color="#fb7185"/>
                                <stop offset="100%" stop-color="#e11d48" stop-opacity="0.82"/>
                            </linearGradient>
                            <linearGradient id="cfGradProfitArea" x1="0" y1="0" x2="0" y2="1">
                                <stop offset="0%" stop-color="#2563eb" stop-opacity="0.22"/>
                                <stop offset="100%" stop-color="#2563eb" stop-opacity="0.0"/>
                            </linearGradient>
                        </defs>

                        <!-- Horizontal Gridlines + Left & Right Axis Labels -->
                        @foreach ([0, 0.5, 1] as $tick)
                            @php
                                $gy = round($yBottom - ($tick * $plotH), 1);
                                $leftVal = (int) round($cfBarMax * $tick);
                                $rightVal = (int) round($cfLineMin + ($cfLineSpan * $tick));
                            @endphp
                            <line x1="{{ $xStart }}" y1="{{ $gy }}" x2="{{ $xEnd }}" y2="{{ $gy }}" stroke="currentColor" stroke-opacity="0.12" stroke-dasharray="{{ $tick === 0 ? 'none' : '4 4' }}"/>
                            <text x="{{ $xStart - 6 }}" y="{{ $gy + 3 }}" text-anchor="end" font-size="9.5" fill="currentColor" fill-opacity="0.58" class="font-mono-num">{{ $fmtShortRp($leftVal) }}</text>
                            <text x="{{ $xEnd + 6 }}" y="{{ $gy + 3 }}" text-anchor="start" font-size="9.5" fill="#2563eb" fill-opacity="0.78" class="font-mono-num">{{ $fmtShortRp($rightVal) }}</text>
                        @endforeach

                        <!-- Vertical Week Separators & Bar Pairs -->
                        <g class="cf-bars-layer">
                            @foreach ($cashflow as $idx => $wk)
                                @php
                                    $cx = $xStart + ($idx + 0.5) * $colW;
                                    $inH = $wk['income'] > 0 ? max(6, ($wk['income'] / $cfBarMax) * $plotH) : 0;
                                    $exH = $wk['expense'] > 0 ? max(6, ($wk['expense'] / $cfBarMax) * $plotH) : 0;
                                    $inPath = $inH > 0 ? $roundedTopBarPath($cx - 23, $yBottom - $inH, 20, $yBottom) : '';
                                    $exPath = $exH > 0 ? $roundedTopBarPath($cx + 3, $yBottom - $exH, 20, $yBottom) : '';
                                @endphp
                                @if ($inPath !== '')
                                    <path d="{{ $inPath }}" fill="url(#cfGradIn)"/>
                                @else
                                    <rect x="{{ $cx - 23 }}" y="{{ $yBottom - 3 }}" width="20" height="3" rx="1.5" fill="#10b981" fill-opacity="0.22"/>
                                @endif
                                @if ($exPath !== '')
                                    <path d="{{ $exPath }}" fill="url(#cfGradOut)"/>
                                @else
                                    <rect x="{{ $cx + 3 }}" y="{{ $yBottom - 3 }}" width="20" height="3" rx="1.5" fill="#f43f5e" fill-opacity="0.22"/>
                                @endif
                            @endforeach
                        </g>

                        <!-- Laba Area & Trend Curve + Hutang Trend Curve -->
                        <path d="{{ $profitAreaPath }}" fill="url(#cfGradProfitArea)"/>
                        <path d="{{ $debtCurvePath }}" fill="none" stroke="#f59e0b" stroke-width="2.25" stroke-dasharray="5 4" stroke-linecap="round"/>
                        <path d="{{ $profitCurvePath }}" fill="none" stroke="#2563eb" stroke-width="2.75" stroke-linecap="round"/>

                        <!-- Data Nodes & X-Axis Labels -->
                        @foreach ($cashflow as $idx => $wk)
                            @php
                                [$px, $py] = $profitPts[$idx];
                                [$dx, $dy] = $debtPts[$idx];
                            @endphp
                            <circle cx="{{ $dx }}" cy="{{ $dy }}" r="4.5" fill="#f59e0b" stroke="#ffffff" stroke-width="1.75"/>
                            <circle cx="{{ $px }}" cy="{{ $py }}" r="5" fill="#2563eb" stroke="#ffffff" stroke-width="2"/>
                            <text x="{{ $px }}" y="206" text-anchor="middle" font-size="11" font-weight="600" fill="currentColor" fill-opacity="0.72">{{ $wk['label'] }}</text>
                        @endforeach
                    </svg>

                    <!-- Accessible Interactive Column Hit Targets -->
                    <div class="cf-week-overlay" role="group" aria-label="Pilih minggu pada grafik">
                        @foreach ($cashflow as $idx => $wk)
                            <button
                                type="button"
                                class="cf-week-hit"
                                data-cf-week="{{ $idx }}"
                                aria-pressed="{{ $idx === $defaultWeekIdx ? 'true' : 'false' }}"
                                aria-label="Lihat detail {{ $wk['label'] }} ({{ $wk['range'] }})"
                            ></button>
                        @endforeach
                    </div>
                </div>

                <!-- Monthly 4-Metric Summary Strip -->
                <figcaption class="grid grid-cols-2 sm:grid-cols-4 gap-2 pt-1">
                    <div class="rounded-xl px-2.5 py-2 border border-emerald-500/20 bg-emerald-500/5 flex items-center justify-between gap-2">
                        <div class="min-w-0">
                            <div class="text-[10px] text-muted">Masuk Bulan Ini</div>
                            <div class="font-mono-num text-xs font-bold text-emerald-700 dark:text-emerald-400">Rp {{ number_format($cashflowInTotal, 0, ',', '.') }}</div>
                        </div>
                        <button type="button" command="show-modal" commandfor="cf-detail-dialog-income" aria-label="Lihat rincian Masuk Bulan Ini" class="w-6 h-6 rounded-full shrink-0 inline-flex items-center justify-center text-[11px] font-bold border border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 hover:bg-emerald-500/20 transition cursor-pointer">i</button>
                    </div>
                    <div class="rounded-xl px-2.5 py-2 border border-rose-500/20 bg-rose-500/5 flex items-center justify-between gap-2">
                        <div class="min-w-0">
                            <div class="text-[10px] text-muted">Keluar Bulan Ini</div>
                            <div class="font-mono-num text-xs font-bold text-rose-700 dark:text-rose-400">Rp {{ number_format($cashflowOutTotal, 0, ',', '.') }}</div>
                        </div>
                        <button type="button" command="show-modal" commandfor="cf-detail-dialog-expense" aria-label="Lihat rincian Keluar Bulan Ini" class="w-6 h-6 rounded-full shrink-0 inline-flex items-center justify-center text-[11px] font-bold border border-rose-500/30 bg-rose-500/10 text-rose-700 dark:text-rose-300 hover:bg-rose-500/20 transition cursor-pointer">i</button>
                    </div>
                    <div class="rounded-xl px-2.5 py-2 border border-blue-500/20 bg-blue-500/5 flex items-center justify-between gap-2">
                        <div class="min-w-0">
                            <div class="text-[10px] text-muted">{{ $scope === 'pribadi' ? 'Selisih Kas' : 'Laba Bulan Ini' }}</div>
                            <div class="font-mono-num text-xs font-bold text-blue-700 dark:text-blue-300">
                                {{ $cashflowProfitTotal >= 0 ? '+' : '-' }}Rp {{ number_format(abs($cashflowProfitTotal), 0, ',', '.') }}
                            </div>
                        </div>
                        <button type="button" command="show-modal" commandfor="cf-detail-dialog-profit" aria-label="Lihat rincian {{ $scope === 'pribadi' ? 'Selisih Kas' : 'Laba Bulan Ini' }}" class="w-6 h-6 rounded-full shrink-0 inline-flex items-center justify-center text-[11px] font-bold border border-blue-500/30 bg-blue-500/10 text-blue-700 dark:text-blue-300 hover:bg-blue-500/20 transition cursor-pointer">i</button>
                    </div>
                    <div class="rounded-xl px-2.5 py-2 border border-amber-500/20 bg-amber-500/5 flex items-center justify-between gap-2">
                        <div class="min-w-0">
                            <div class="text-[10px] text-muted">Hutang Bulan Ini</div>
                            <div class="font-mono-num text-xs font-bold text-amber-700 dark:text-amber-300">Rp {{ number_format($cashflowDebtTotal, 0, ',', '.') }}</div>
                        </div>
                        <button type="button" command="show-modal" commandfor="cf-detail-dialog-debt" aria-label="Lihat rincian Hutang Bulan Ini" class="w-6 h-6 rounded-full shrink-0 inline-flex items-center justify-center text-[11px] font-bold border border-amber-500/30 bg-amber-500/10 text-amber-700 dark:text-amber-300 hover:bg-amber-500/20 transition cursor-pointer">i</button>
                    </div>
                </figcaption>
            </figure>
        </section>

        <section id="dompet-saya" class="m3-tonal-card lg:col-span-5 space-y-3.5" aria-labelledby="wallets-heading">
            <header class="flex items-center justify-between gap-2">
                <div>
                    <h2 id="wallets-heading" class="text-[15.75px] font-bold">Dompet Bersama</h2>
                    <p class="text-[11.5px] text-muted">{{ $wallets->count() }} dompet aktif &amp; proporsi saldo</p>
                </div>
                <a href="{{ route('wallets.index') }}" class="text-xs font-semibold hover:underline no-underline" style="color: var(--primary);">Kelola &amp; Opname →</a>
            </header>

            <div class="space-y-2.5">
                @forelse ($wallets as $w)
                    @php
                        $lastTxTime = $w->transactions->first()?->transacted_at?->diffForHumans() ?? 'Belum ada mutasi';
                        $sharePct = $w->balance > 0 ? max(3, min(100, (int) round(($w->balance / $totalWalletPositive) * 100))) : 0;
                    @endphp
                    <div class="rounded-2xl p-3 border border-[var(--outline-variant)] space-y-2" style="background-color: var(--surface-lowest);">
                        <div class="flex items-center justify-between gap-3">
                            <div class="min-w-0">
                                <div class="flex items-center gap-1.5">
                                    <span class="font-semibold text-[13px] truncate">{{ $w->name }}</span>
                                    @if ($w->is_server_balance)
                                        <span class="px-1.5 py-0.5 rounded-full text-[9.5px] font-bold bg-sky-500/15 text-sky-700 dark:text-sky-300">Server</span>
                                    @endif
                                </div>
                                <div class="text-[11px] text-muted truncate">{{ $w->typeLabel() }} · {{ $lastTxTime }}</div>
                            </div>
                            <div class="font-mono-num font-bold text-[13px] whitespace-nowrap">
                                Rp {{ number_format($w->balance, 0, ',', '.') }}
                            </div>
                        </div>
                        <div class="dash-wallet-track" aria-hidden="true">
                            <div class="dash-wallet-fill" style="inline-size: {{ $sharePct }}%"></div>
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

    <!-- Actionable Konter Operations: Kasbon & Titipan (6) + Pengingat Pesanan Aktif (6) -->
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
        <section id="kasbon-ringkas" class="m3-tonal-card m3-card-amber lg:col-span-6 space-y-3.5 flex flex-col justify-between" aria-labelledby="debts-heading">
            <div class="space-y-3.5">
                <header class="flex items-start justify-between gap-3">
                    <div>
                        <h2 id="debts-heading" class="text-[15.75px] font-bold">Kasbon &amp; Titipan Aktif</h2>
                        <p class="text-[11.5px] text-muted">
                            Piutang belum lunas ({{ $summary['open_receivable_count'] }}):
                            <strong class="font-mono-num text-amber-800 dark:text-amber-200">Rp {{ number_format($summary['open_receivable'], 0, ',', '.') }}</strong>
                            @if ($summary['open_payable'] > 0)
                                · Titipan/hutang kita ({{ $summary['open_payable_count'] }}):
                                <strong class="font-mono-num">Rp {{ number_format($summary['open_payable'], 0, ',', '.') }}</strong>
                            @endif
                        </p>
                    </div>
                    <a href="{{ route('debts.index') }}" class="text-xs font-semibold hover:underline no-underline shrink-0" style="color: var(--primary);">Kelola →</a>
                </header>

                <div class="space-y-2">
                    @forelse ($openDebts as $d)
                        @php
                            $isPayable = $d->type === 'payable';
                        @endphp
                        <div class="rounded-xl px-3 py-2.5 border border-[var(--outline-variant)] flex items-center justify-between gap-3 text-xs" style="background-color: var(--surface-lowest);">
                            <div class="min-w-0">
                                <div class="flex items-center gap-1.5">
                                    <span class="font-semibold truncate">{{ $d->debtor_name }}</span>
                                    <span class="px-1.5 py-0.5 rounded-full text-[9.5px] font-bold {{ $isPayable ? 'bg-rose-500/15 text-rose-700 dark:text-rose-300' : 'bg-amber-500/15 text-amber-800 dark:text-amber-300' }}">
                                        {{ $isPayable ? 'Titipan / Hutang' : 'Piutang' }}
                                    </span>
                                </div>
                                @if ($d->notes)
                                    <div class="text-[11px] text-muted truncate mt-0.5">{{ $d->notes }}</div>
                                @endif
                            </div>
                            <div class="font-mono-num font-bold whitespace-nowrap {{ $isPayable ? 'text-rose-700 dark:text-rose-400' : 'text-amber-800 dark:text-amber-300' }}">
                                Rp {{ number_format($d->remaining_amount, 0, ',', '.') }}
                            </div>
                        </div>
                    @empty
                        <div class="rounded-xl p-4 border border-[var(--outline-variant)] text-xs text-muted text-center" style="background-color: var(--surface-lowest);">
                            Semua kasbon pelanggan dan uang titipan sudah lunas.
                        </div>
                    @endforelse
                </div>
            </div>

            <footer class="pt-1 flex flex-wrap items-center justify-between gap-2 text-[11px] text-muted">
                <span>Ketik <code class="font-mono-num font-semibold">kasbon</code> atau <code class="font-mono-num font-semibold">nama lunas</code> di WA</span>
                <a href="{{ route('debts.index') }}" class="font-semibold hover:underline no-underline" style="color: var(--primary);">Lihat semua buku hutang →</a>
            </footer>
        </section>

        <section id="pengingat-pesanan" class="m3-tonal-card m3-card-cyan lg:col-span-6 space-y-3.5 flex flex-col justify-between" aria-labelledby="reminders-heading">
            <div class="space-y-3.5">
                <header class="flex items-start justify-between gap-3">
                    <div>
                        <h2 id="reminders-heading" class="text-[15.75px] font-bold">Pengingat Pesanan Aktif</h2>
                        <p class="text-[11.5px] text-muted">Notifikasi WA otomatis berulang setiap 1 jam sampai ditandai selesai</p>
                    </div>
                    <span class="px-2.5 py-0.5 rounded-full text-[10.5px] font-bold {{ $activeReminders->isNotEmpty() ? 'bg-blue-500/15 text-blue-700 dark:text-blue-300' : 'bg-slate-500/15 text-muted' }}">
                        {{ $activeReminders->count() }} Antre
                    </span>
                </header>

                <div class="space-y-2">
                    @forelse ($activeReminders as $rem)
                        @php
                            $remTime = \Carbon\CarbonImmutable::parse($rem->scheduled_at)
                                ->setTimezone('Asia/Jakarta')
                                ->translatedFormat('d M, H:i');
                        @endphp
                        <div class="rounded-xl px-3 py-2.5 border border-[var(--outline-variant)] flex items-center justify-between gap-3 text-xs" style="background-color: var(--surface-lowest);">
                            <div class="min-w-0">
                                <div class="font-semibold truncate">{{ $rem->customer_name }}</div>
                                <div class="text-[11px] text-muted truncate">{{ $rem->description }}</div>
                            </div>
                            <div class="text-end shrink-0">
                                <div class="font-mono-num font-semibold text-[11px] text-blue-700 dark:text-blue-300">{{ $remTime }} WIB</div>
                                <div class="text-[10.5px] text-muted">Notif {{ $rem->reminder_count }}x</div>
                            </div>
                        </div>
                    @empty
                        <div class="rounded-xl p-4 border border-[var(--outline-variant)] text-xs text-muted text-center" style="background-color: var(--surface-lowest);">
                            Tidak ada pesanan tertunda saat ini.
                        </div>
                    @endforelse
                </div>
            </div>

            <footer class="pt-1 flex flex-wrap items-center justify-between gap-2 text-[11px] text-muted">
                <span>Format WA: <code class="font-mono-num font-semibold">pesanan, Nama, Item, Jam</code></span>
                <a href="{{ route('products.index') }}" class="font-semibold hover:underline no-underline" style="color: var(--primary);">Daftar harga produk →</a>
            </footer>
        </section>
    </div>

    <!-- Bottom Analytics & WA Audit: Budgets (6) + Recent WA Messages (6) -->
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
        <section id="anggaran-kategori" class="m3-tonal-card lg:col-span-6 space-y-4" aria-labelledby="budget-heading">
            <header class="flex items-start justify-between gap-2">
                <div>
                    <h2 id="budget-heading" class="text-[15.75px] font-bold">Batas Anggaran Bulan Ini</h2>
                    <p class="text-[11.5px] text-muted">Monitoring pengeluaran kategori ruang {{ ucfirst($scope) }}</p>
                </div>
                <a href="{{ route('categories.index') }}" class="text-xs font-semibold hover:underline no-underline shrink-0" style="color: var(--primary);">Atur →</a>
            </header>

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
            <header class="flex items-start justify-between gap-3">
                <div>
                    <h2 id="wa-heading" class="text-[15.75px] font-bold">Aktivitas Bot WhatsApp Terbaru</h2>
                    <p class="text-[11.5px] text-muted">Log pencatatan pesan masuk terakhir</p>
                </div>
                <a href="{{ route('whatsapp.index') }}" class="text-xs font-semibold hover:underline no-underline shrink-0" style="color: var(--primary);">Panel WA →</a>
            </header>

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
                                {{ $isFailed ? 'Gagal Parse' : ($log->status === 'chat' ? 'Chat AI' : 'Tercatat') }}
                            </span>
                        </div>
                        <div class="font-semibold text-[13px] truncate">"{{ $log->raw_message }}"</div>
                        @if ($isFailed)
                            <div class="text-rose-700 dark:text-rose-400 truncate">⚠ {{ $log->error_message }}</div>
                        @elseif ($log->transaction)
                            <div class="text-muted truncate">
                                → {{ $log->transaction->category?->name ?? ucfirst($log->transaction->type) }}
                                · <span class="font-mono-num">Rp {{ number_format($log->transaction->amount, 0, ',', '.') }}</span>
                                @if ($log->transaction->type === 'sale')
                                    (Laba: <strong class="font-mono-num text-blue-700 dark:text-blue-300">+Rp {{ number_format($log->transaction->profitAmount(), 0, ',', '.') }}</strong>)
                                @endif
                            </div>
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
            <form method="GET" action="{{ route('transactions.index') }}" class="flex gap-2">
                <label for="quick-search-input" class="visually-hidden">Kata kunci transaksi</label>
                <input id="quick-search-input" name="q" type="search" autofocus placeholder="Ketik nama produk, dompet, atau chat WA..." class="w-full min-h-10 px-4 py-2 rounded-full text-sm border border-[var(--outline-variant)]" style="background-color: var(--surface-low);">
                <button type="submit" class="m3-btn-primary shrink-0">Cari</button>
            </form>
            <div id="quick-search-results" class="space-y-2 max-h-72 overflow-y-auto"></div>
        </div>
    </dialog>

    @php
        $cfDialogs = [
            [
                'id' => 'cf-detail-dialog-income',
                'title' => 'Rincian Uang Masuk Bulan Ini',
                'subtitle' => 'Total kas riil masuk: Rp '.number_format($cashflowInTotal, 0, ',', '.').' · '.count($cashflowBreakdowns['income'] ?? []).' catatan',
                'items' => $cashflowBreakdowns['income'] ?? [],
                'empty' => 'Belum ada uang masuk tercatat bulan ini.',
                'link' => route('transactions.index', ['scope' => $scope !== 'all' ? $scope : null]),
                'linkLabel' => 'Buka Riwayat Transaksi →',
            ],
            [
                'id' => 'cf-detail-dialog-expense',
                'title' => 'Rincian Uang Keluar Bulan Ini',
                'subtitle' => 'Total modal terjual + biaya: Rp '.number_format($cashflowOutTotal, 0, ',', '.').' · '.count($cashflowBreakdowns['expense'] ?? []).' catatan',
                'items' => $cashflowBreakdowns['expense'] ?? [],
                'empty' => 'Belum ada pengeluaran maupun modal keluar bulan ini.',
                'link' => route('transactions.index', ['scope' => $scope !== 'all' ? $scope : null]),
                'linkLabel' => 'Buka Riwayat Transaksi →',
            ],
            [
                'id' => 'cf-detail-dialog-profit',
                'title' => $scope === 'pribadi' ? 'Rincian Selisih Kas Bulan Ini' : 'Rincian Laba Bulan Ini',
                'subtitle' => 'Total: '.($cashflowProfitTotal >= 0 ? '+' : '-').'Rp '.number_format(abs($cashflowProfitTotal), 0, ',', '.').' · '.count($cashflowBreakdowns['profit'] ?? []).' catatan'.($cashflowPendingProfitTotal > 0 ? ' (+Rp '.number_format($cashflowPendingProfitTotal, 0, ',', '.').' masih di piutang)' : ''),
                'items' => $cashflowBreakdowns['profit'] ?? [],
                'empty' => 'Belum ada rincian laba bulan ini.',
                'link' => route('transactions.index', ['scope' => $scope !== 'all' ? $scope : null, 'type' => $scope === 'pribadi' ? null : 'sale']),
                'linkLabel' => 'Periksa Rincian Penjualan →',
            ],
            [
                'id' => 'cf-detail-dialog-debt',
                'title' => 'Rincian Hutang / Kasbon Bulan Ini',
                'subtitle' => 'Total kasbon baru: Rp '.number_format($cashflowDebtTotal, 0, ',', '.').' · Sisa belum lunas: Rp '.number_format($cashflowDebtRemainingTotal, 0, ',', '.'),
                'items' => $cashflowBreakdowns['debt'] ?? [],
                'empty' => 'Belum ada kasbon atau pinjaman pelanggan bulan ini.',
                'link' => route('debts.index'),
                'linkLabel' => 'Buka Hutang & Piutang →',
            ],
        ];

        if ($scope === 'konter') {
            $cfDialogs[] = [
                'id' => 'kpi-dialog-konter-profit',
                'title' => 'Rincian Laba Bersih Konter ('.$periodLabel.')',
                'subtitle' => 'Total laba bersih: '.($summary['konter_net_profit'] >= 0 ? '+' : '-').'Rp '.number_format(abs($summary['konter_net_profit']), 0, ',', '.').' · '.count($cashflowBreakdowns['konter_period_profit'] ?? []).' catatan'.(($summary['sale_pending_debt_profit'] ?? 0) > 0 ? ' (+Rp '.number_format($summary['sale_pending_debt_profit'], 0, ',', '.').' masih di piutang)' : ''),
                'items' => $cashflowBreakdowns['konter_period_profit'] ?? [],
                'empty' => 'Belum ada rincian laba bersih konter pada periode '.$periodLabel.'.',
                'link' => route('transactions.index', ['scope' => 'konter', 'type' => 'sale']),
                'linkLabel' => 'Buka Riwayat Penjualan Konter →',
            ];
        }
    @endphp

    @foreach ($cfDialogs as $dlg)
        <dialog id="{{ $dlg['id'] }}" closedby="any" class="app-dialog" aria-labelledby="{{ $dlg['id'] }}-title">
            <div class="p-5 sm:p-6 space-y-4">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <h1 id="{{ $dlg['id'] }}-title" class="text-base font-bold">{{ $dlg['title'] }}</h1>
                        <p class="text-xs text-muted mt-0.5 font-mono-num">{{ $dlg['subtitle'] }}</p>
                    </div>
                    <form method="dialog">
                        <button type="submit" aria-label="Tutup rincian" class="m3-icon-btn border border-[var(--outline-variant)]">✕</button>
                    </form>
                </div>

                <div class="space-y-2 max-h-96 overflow-y-auto pr-0.5">
                    @forelse ($dlg['items'] as $row)
                        @php
                            $badgeClasses = match ($row['tone'] ?? 'blue') {
                                'emerald' => 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-300',
                                'amber' => 'bg-amber-500/15 text-amber-800 dark:text-amber-300',
                                'rose' => 'bg-rose-500/15 text-rose-700 dark:text-rose-300',
                                default => 'bg-blue-500/15 text-blue-700 dark:text-blue-300',
                            };
                            $amtVal = (int) ($row['amount'] ?? 0);
                            $amtColor = ! empty($row['signed'])
                                ? ($amtVal >= 0 ? 'text-blue-700 dark:text-blue-300' : 'text-rose-700 dark:text-rose-400')
                                : match ($row['tone'] ?? 'blue') {
                                    'emerald' => 'text-emerald-700 dark:text-emerald-400',
                                    'rose' => 'text-rose-700 dark:text-rose-400',
                                    'amber' => 'text-amber-700 dark:text-amber-300',
                                    default => 'text-blue-700 dark:text-blue-300',
                                };
                            $amtFormatted = ! empty($row['signed'])
                                ? ($amtVal >= 0 ? '+' : '-').'Rp '.number_format(abs($amtVal), 0, ',', '.')
                                : 'Rp '.number_format($amtVal, 0, ',', '.');
                        @endphp
                        <div class="m3-row-card flex items-start justify-between gap-3">
                            <div class="min-w-0 space-y-1">
                                <div class="text-xs font-bold leading-snug">{{ $row['title'] }}</div>
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-semibold {{ $badgeClasses }}">{{ $row['badge'] }}</span>
                                    <span class="text-[10.5px] text-muted font-mono-num">{{ $row['meta'] }}</span>
                                </div>
                            </div>
                            <div class="font-mono-num text-xs font-bold whitespace-nowrap shrink-0 {{ $amtColor }}">
                                {{ $amtFormatted }}
                            </div>
                        </div>
                    @empty
                        <div class="m3-row-card text-center py-6 text-xs text-muted">
                            {{ $dlg['empty'] }}
                        </div>
                    @endforelse
                </div>

                <div class="flex items-center justify-between gap-2 pt-1">
                    <a href="{{ $dlg['link'] }}" class="text-xs font-semibold no-underline hover:underline" style="color: var(--primary);">{{ $dlg['linkLabel'] }}</a>
                    <form method="dialog">
                        <button type="submit" class="m3-btn-primary">Tutup</button>
                    </form>
                </div>
            </div>
        </dialog>
    @endforeach
@endsection
