@extends('layouts.app')

@section('title', 'Dompet Bersama | FinBot Ledger')

@section('content')
<div class="max-w-7xl mx-auto space-y-6">
    <section class="m3-hero-card flex flex-col sm:flex-row sm:items-end justify-between gap-4" aria-labelledby="wallets-page-title">
        <div class="space-y-1.5">
            <span class="m3-eyebrow-pill">MANAJEMEN DOMPET &amp; ALIAS BOT</span>
            <h1 id="wallets-page-title" class="text-[22px] sm:text-2xl font-bold tracking-tight">Dompet Bersama &amp; Saldo Server</h1>
            <p class="text-[12.5px] text-muted">Tambah rekening/e-wallet baru dan atur kata kunci alias agar Bot WhatsApp langsung mengenalinya.</p>
        </div>

        <button type="button" command="show-modal" commandfor="wallet-create-dialog" class="m3-btn-primary self-start sm:self-auto">
            <span>+ Tambah Dompet</span>
        </button>
    </section>

    @if (session('status_wallet'))
        <div role="status" class="rounded-2xl p-3.5 text-xs font-medium bg-emerald-500/15 text-emerald-800 dark:text-emerald-200 border border-emerald-500/30">
            {{ session('status_wallet') }}
        </div>
    @endif

    @if ($errors->any())
        <div role="alert" class="rounded-2xl p-3.5 text-xs bg-rose-500/10 text-rose-800 dark:text-rose-200 border border-rose-500/30 space-y-1">
            @foreach ($errors->all() as $error)
                <div>{{ $error }}</div>
            @endforeach
        </div>
    @endif

    <!-- Summary Strip -->
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <article class="m3-metric-card m3-card-blue">
            <span class="text-xs font-medium text-muted">Total Saldo Aktif</span>
            <div class="font-mono-num text-xl font-bold">Rp {{ number_format($totalBalance, 0, ',', '.') }}</div>
        </article>
        <article class="m3-metric-card m3-card-cyan">
            <span class="text-xs font-medium text-muted">Saldo Server Pulsa</span>
            <div class="font-mono-num text-xl font-bold text-blue-700 dark:text-blue-300">Rp {{ number_format($serverBalance, 0, ',', '.') }}</div>
        </article>
        <article class="m3-metric-card m3-card-emerald">
            <span class="text-xs font-medium text-muted">Kas Tunai / Bank / E-Wallet</span>
            <div class="font-mono-num text-xl font-bold text-emerald-700 dark:text-emerald-400">Rp {{ number_format($totalBalance - $serverBalance, 0, ',', '.') }}</div>
        </article>
    </div>

    <!-- Active Wallets List -->
    <section class="m3-section-card space-y-3.5" aria-labelledby="active-wallets-heading">
        <h2 id="active-wallets-heading" class="text-[15.75px] font-bold">Dompet Aktif ({{ $activeWallets->count() }})</h2>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            @php
                $walletPalette = ['m3-card-blue', 'm3-card-emerald', 'm3-card-cyan', 'm3-card-violet', 'm3-card-amber'];
            @endphp
            @forelse ($activeWallets as $idx => $w)
                @php
                    $aliasesString = implode(', ', $w->aliases ?? []);
                    $cardTint = $walletPalette[$idx % count($walletPalette)];
                @endphp
                <article class="m3-tonal-card {{ $cardTint }} flex flex-col justify-between gap-4">
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0 space-y-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <h3 class="text-[15px] font-bold truncate">{{ $w->name }}</h3>
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-semibold bg-blue-500/10 text-blue-700 dark:text-blue-300">{{ $w->typeLabel() }}</span>
                                @if ($w->is_server_balance)
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-sky-500/15 text-sky-700 dark:text-sky-300">Server Pulsa</span>
                                @endif
                            </div>
                            <p class="text-xs text-muted">
                                Alias WA:
                                <strong class="font-mono-num text-[var(--on-surface)]">{{ $aliasesString !== '' ? $aliasesString : 'Belum diatur' }}</strong>
                                · {{ $w->transactions_count }} transaksi
                            </p>
                        </div>
                        <div class="font-mono-num text-lg font-bold whitespace-nowrap">
                            Rp {{ number_format($w->balance, 0, ',', '.') }}
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center gap-2 pt-2 border-t border-[var(--outline-variant)]">
                        <button
                            type="button"
                            data-adjust-wallet
                            data-action="{{ route('wallets.adjust', $w) }}"
                            data-name="{{ $w->name }}"
                            data-balance="{{ $w->balance }}"
                            class="m3-chip inline-flex items-center"
                        >Opname Saldo</button>

                        <button
                            type="button"
                            data-edit-wallet
                            data-action="{{ route('wallets.update', $w) }}"
                            data-name="{{ $w->name }}"
                            data-type="{{ $w->type }}"
                            data-aliases="{{ $aliasesString }}"
                            data-server="{{ $w->is_server_balance ? '1' : '0' }}"
                            data-active="1"
                            class="m3-chip inline-flex items-center"
                        >Edit &amp; Alias</button>

                        <form method="POST" action="{{ route('wallets.destroy', $w) }}" class="ms-auto">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="m3-chip text-rose-700 dark:text-rose-400 border-rose-500/30 hover:bg-rose-500/10" onclick="return confirm('{{ $w->transactions_count > 0 ? 'Dompet ini memiliki riwayat transaksi sehingga akan diarsipkan. Lanjutkan?' : 'Hapus permanen dompet ini?' }}')">
                                {{ $w->transactions_count > 0 ? 'Arsipkan' : 'Hapus' }}
                            </button>
                        </form>
                    </div>
                </article>
            @empty
                <div class="m3-tonal-card md:col-span-2 text-center py-8 text-xs text-muted">
                    Belum ada dompet aktif. Klik <strong>+ Tambah Dompet</strong> untuk membuat dompet pertamamu.
                </div>
            @endforelse
        </div>
    </section>

    @if ($archivedWallets->isNotEmpty())
        <section class="m3-section-card space-y-3" aria-labelledby="archived-wallets-heading">
            <h2 id="archived-wallets-heading" class="text-[14.5px] font-bold text-muted">Dompet Diarsipkan ({{ $archivedWallets->count() }})</h2>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                @foreach ($archivedWallets as $w)
                    <article class="m3-row-card flex items-center justify-between gap-3 opacity-80">
                        <div>
                            <div class="font-semibold text-sm">{{ $w->name }} ({{ $w->typeLabel() }})</div>
                            <div class="font-mono-num text-xs text-muted">Rp {{ number_format($w->balance, 0, ',', '.') }}</div>
                        </div>
                        <form method="POST" action="{{ route('wallets.update', $w) }}">
                            @csrf
                            @method('PUT')
                            <input type="hidden" name="name" value="{{ $w->name }}">
                            <input type="hidden" name="type" value="{{ $w->type }}">
                            <input type="hidden" name="aliases_text" value="{{ implode(', ', $w->aliases ?? []) }}">
                            <input type="hidden" name="is_server_balance" value="{{ $w->is_server_balance ? 1 : 0 }}">
                            <input type="hidden" name="is_active" value="1">
                            <button type="submit" class="m3-chip">Aktifkan Lagi</button>
                        </form>
                    </article>
                @endforeach
            </div>
        </section>
    @endif
