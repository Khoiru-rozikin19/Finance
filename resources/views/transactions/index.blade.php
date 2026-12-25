@extends('layouts.app')

@section('title', 'Riwayat Transaksi | FinBot Ledger')

@section('content')
<div class="max-w-7xl mx-auto space-y-6">
    <section class="m3-hero-card flex flex-col sm:flex-row sm:items-end justify-between gap-4" aria-labelledby="tx-page-title">
        <div class="space-y-1.5">
            <span class="m3-eyebrow-pill">BUKU KAS &amp; PENJUALAN KONTER</span>
            <h1 id="tx-page-title" class="text-[22px] sm:text-2xl font-bold tracking-tight">Riwayat &amp; Input Transaksi</h1>
            <p class="text-[12.5px] text-muted">Catat transaksi baru, filter data, edit/hapus dengan penyesuaian saldo otomatis, atau ekspor CSV.</p>
        </div>

        <div class="flex flex-wrap gap-2">
            <a href="{{ route('transactions.export', request()->query()) }}" class="m3-btn-tonal no-underline">
                <span>Export CSV</span>
            </a>
            <button type="button" command="show-modal" commandfor="tx-create-dialog" class="m3-btn-primary">
                <span>+ Catat Transaksi</span>
            </button>
        </div>
    </section>

    @if (session('status_tx'))
        <div role="status" class="rounded-2xl p-3.5 text-xs font-medium bg-emerald-500/15 text-emerald-800 dark:text-emerald-200 border border-emerald-500/30">
            {{ session('status_tx') }}
        </div>
    @endif

    @if ($errors->any())
        <div role="alert" class="rounded-2xl p-3.5 text-xs bg-rose-500/10 text-rose-800 dark:text-rose-200 border border-rose-500/30 space-y-1">
            @foreach ($errors->all() as $error)
                <div>{{ $error }}</div>
            @endforeach
        </div>
    @endif

    <!-- Filtered Summary Strip -->
    @php
        $scopeFilter = $filters['scope'] ?? 'all';
    @endphp
    <div class="tx-summary-grid {{ $scopeFilter !== 'pribadi' ? 'tx-summary-grid--split' : '' }}">
        <article class="m3-metric-card m3-card-violet">
            <span class="text-xs font-medium text-muted">Jumlah Data</span>
            <div class="font-mono-num text-lg font-bold">{{ $summary['count'] }} Transaksi</div>
        </article>
        @if ($scopeFilter === 'pribadi')
            <article class="m3-metric-card m3-card-emerald">
                <span class="text-xs font-medium text-muted">Uang Masuk</span>
                <div class="font-mono-num text-lg font-bold text-emerald-700 dark:text-emerald-400">Rp {{ number_format($summary['in'], 0, ',', '.') }}</div>
            </article>
        @else
            <article class="m3-metric-card tx-metric-card--split max-lg:order-first m3-card-emerald">
                <span class="text-xs font-medium text-muted">Arus Keuangan</span>
                <div class="grid grid-cols-2 divide-x divide-emerald-500/25 gap-2.5 items-center">
                    <div class="min-w-0">
                        <div class="text-[11px] font-medium text-muted">Masuk / Omzet</div>
                        <div class="font-mono-num text-[15px] sm:text-base xl:text-lg font-bold text-emerald-700 dark:text-emerald-400 whitespace-nowrap">
                            Rp {{ number_format($summary['in'], 0, ',', '.') }}
                        </div>
                    </div>
                    <div class="min-w-0 ps-2.5">
                        <div class="text-[11px] font-medium text-muted">Modal Keluar</div>
                        <div class="font-mono-num text-[15px] sm:text-base xl:text-lg font-bold text-rose-700 dark:text-rose-400 whitespace-nowrap">
                            Rp {{ number_format($summary['modal'], 0, ',', '.') }}
                        </div>
                    </div>
                </div>
            </article>
        @endif
        <article class="m3-metric-card m3-card-rose">
            <span class="text-xs font-medium text-muted">Pengeluaran</span>
            <div class="font-mono-num text-lg font-bold text-rose-700 dark:text-rose-400">Rp {{ number_format($summary['out'], 0, ',', '.') }}</div>
        </article>
        <article class="m3-metric-card {{ $scopeFilter !== 'pribadi' ? 'max-lg:col-span-2' : '' }} m3-card-blue">
            <span class="text-xs font-medium text-muted">Laba Kotor Lunas</span>
            <div>
                <div class="font-mono-num text-lg font-bold text-blue-700 dark:text-blue-300">+Rp {{ number_format($summary['profit'], 0, ',', '.') }}</div>
                @if (($summary['pending_profit'] ?? 0) > 0)
                    <div class="text-[11px] text-muted font-mono-num mt-0.5">+Rp {{ number_format($summary['pending_profit'], 0, ',', '.') }} masih piutang</div>
                @endif
            </div>
        </article>
    </div>

    <!-- Multi-Field Filter Form (<search> landmark per Modern Web Guidance) -->
    <search class="m3-tonal-card m3-card-cyan">
        <form method="GET" action="{{ route('transactions.index') }}" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-2.5 items-end">
            <div>
                <label for="f-scope" class="block text-[11px] font-semibold text-muted mb-1">Ruang</label>
                <select id="f-scope" name="scope" class="m3-input min-h-9 py-1.5 text-xs">
                    <option value="all" {{ $filters['scope'] === 'all' ? 'selected' : '' }}>Semua Ruang</option>
                    <option value="konter" {{ $filters['scope'] === 'konter' ? 'selected' : '' }}>Konter Pulsa</option>
                    <option value="pribadi" {{ $filters['scope'] === 'pribadi' ? 'selected' : '' }}>Pribadi</option>
                </select>
            </div>

            <div>
                <label for="f-type" class="block text-[11px] font-semibold text-muted mb-1">Jenis</label>
                <select id="f-type" name="type" class="m3-input min-h-9 py-1.5 text-xs">
                    <option value="all" {{ $filters['type'] === 'all' ? 'selected' : '' }}>Semua Jenis</option>
                    <option value="sale" {{ $filters['type'] === 'sale' ? 'selected' : '' }}>Penjualan Konter</option>
                    <option value="expense" {{ $filters['type'] === 'expense' ? 'selected' : '' }}>Pengeluaran</option>
                    <option value="income" {{ $filters['type'] === 'income' ? 'selected' : '' }}>Pemasukan / Jasa</option>
                    <option value="transfer" {{ $filters['type'] === 'transfer' ? 'selected' : '' }}>Kulak / Transfer</option>
                    <option value="debt_payment" {{ $filters['type'] === 'debt_payment' ? 'selected' : '' }}>Pelunasan Hutang/Piutang</option>
                    <option value="adjustment" {{ $filters['type'] === 'adjustment' ? 'selected' : '' }}>Penyesuaian Saldo</option>
                </select>
            </div>

            <div>
                <label for="f-wallet" class="block text-[11px] font-semibold text-muted mb-1">Dompet</label>
                <select id="f-wallet" name="wallet_id" class="m3-input min-h-9 py-1.5 text-xs">
                    <option value="">Semua Dompet</option>
                    @foreach ($wallets as $w)
                        <option value="{{ $w->id }}" {{ (string) $w->id === $filters['wallet_id'] ? 'selected' : '' }}>{{ $w->name }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label for="f-month" class="block text-[11px] font-semibold text-muted mb-1">Bulan</label>
                <input id="f-month" name="month" type="month" value="{{ $filters['month'] }}" class="m3-input min-h-9 py-1.5 text-xs font-mono-num">
            </div>

            <div>
                <label for="f-q" class="block text-[11px] font-semibold text-muted mb-1">Kata Kunci</label>
                <input id="f-q" name="q" type="search" value="{{ $filters['q'] }}" placeholder="Cari nama / chat WA..." class="m3-input min-h-9 py-1.5 text-xs">
            </div>

            <div class="flex gap-2">
                <button type="submit" class="m3-btn-primary min-h-9 px-4 text-xs flex-1 justify-center">Filter</button>
                <a href="{{ route('transactions.index') }}" class="m3-chip min-h-9 inline-flex items-center no-underline">Reset</a>
            </div>
        </form>
    </search>

    <!-- Full Transactions Table -->
    <div tabindex="0" role="region" aria-label="Tabel seluruh transaksi" class="table-wrapper">
        <table class="tx-table">
            <caption class="visually-hidden">Daftar transaksi keuangan dan penjualan konter pulsa</caption>
            <thead>
                <tr>
                    <th scope="col">Keterangan</th>
                    <th scope="col">Ruang &amp; Kategori</th>
                    <th scope="col">Dompet</th>
                    <th scope="col">Nominal &amp; Laba</th>
                    <th scope="col">Aksi</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($transactions as $tx)
                    @php
                        $sign = in_array($tx->type, ['adjustment', 'debt_payment'], true)
                            ? (((int) ($tx->balance_delta ?? 0) >= 0) ? '+' : '-')
                            : (in_array($tx->type, ['income', 'sale'], true) ? '+' : ($tx->type === 'expense' ? '-' : ''));
                        $amtColor = match ($tx->type) {
                            'income', 'sale' => 'text-emerald-700 dark:text-emerald-400',
                            'transfer' => 'text-blue-700 dark:text-blue-400',
                            'adjustment' => 'text-sky-700 dark:text-sky-300',
                            'debt_payment' => ((int) ($tx->balance_delta ?? 0) >= 0)
                                ? 'text-emerald-700 dark:text-emerald-400'
                                : 'text-rose-700 dark:text-rose-400',
                            default => 'text-rose-700 dark:text-rose-400',
                        };
                        $typeBadgeLabel = match ($tx->type) {
                            'adjustment' => 'Penyesuaian Saldo',
                            'debt_payment' => ((int) ($tx->balance_delta ?? 0) >= 0) ? 'Pelunasan Piutang' : 'Bayar Hutang/Titipan',
                            default => $tx->category?->name ?? 'Tanpa Kategori',
                        };
                        $typeBadgeClass = match ($tx->type) {
                            'adjustment' => 'bg-sky-500/15 text-sky-700 dark:text-sky-300',
                            'debt_payment' => 'bg-amber-500/15 text-amber-800 dark:text-amber-300',
                            default => 'bg-blue-500/10 text-blue-700 dark:text-blue-300',
                        };
                        $walletDisplay = $tx->payments->isNotEmpty()
                            ? $tx->payments->map(fn ($p) => ($p->wallet?->name ?? '-').' Rp '.number_format($p->amount, 0, ',', '.'))->implode(' + ')
                            : ($tx->wallet?->name ?? ($tx->debtPayments->isNotEmpty()
                                ? ($tx->debt_amount > 0 ? 'Potong Titipan + Piutang' : 'Bayar dari Titipan')
                                : ($tx->debt_amount > 0 ? 'Full Hutang' : '-')));
                        if ($tx->payments->isNotEmpty() && $tx->debtPayments->isNotEmpty()) {
                            $walletDisplay .= ' + Potong Titipan Rp '.number_format((int) $tx->debtPayments->sum('amount'), 0, ',', '.');
                        }
                        if ($tx->type === 'transfer' && $tx->targetWallet) {
                            $walletDisplay .= ' → '.$tx->targetWallet->name;
                        }
                    @endphp
                    <tr>
                        <th scope="row">
                            <div class="font-semibold text-[13px]">{{ $tx->title }}</div>
                            <div class="font-mono-num text-[11px] text-muted mt-0.5">
                                {{ $tx->transacted_at->format('d M Y, H:i') }} · {{ $tx->sourceLabel() }}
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
                                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-semibold {{ $typeBadgeClass }}">
                                    {{ $typeBadgeLabel }}
                                </span>
                            </div>
                        </td>
                        <td class="text-xs font-medium">
                            <div>{{ $walletDisplay }}</div>
                            @if ($tx->type === 'sale' && $tx->targetWallet)
                                <div class="text-[10.5px] text-muted">Modal: {{ $tx->targetWallet->name }}</div>
                            @endif
                            @if ($tx->debt_amount > 0 && $tx->debt)
                                <div class="text-[10.5px] font-semibold text-amber-700 dark:text-amber-300">
                                    Hutang {{ $tx->debt->debtor_name }}: Rp {{ number_format($tx->debt_amount, 0, ',', '.') }}
                                    @if ($tx->debt->isPaid()) (Lunas) @endif
                                </div>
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
                        <td>
                            <div class="flex items-center gap-1.5">
                                @if (! in_array($tx->type, ['adjustment', 'debt_payment'], true))
                                    <button
                                        type="button"
                                        data-edit-tx
                                        data-action="{{ route('transactions.update', $tx) }}"
                                        data-type="{{ $tx->type }}"
                                        data-scope="{{ $tx->scope }}"
                                        data-title="{{ $tx->title }}"
                                        data-wallet="{{ $tx->wallet_id }}"
                                        data-target="{{ $tx->target_wallet_id ?? '' }}"
                                        data-category="{{ $tx->category_id ?? '' }}"
                                        data-amount="{{ $tx->amount }}"
                                        data-cost="{{ $tx->cost_amount }}"
                                        data-date="{{ $tx->transacted_at->format('Y-m-d\TH:i') }}"
                                        data-notes="{{ $tx->notes ?? '' }}"
                                        class="m3-chip min-h-8 px-3 text-[11px]"
                                    >Edit</button>
                                @endif
                                <form method="POST" action="{{ route('transactions.destroy', $tx) }}">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="m3-chip min-h-8 px-2.5 text-[11px] text-rose-700 dark:text-rose-400 border-rose-500/30" onclick="return confirm('Hapus catatan ini? Saldo dompet akan otomatis dikembalikan.')">Hapus</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="text-center py-8 text-xs text-muted">
                            Belum ada transaksi sesuai filter ini.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($transactions->hasPages())
        <div class="pt-2">
            {{ $transactions->links() }}
        </div>
    @endif
</div>
@endsection

@section('dialogs')
    @include('transactions._create_dialog')

    <!-- Edit Transaction Dialog -->
    <dialog id="tx-edit-dialog" closedby="any" class="app-dialog" aria-labelledby="tx-edit-title">
        <div class="p-5 sm:p-6 space-y-4">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <h1 id="tx-edit-title" class="text-base font-bold">Edit Transaksi</h1>
                    <p class="text-xs text-muted mt-0.5">Saldo dompet akan otomatis dihitung ulang.</p>
                </div>
                <form method="dialog">
                    <button type="submit" aria-label="Tutup edit transaksi" class="m3-icon-btn border border-[var(--outline-variant)]">✕</button>
                </form>
            </div>

            <form id="tx-edit-form" method="POST" action="" class="space-y-3" data-tx-form data-validate-form>
                @csrf
                @method('PUT')

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label for="etx-type" class="block text-xs font-semibold mb-1">Jenis Transaksi</label>
                        <select id="etx-type" name="type" class="m3-input min-h-10 py-2 text-sm" data-tx-type-select>
                            <option value="sale">Penjualan Konter</option>
                            <option value="expense">Pengeluaran</option>
                            <option value="income">Pemasukan / Jasa Admin</option>
                            <option value="transfer">Kulak Server / Transfer</option>
                        </select>
                    </div>
                    <div>
                        <label for="etx-scope" class="block text-xs font-semibold mb-1">Ruang</label>
                        <select id="etx-scope" name="scope" class="m3-input min-h-10 py-2 text-sm" data-tx-scope-select>
                            <option value="pribadi">Pribadi</option>
                            <option value="konter">Konter Pulsa</option>
                        </select>
                    </div>
                </div>

                <div>
                    <label for="etx-title" class="block text-xs font-semibold mb-1">Keterangan <span aria-hidden="true">*</span></label>
                    <input id="etx-title" name="title" type="text" required class="m3-input min-h-10 py-2 text-sm">
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label for="etx-wallet" class="block text-xs font-semibold mb-1" data-tx-wallet-label>Dompet</label>
                        <select id="etx-wallet" name="wallet_id" required class="m3-input min-h-10 py-2 text-sm">
                            @foreach ($wallets as $w)
                                <option value="{{ $w->id }}">{{ $w->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div data-tx-target-wrap hidden>
                        <label for="etx-target" class="block text-xs font-semibold mb-1" data-tx-target-label>Dompet Tujuan / Server</label>
                        <select id="etx-target" name="target_wallet_id" class="m3-input min-h-10 py-2 text-sm" data-default-server="{{ $defaultServerWalletId ?? '' }}">
                            <option value="">-- Tidak dipilih --</option>
                            @foreach ($wallets as $w)
                                <option value="{{ $w->id }}">{{ $w->name }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label for="etx-amount" class="block text-xs font-semibold mb-1" data-tx-amount-label>Nominal (Rp)</label>
                        <input id="etx-amount" name="amount" type="number" min="1" required class="m3-input min-h-10 py-2 text-sm font-mono-num" data-tx-amount-input>
                    </div>
                    <div data-tx-cost-wrap hidden>
                        <label for="etx-cost" class="block text-xs font-semibold mb-1">Harga Modal Server (Rp)</label>
                        <input id="etx-cost" name="cost_amount" type="number" min="0" value="0" class="m3-input min-h-10 py-2 text-sm font-mono-num" data-tx-cost-input>
                        <div class="text-[11px] text-muted mt-1" data-tx-profit-preview></div>
                    </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label for="etx-category" class="block text-xs font-semibold mb-1">Kategori</label>
                        <select id="etx-category" name="category_id" class="m3-input min-h-10 py-2 text-sm">
                            <option value="">-- Tanpa Kategori --</option>
                            @foreach ($categories as $cat)
                                <option value="{{ $cat->id }}">[{{ ucfirst($cat->scope) }}] {{ $cat->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="etx-date" class="block text-xs font-semibold mb-1">Waktu</label>
                        <input id="etx-date" name="transacted_at" type="datetime-local" class="m3-input min-h-10 py-2 text-sm font-mono-num">
                    </div>
                </div>

                <div>
                    <label for="etx-notes" class="block text-xs font-semibold mb-1">Catatan</label>
                    <input id="etx-notes" name="notes" type="text" class="m3-input min-h-10 py-2 text-sm">
                </div>

                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" data-close-dialog class="m3-chip px-4">Batal</button>
                    <button type="submit" class="m3-btn-primary">Simpan Perubahan</button>
                </div>
            </form>
        </div>
    </dialog>
@endsection
