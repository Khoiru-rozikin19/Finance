@extends('layouts.app')

@section('title', 'Buku Hutang & Piutang | FinBot Ledger')

@section('content')
<div class="max-w-7xl mx-auto space-y-6">
    <!-- Hero Header -->
    <section class="m3-hero-card flex flex-col md:flex-row md:items-end justify-between gap-4" aria-labelledby="debts-title">
        <div class="space-y-1.5">
            <span class="m3-eyebrow-pill">BUKU KASBON &amp; PIUTANG PELANGGAN</span>
            <h1 id="debts-title" tabindex="-1" class="text-[22px] sm:text-2xl font-bold tracking-tight">Catatan Hutang &amp; Piutang</h1>
            <p class="text-[12.5px] text-muted">Dipisahkan dari Total Saldo Nyata. Nama penghutang baru di WhatsApp otomatis tercatat di sini dan bisa dilunasi bertahap.</p>
        </div>
        <button type="button" command="show-modal" commandfor="debt-create-dialog" class="m3-btn-primary">
            + Catat Hutang / Piutang Manual
        </button>
    </section>

    @if (session('status_debt'))
        <div role="status" class="rounded-2xl p-3.5 text-xs font-medium bg-emerald-500/15 text-emerald-800 dark:text-emerald-200 border border-emerald-500/30">
            {{ session('status_debt') }}
        </div>
    @endif

    @if ($errors->any())
        <div role="alert" class="rounded-2xl p-3.5 text-xs font-medium bg-rose-500/15 text-rose-800 dark:text-rose-200 border border-rose-500/30">
            {{ $errors->first() }}
        </div>
    @endif

    <!-- Summary Cards -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3.5">
        <article class="m3-metric-card m3-card-amber">
            <span class="text-xs font-medium text-muted">Piutang Belum Lunas</span>
            <div>
                <div class="font-mono-num text-lg sm:text-xl font-bold text-amber-700 dark:text-amber-300">
                    Rp {{ number_format($summary['open_receivable'], 0, ',', '.') }}
                </div>
                <div class="text-[11px] text-muted mt-0.5">{{ $summary['open_people_count'] }} pelanggan masih punya tagihan</div>
            </div>
        </article>
        <article class="m3-metric-card m3-card-rose">
            <span class="text-xs font-medium text-muted">Hutang Kita Belum Lunas</span>
            <div class="font-mono-num text-lg sm:text-xl font-bold text-rose-700 dark:text-rose-400">
                Rp {{ number_format($summary['open_payable'], 0, ',', '.') }}
            </div>
        </article>
        <article class="m3-metric-card m3-card-emerald">
            <span class="text-xs font-medium text-muted">Total Sudah Terbayar</span>
            <div class="font-mono-num text-lg sm:text-xl font-bold text-emerald-700 dark:text-emerald-400">
                Rp {{ number_format($summary['paid_total'], 0, ',', '.') }}
            </div>
        </article>
        <article class="m3-metric-card m3-card-violet">
            <span class="text-xs font-medium text-muted">Format Pelunasan WA</span>
            <div class="text-[11.5px] font-mono-num font-semibold" style="color: var(--primary);">
                dimas bayar hutang 28rb ke bca
            </div>
        </article>
    </div>

    <!-- Per-Debtor Quick Pills (if open) -->
    @if ($groupedDebtors->isNotEmpty())
        <section aria-label="Ringkasan piutang per pelanggan" class="m3-card-elevated m3-card-amber space-y-2.5">
            <h2 class="text-xs font-bold uppercase tracking-wider text-muted">Rekap Pelanggan Belum Lunas</h2>
            <div class="flex flex-wrap gap-2">
                @foreach ($groupedDebtors as $gd)
                    <a href="{{ route('debts.index', ['tab' => 'open', 'q' => $gd['name']]) }}" class="m3-chip inline-flex items-center gap-2 no-underline">
                        <span class="font-semibold">{{ $gd['name'] }}</span>
                        <span class="font-mono-num font-bold text-amber-700 dark:text-amber-300">Rp {{ number_format($gd['remaining'], 0, ',', '.') }}</span>
                        <span class="text-[10px] text-muted">({{ $gd['count'] }}x)</span>
                    </a>
                @endforeach
            </div>
        </section>
    @endif

    <!-- Search & Filter Bar -->
    <search aria-label="Filter daftar hutang dan piutang">
        <form method="GET" action="{{ route('debts.index') }}" class="m3-card-elevated m3-card-cyan grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 items-end">
            <div>
                <label for="debt-tab" class="block text-[11px] font-semibold text-muted mb-1">Status</label>
                <select id="debt-tab" name="tab" class="m3-input min-h-10 py-1.5 text-xs">
                    <option value="open" @selected($filters['tab'] === 'open')>Belum Lunas / Cicilan</option>
                    <option value="paid" @selected($filters['tab'] === 'paid')>Sudah Lunas</option>
                    <option value="all" @selected($filters['tab'] === 'all')>Semua Catatan</option>
                </select>
            </div>
            <div>
                <label for="debt-type" class="block text-[11px] font-semibold text-muted mb-1">Jenis</label>
                <select id="debt-type" name="type" class="m3-input min-h-10 py-1.5 text-xs">
                    <option value="all" @selected($filters['type'] === 'all')>Semua (Piutang &amp; Hutang)</option>
                    <option value="receivable" @selected($filters['type'] === 'receivable')>Piutang (Orang Hutang ke Kita)</option>
                    <option value="payable" @selected($filters['type'] === 'payable')>Hutang Kita</option>
                </select>
            </div>
            <div>
                <label for="debt-q" class="block text-[11px] font-semibold text-muted mb-1">Cari Nama / Keterangan</label>
                <input id="debt-q" name="q" type="search" value="{{ $filters['q'] }}" placeholder="Misal: Dimas..." class="m3-input min-h-10 py-1.5 text-sm">
            </div>
            <div class="flex gap-2">
                <button type="submit" class="m3-btn-primary min-h-10 px-4 text-xs flex-1 justify-center">Filter</button>
                <a href="{{ route('debts.index') }}" class="m3-chip min-h-10 inline-flex items-center no-underline">Reset</a>
            </div>
        </form>
    </search>

    <!-- Debts Table -->
    <div tabindex="0" role="region" aria-label="Tabel catatan hutang dan piutang" class="table-wrapper">
        <table class="tx-table">
            <caption class="visually-hidden">Daftar catatan hutang dan piutang beserta status pelunasan</caption>
            <thead>
                <tr>
                    <th scope="col">Nama &amp; Keterangan</th>
                    <th scope="col">Jenis &amp; Status</th>
                    <th scope="col">Total Tagihan</th>
                    <th scope="col">Sisa Belum Dibayar</th>
                    <th scope="col">Riwayat Cicilan</th>
                    <th scope="col">Aksi</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($debts as $d)
                    <tr>
                        <th scope="row">
                            <div class="font-bold text-[13px]">{{ $d->debtor_name }}</div>
                            <div class="text-[11px] text-muted mt-0.5">
                                {{ $d->notes ?: '-' }} · {{ $d->created_at->format('d M Y, H:i') }}
                                @if ($d->wallet_impact && $d->wallet)
                                    · <span class="font-semibold">{{ $d->type === 'receivable' ? 'Dari' : 'Masuk ke' }} {{ $d->wallet->name }}</span>
                                @endif
                            </div>
                        </th>
                        <td>
                            <div class="flex flex-wrap gap-1">
                                <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold uppercase {{ $d->type === 'receivable' ? 'bg-amber-500/15 text-amber-800 dark:text-amber-300' : 'bg-rose-500/15 text-rose-700 dark:text-rose-300' }}">
                                    {{ $d->type === 'receivable' ? 'Piutang' : 'Hutang' }}
                                </span>
                                <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold uppercase {{ $d->status === 'paid' ? 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-300' : ($d->status === 'partial' ? 'bg-blue-500/15 text-blue-700 dark:text-blue-300' : 'bg-slate-500/15 text-slate-700 dark:text-slate-300') }}">
                                    {{ $d->status === 'paid' ? 'Lunas' : ($d->status === 'partial' ? 'Dicicil' : 'Belum Bayar') }}
                                </span>
                            </div>
                        </td>
                        <td class="font-mono-num text-[13px] font-semibold whitespace-nowrap">
                            Rp {{ number_format($d->total_amount, 0, ',', '.') }}
                        </td>
                        <td class="font-mono-num text-[13px] font-bold whitespace-nowrap {{ $d->remaining_amount > 0 ? 'text-amber-700 dark:text-amber-300' : 'text-emerald-700 dark:text-emerald-400' }}">
                            Rp {{ number_format($d->remaining_amount, 0, ',', '.') }}
                        </td>
                        <td class="text-[11px] text-muted">
                            @if ($d->payments->isNotEmpty())
                                @foreach ($d->payments->take(3) as $pay)
                                    <div class="font-mono-num">
                                        +Rp {{ number_format($pay->amount, 0, ',', '.') }} ({{ $pay->wallet?->name ?? '-' }} · {{ $pay->paid_at->format('d/m') }})
                                    </div>
                                @endforeach
                            @else
                                <span>Belum ada cicilan</span>
                            @endif
                        </td>
                        <td>
                            <div class="flex items-center gap-1.5">
                                @if (! $d->isPaid())
                                    <button
                                        type="button"
                                        data-pay-debt
                                        data-action="{{ route('debts.pay', $d) }}"
                                        data-name="{{ $d->debtor_name }}"
                                        data-remaining="{{ $d->remaining_amount }}"
                                        data-type="{{ $d->type }}"
                                        class="m3-btn-primary min-h-8 px-3 py-1 text-[11px]"
                                    >Bayar / Lunasi</button>
                                @endif
                                @if ($d->transaction_id === null || $d->isPaid())
                                    <form method="POST" action="{{ route('debts.destroy', $d) }}">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="m3-chip min-h-8 px-2.5 text-[11px] text-rose-700 dark:text-rose-400 border-rose-500/30" onclick="return confirm('Hapus catatan hutang {{ $d->debtor_name }}?')">Hapus</button>
                                    </form>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="text-center py-8 text-xs text-muted">
                            Tidak ada data hutang/piutang sesuai filter.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($debts->hasPages())
        <div class="pt-2">
            {{ $debts->links() }}
        </div>
    @endif
</div>
@endsection

@section('dialogs')
    <!-- Dialog: Add Standalone Debt -->
    <dialog id="debt-create-dialog" closedby="any" class="app-dialog" aria-labelledby="debt-create-title">
        <div class="p-5 sm:p-6 space-y-4">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <h1 id="debt-create-title" class="text-base font-bold">Catat Hutang / Piutang Manual</h1>
                    <p class="text-xs text-muted mt-0.5">Catatan kasbon yang tidak berasal dari form penjualan.</p>
                </div>
                <form method="dialog">
                    <button type="submit" aria-label="Tutup dialog catat hutang" class="m3-icon-btn border border-[var(--outline-variant)]">✕</button>
                </form>
            </div>

            <form method="POST" action="{{ route('debts.store') }}" class="space-y-3" data-validate-form>
                @csrf
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label for="dc-type" class="block text-xs font-semibold mb-1">Jenis</label>
                        <select id="dc-type" name="type" class="m3-input min-h-10 py-2 text-sm">
                            <option value="receivable" selected>Piutang (Orang Berhutang ke Kita)</option>
                            <option value="payable">Hutang (Kita Berhutang)</option>
                        </select>
                    </div>
                    <div>
                        <label for="dc-name" class="block text-xs font-semibold mb-1">Nama Orang <span aria-hidden="true">*</span></label>
                        <input id="dc-name" name="debtor_name" type="text" required placeholder="Misal: Dimas" class="m3-input min-h-10 py-2 text-sm">
                    </div>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label for="dc-amount" class="block text-xs font-semibold mb-1">Nominal (Rp) <span aria-hidden="true">*</span></label>
                        <input id="dc-amount" name="total_amount" type="number" min="1" required inputmode="numeric" placeholder="28000" class="m3-input min-h-10 py-2 text-sm font-mono-num">
                    </div>
                    <div>
                        <label for="dc-due" class="block text-xs font-semibold mb-1">Jatuh Tempo (Opsional)</label>
                        <input id="dc-due" name="due_at" type="date" class="m3-input min-h-10 py-2 text-sm font-mono-num">
                    </div>
                </div>
                <div>
                    <label for="dc-wallet" class="block text-xs font-semibold mb-1">Ambil / Masukkan Uang ke Dompet (Opsional)</label>
                    <select id="dc-wallet" name="wallet_id" class="m3-input min-h-10 py-2 text-sm">
                        <option value="">-- Hanya Catat Tanpa Mengubah Saldo Dompet --</option>
                        @foreach ($wallets as $w)
                            <option value="{{ $w->id }}">{{ $w->name }} (Rp {{ number_format($w->balance, 0, ',', '.') }})</option>
                        @endforeach
                    </select>
                    <p class="text-[11px] text-muted mt-1">Jika dipilih: Piutang akan memotong saldo dompet ini, Hutang akan menambah saldo dompet ini.</p>
                </div>
                <div>
                    <label for="dc-notes" class="block text-xs font-semibold mb-1">Keterangan</label>
                    <input id="dc-notes" name="notes" type="text" placeholder="Pinjam uang tunai / Pulsa kurang bayar, dll." class="m3-input min-h-10 py-2 text-sm">
                </div>

                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" data-close-dialog class="m3-chip px-4">Batal</button>
                    <button type="submit" class="m3-btn-primary">Simpan Catatan</button>
                </div>
            </form>
        </div>
    </dialog>

    <!-- Dialog: Pay Debt Installment -->
    <dialog id="debt-pay-dialog" closedby="any" class="app-dialog" aria-labelledby="debt-pay-title">
        <div class="p-5 sm:p-6 space-y-4">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <h1 id="debt-pay-title" class="text-base font-bold">Terima / Bayar Cicilan Hutang</h1>
                    <p id="dp-subtitle" class="text-xs text-muted mt-0.5">Saldo dompet yang dipilih akan otomatis diperbarui.</p>
                </div>
                <form method="dialog">
                    <button type="submit" aria-label="Tutup dialog bayar hutang" class="m3-icon-btn border border-[var(--outline-variant)]">✕</button>
                </form>
            </div>

            <form id="debt-pay-form" method="POST" action="" class="space-y-3" data-validate-form>
                @csrf
                <div>
                    <label for="dp-amount" class="block text-xs font-semibold mb-1">Nominal Pembayaran (Rp) <span aria-hidden="true">*</span></label>
                    <input id="dp-amount" name="amount" type="number" min="1" required inputmode="numeric" class="m3-input min-h-10 py-2 text-sm font-mono-num">
                </div>
                <div>
                    <label for="dp-wallet" class="block text-xs font-semibold mb-1">Dompet Penerima / Pembayar</label>
                    <select id="dp-wallet" name="wallet_id" class="m3-input min-h-10 py-2 text-sm">
                        @foreach ($wallets as $w)
                            <option value="{{ $w->id }}">{{ $w->name }} (Rp {{ number_format($w->balance, 0, ',', '.') }})</option>
                        @endforeach
                        <option value="">-- Tanpa Mengubah Saldo Dompet --</option>
                    </select>
                </div>
                <div>
                    <label for="dp-notes" class="block text-xs font-semibold mb-1">Catatan (Opsional)</label>
                    <input id="dp-notes" name="notes" type="text" placeholder="Transfer ke BCA / lunas tunai" class="m3-input min-h-10 py-2 text-sm">
                </div>

                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" data-close-dialog class="m3-chip px-4">Batal</button>
                    <button type="submit" class="m3-btn-primary">Simpan Pembayaran</button>
                </div>
            </form>
        </div>
    </dialog>
@endsection