</div>
@endsection

@section('dialogs')
    <!-- Create Wallet Dialog -->
    <dialog id="wallet-create-dialog" closedby="any" class="app-dialog" aria-labelledby="wallet-create-title">
        <div class="p-5 sm:p-6 space-y-4">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <h1 id="wallet-create-title" class="text-base font-bold">Tambah Dompet Baru</h1>
                    <p class="text-xs text-muted mt-0.5">Langsung tersedia di dropdown web maupun alias Bot WA.</p>
                </div>
                <form method="dialog">
                    <button type="submit" aria-label="Tutup form dompet" class="m3-icon-btn border border-[var(--outline-variant)]">✕</button>
                </form>
            </div>

            <form method="POST" action="{{ route('wallets.store') }}" class="space-y-3" data-validate-form>
                @csrf
                <div>
                    <label for="cw-name" class="block text-xs font-semibold mb-1">Nama Dompet <span aria-hidden="true">*</span></label>
                    <input id="cw-name" name="name" type="text" required autofocus placeholder="Contoh: Bank Mandiri / SeaBank" class="m3-input min-h-10 py-2 text-sm">
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label for="cw-type" class="block text-xs font-semibold mb-1">Jenis Dompet</label>
                        <select id="cw-type" name="type" class="m3-input min-h-10 py-2 text-sm">
                            <option value="bank">Rekening Bank</option>
                            <option value="ewallet">E-Wallet</option>
                            <option value="cash">Tunai / Laci</option>
                            <option value="server_pulsa">Saldo Server Pulsa</option>
                            <option value="savings">Tabungan</option>
                        </select>
                    </div>
                    <div>
                        <label for="cw-balance" class="block text-xs font-semibold mb-1">Saldo Awal (Rp)</label>
                        <input id="cw-balance" name="balance" type="number" min="0" required value="0" class="m3-input min-h-10 py-2 text-sm font-mono-num">
                    </div>
                </div>

                <div>
                    <label for="cw-aliases" class="block text-xs font-semibold mb-1">Kata Kunci / Alias untuk Bot WA</label>
                    <input id="cw-aliases" name="aliases_text" type="text" placeholder="Pisahkan koma, misal: mandiri, livin" class="m3-input min-h-10 py-2 text-sm font-mono-num">
                </div>

                <label class="flex items-center gap-2.5 text-xs font-medium cursor-pointer pt-1">
                    <input type="checkbox" name="is_server_balance" value="1" class="w-4 h-4 rounded">
                    <span>Tandai sebagai Dompet Saldo Server Pulsa (sumber potong modal penjualan)</span>
                </label>

                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" data-close-dialog class="m3-chip px-4">Batal</button>
                    <button type="submit" class="m3-btn-primary">Simpan Dompet</button>
                </div>
            </form>
        </div>
    </dialog>

    <!-- Edit Wallet Dialog -->
    <dialog id="wallet-edit-dialog" closedby="any" class="app-dialog" aria-labelledby="wallet-edit-title">
        <div class="p-5 sm:p-6 space-y-4">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <h1 id="wallet-edit-title" class="text-base font-bold">Edit Dompet &amp; Alias</h1>
                    <p class="text-xs text-muted mt-0.5">Ubah nama, jenis, atau kata kunci untuk Bot WhatsApp.</p>
                </div>
                <form method="dialog">
                    <button type="submit" aria-label="Tutup edit dompet" class="m3-icon-btn border border-[var(--outline-variant)]">✕</button>
                </form>
            </div>

            <form id="wallet-edit-form" method="POST" action="" class="space-y-3" data-validate-form>
                @csrf
                @method('PUT')
                <input type="hidden" name="is_active" value="1">

                <div>
                    <label for="ew-name" class="block text-xs font-semibold mb-1">Nama Dompet <span aria-hidden="true">*</span></label>
                    <input id="ew-name" name="name" type="text" required class="m3-input min-h-10 py-2 text-sm">
                </div>

                <div>
                    <label for="ew-type" class="block text-xs font-semibold mb-1">Jenis Dompet</label>
                    <select id="ew-type" name="type" class="m3-input min-h-10 py-2 text-sm">
                        <option value="bank">Rekening Bank</option>
                        <option value="ewallet">E-Wallet</option>
                        <option value="cash">Tunai / Laci</option>
                        <option value="server_pulsa">Saldo Server Pulsa</option>
                        <option value="savings">Tabungan</option>
                    </select>
                </div>

                <div>
                    <label for="ew-aliases" class="block text-xs font-semibold mb-1">Alias Bot WA (pisah dengan koma)</label>
                    <input id="ew-aliases" name="aliases_text" type="text" class="m3-input min-h-10 py-2 text-sm font-mono-num">
                </div>

                <label class="flex items-center gap-2.5 text-xs font-medium cursor-pointer pt-1">
                    <input id="ew-server" type="checkbox" name="is_server_balance" value="1" class="w-4 h-4 rounded">
                    <span>Dompet Saldo Server Pulsa</span>
                </label>

                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" data-close-dialog class="m3-chip px-4">Batal</button>
                    <button type="submit" class="m3-btn-primary">Simpan Perubahan</button>
                </div>
            </form>
        </div>
    </dialog>

    <!-- Adjust Wallet Balance (Opname) Dialog -->
    <dialog id="wallet-adjust-dialog" closedby="any" class="app-dialog" aria-labelledby="wallet-adjust-title">
        <div class="p-5 sm:p-6 space-y-4">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <h1 id="wallet-adjust-title" class="text-base font-bold">Opname / Penyesuaian Saldo</h1>
                    <p id="wallet-adjust-subtitle" class="text-xs text-muted mt-0.5">Samakan saldo sistem dengan jumlah uang nyata.</p>
                </div>
                <form method="dialog">
                    <button type="submit" aria-label="Tutup opname" class="m3-icon-btn border border-[var(--outline-variant)]">✕</button>
                </form>
            </div>

            <form id="wallet-adjust-form" method="POST" action="" class="space-y-3" data-validate-form>
                @csrf
                <div>
                    <label for="aw-balance" class="block text-xs font-semibold mb-1">Saldo Nyata Saat Ini (Rp) <span aria-hidden="true">*</span></label>
                    <input id="aw-balance" name="actual_balance" type="number" min="0" required class="m3-input min-h-10 py-2 text-sm font-mono-num">
                </div>

                <div>
                    <label for="aw-notes" class="block text-xs font-semibold mb-1">Alasan / Catatan Selisih (Opsional)</label>
                    <input id="aw-notes" name="notes" type="text" placeholder="Contoh: Cek laci malam / biaya admin bank" class="m3-input min-h-10 py-2 text-sm">
                </div>

                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" data-close-dialog class="m3-chip px-4">Batal</button>
                    <button type="submit" class="m3-btn-primary">Sesuaikan Saldo</button>
                </div>
            </form>
        </div>
    </dialog>
@endsection
