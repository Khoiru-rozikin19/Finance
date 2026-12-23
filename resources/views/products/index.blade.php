@extends('layouts.app')

@section('title', 'Produk & Daftar Harga Konter | FinBot Ledger')

@section('content')
<div class="max-w-7xl mx-auto space-y-6">
    <!-- Hero Header -->
    <section class="flex flex-col md:flex-row md:items-end justify-between gap-4" aria-labelledby="products-title">
        <div class="space-y-1">
            <div class="text-[11px] font-bold uppercase tracking-wider" style="color: var(--primary);">KATALOG SERVER PULSA &amp; PPOB</div>
            <h1 id="products-title" tabindex="-1" class="text-[22px] sm:text-2xl font-bold tracking-tight">Produk, Harga Modal &amp; Kode Singkat</h1>
            <p class="text-[12.5px] text-muted">Impor PDF daftar harga OrderKuota, ubah kode sulit jadi kode custom singkat, atur harga jual, dan cari produk dengan cepat.</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <button type="button" command="show-modal" commandfor="product-import-dialog" class="m3-btn-tonal">
                📄 Impor PDF Daftar Harga
            </button>
            <button type="button" command="show-modal" commandfor="product-bulk-dialog" class="m3-btn-tonal">
                ⚡ Atur Margin Massal
            </button>
            @if ($stats['total'] > 0)
                <button type="button" command="show-modal" commandfor="product-bulk-delete-dialog" class="m3-chip min-h-10 px-4 text-xs text-rose-700 dark:text-rose-400 border-rose-500/30">
                    🗑️ Hapus Massal
                </button>
            @endif
            <button type="button" command="show-modal" commandfor="product-create-dialog" class="m3-btn-primary">
                + Tambah Produk
            </button>
        </div>
    </section>

    @if (session('status_product'))
        <div role="status" class="rounded-2xl p-3.5 text-xs font-medium bg-emerald-500/15 text-emerald-800 dark:text-emerald-200 border border-emerald-500/30">
            {{ session('status_product') }}
        </div>
    @endif

    @if ($errors->any())
        <div role="alert" class="rounded-2xl p-3.5 text-xs font-medium bg-rose-500/15 text-rose-800 dark:text-rose-200 border border-rose-500/30">
            {{ $errors->first() }}
        </div>
    @endif

    <!-- Stats Summary -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3.5">
        <article class="m3-metric-card">
            <span class="text-xs font-medium text-muted">Total Produk Tersimpan</span>
            <div class="font-mono-num text-lg sm:text-xl font-bold">{{ number_format($stats['total'], 0, ',', '.') }}</div>
        </article>
        <article class="m3-metric-card">
            <span class="text-xs font-medium text-muted">Sudah Ada Harga Jual</span>
            <div class="font-mono-num text-lg sm:text-xl font-bold text-emerald-700 dark:text-emerald-400">{{ number_format($stats['priced'], 0, ',', '.') }}</div>
        </article>
        <article class="m3-metric-card">
            <span class="text-xs font-medium text-muted">Kode Singkat Custom</span>
            <div class="font-mono-num text-lg sm:text-xl font-bold" style="color: var(--primary);">{{ number_format($stats['custom_codes'], 0, ',', '.') }}</div>
        </article>
        <article class="m3-metric-card">
            <span class="text-xs font-medium text-muted">Kategori Operator/PPOB</span>
            <div class="font-mono-num text-lg sm:text-xl font-bold">{{ number_format($stats['categories'], 0, ',', '.') }}</div>
        </article>
    </div>

    <!-- Search & Filters using semantic <search> landmark -->
    <search aria-label="Pencarian produk dan daftar harga">
        <form method="GET" action="{{ route('products.index') }}" class="m3-card-elevated grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3 items-end">
            <div class="lg:col-span-2">
                <label for="prod-q" class="block text-[11px] font-semibold text-muted mb-1">Cari Kode / Nama Produk</label>
                <input
                    id="prod-q"
                    name="q"
                    type="search"
                    value="{{ $filters['q'] }}"
                    placeholder="Contoh: S15, t15, Axis 5.000, Token PLN..."
                    autocorrect="off"
                    autocapitalize="none"
                    spellcheck="false"
                    class="m3-input min-h-10 py-1.5 text-sm"
                >
            </div>

            <div>
                <label for="prod-cat" class="block text-[11px] font-semibold text-muted mb-1">Kategori / Operator</label>
                <select id="prod-cat" name="category" class="m3-input min-h-10 py-1.5 text-xs">
                    <option value="all">Semua Kategori ({{ $stats['categories'] }})</option>
                    @foreach ($categories as $cat)
                        <option value="{{ $cat }}" @selected($filters['category'] === $cat)>{{ $cat }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label for="prod-status" class="block text-[11px] font-semibold text-muted mb-1">Status Harga Jual</label>
                <select id="prod-status" name="price_status" class="m3-input min-h-10 py-1.5 text-xs">
                    <option value="all" @selected($filters['price_status'] === 'all')>Semua Produk</option>
                    <option value="priced" @selected($filters['price_status'] === 'priced')>Sudah Diatur Harga Jual</option>
                    <option value="unpriced" @selected($filters['price_status'] === 'unpriced')>Belum Diatur Harga Jual</option>
                    <option value="custom" @selected($filters['price_status'] === 'custom')>Punya Kode Custom</option>
                </select>
            </div>

            <div class="flex gap-2">
                <button type="submit" class="m3-btn-primary min-h-10 px-4 text-xs flex-1 justify-center">
                    <svg class="w-4 h-4 shrink-0" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/>
                    </svg>
                    <span>Cari</span>
                </button>
                <a href="{{ route('products.index') }}" class="m3-chip min-h-10 inline-flex items-center no-underline">Reset</a>
            </div>
        </form>
    </search>

    <!-- Tip banner for WA syntax -->
    <div class="rounded-2xl p-3.5 text-xs border border-[var(--outline-variant)] flex flex-wrap items-center justify-between gap-2" style="background-color: var(--surface-low);">
        <div>
            <span class="font-bold">💡 Cara pakai di WhatsApp:</span>
            Ketik <code class="font-mono-num px-1.5 py-0.5 rounded bg-blue-500/10 text-blue-700 dark:text-blue-300">jual S15 cash</code> atau pakai kode custom buatanmu seperti <code class="font-mono-num px-1.5 py-0.5 rounded bg-blue-500/10 text-blue-700 dark:text-blue-300">jual T15 hutang dimas</code>. Harga modal &amp; harga jual langsung terisi otomatis!
        </div>
    </div>

    <!-- Selection Action Toolbar (uses HTML5 form="products-selected-delete-form" to avoid nested forms) -->
    @if ($products->isNotEmpty())
        <form
            id="products-selected-delete-form"
            method="POST"
            action="{{ route('products.bulkDestroy', request()->only(['q', 'category', 'price_status'])) }}"
            class="rounded-2xl p-3 border border-[var(--outline-variant)] flex flex-wrap items-center justify-between gap-2 text-xs"
            style="background-color: var(--surface-low);"
            onsubmit="return confirm('Hapus semua produk yang dicentang?')"
        >
            @csrf
            @method('DELETE')
            <div class="flex items-center gap-2">
                <span class="font-semibold">
                    <span id="products-selected-count" class="font-mono-num font-bold" style="color: var(--primary);">0</span> produk dicentang
                </span>
                <span class="text-muted hidden sm:inline">(centang produk di tabel di bawah lalu klik Hapus Terpilih)</span>
            </div>
            <div class="flex items-center gap-2">
                <button id="products-clear-select-btn" type="button" hidden class="m3-chip min-h-8 px-3 text-[11px]">Batal Pilih</button>
                <button
                    id="products-delete-selected-btn"
                    type="submit"
                    disabled
                    class="m3-chip min-h-8 px-3.5 text-[11px] font-semibold text-rose-700 dark:text-rose-400 border-rose-500/30 disabled:opacity-45 disabled:cursor-not-allowed"
                >
                    🗑️ Hapus Terpilih
                </button>
            </div>
        </form>
    @endif

    <!-- Products Semantic Table -->
    <div tabindex="0" role="region" aria-label="Tabel daftar harga produk konter" class="table-wrapper">
        <table class="tx-table">
            <caption class="visually-hidden">Daftar kode server, kode custom, nama produk, harga modal, harga jual, dan margin</caption>
            <thead>
                <tr>
                    <th scope="col" class="w-10 text-center">
                        <input
                            id="products-select-all"
                            type="checkbox"
                            aria-label="Pilih semua produk di halaman ini"
                            class="w-4 h-4 accent-[var(--primary)] cursor-pointer align-middle"
                        >
                    </th>
                    <th scope="col">Kode Server &amp; Custom</th>
                    <th scope="col">Nama Produk &amp; Kategori</th>
                    <th scope="col">Harga Modal</th>
                    <th scope="col">Harga Jual</th>
                    <th scope="col">Laba</th>
                    <th scope="col">Aksi</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($products as $prod)
                    @php
                        $margin = $prod->marginAmount();
                    @endphp
                    <tr>
                        <td class="text-center">
                            <input
                                type="checkbox"
                                name="product_ids[]"
                                value="{{ $prod->id }}"
                                form="products-selected-delete-form"
                                data-product-checkbox
                                aria-label="Pilih produk {{ $prod->activeCode() }} ({{ $prod->name }})"
                                class="w-4 h-4 accent-[var(--primary)] cursor-pointer align-middle"
                            >
                        </td>
                        <th scope="row">
                            <div class="flex flex-wrap items-center gap-1.5">
                                @if ($prod->custom_code)
                                    <span class="inline-flex items-center px-2 py-0.5 rounded-lg text-[11px] font-bold font-mono-num" style="background-color: var(--primary); color: var(--on-primary);" title="Kode singkat custom">
                                        {{ $prod->custom_code }}
                                    </span>
                                @endif
                                <span class="inline-flex items-center px-2 py-0.5 rounded-lg text-[11px] font-semibold font-mono-num border border-[var(--outline-variant)]" style="background-color: var(--surface-low);">
                                    {{ $prod->server_code }}
                                </span>
                            </div>
                        </th>
                        <td>
                            <div class="font-semibold text-[13px]">{{ $prod->name }}</div>
                            <div class="text-[11px] text-muted mt-0.5">{{ $prod->category_group ?: 'Produk Konter' }}</div>
                        </td>
                        <td class="font-mono-num text-[13px] font-semibold whitespace-nowrap">
                            Rp {{ number_format($prod->cost_price, 0, ',', '.') }}
                        </td>
                        <td class="font-mono-num text-[13px] font-bold whitespace-nowrap">
                            @if ($prod->sell_price !== null)
                                <span class="text-emerald-700 dark:text-emerald-400">Rp {{ number_format($prod->sell_price, 0, ',', '.') }}</span>
                            @else
                                <span class="text-xs font-normal text-muted italic">Belum diatur</span>
                            @endif
                        </td>
                        <td class="font-mono-num text-xs font-semibold whitespace-nowrap">
                            @if ($margin !== null)
                                <span class="{{ $margin >= 0 ? 'text-blue-700 dark:text-blue-300' : 'text-rose-700 dark:text-rose-400' }}">
                                    {{ $margin >= 0 ? '+' : '-' }}Rp {{ number_format(abs($margin), 0, ',', '.') }}
                                </span>
                            @else
                                <span class="text-muted">-</span>
                            @endif
                        </td>
                        <td>
                            <div class="flex items-center gap-1.5">
                                <button
                                    type="button"
                                    data-edit-product
                                    data-action="{{ route('products.update', $prod) }}"
                                    data-server="{{ $prod->server_code }}"
                                    data-custom="{{ $prod->custom_code ?? '' }}"
                                    data-category="{{ $prod->category_group ?? '' }}"
                                    data-name="{{ $prod->name }}"
                                    data-cost="{{ $prod->cost_price }}"
                                    data-sell="{{ $prod->sell_price ?? '' }}"
                                    class="m3-chip min-h-8 px-3 text-[11px]"
                                >Atur Kode &amp; Harga</button>
                                <form method="POST" action="{{ route('products.destroy', $prod) }}">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="m3-chip min-h-8 px-2.5 text-[11px] text-rose-700 dark:text-rose-400 border-rose-500/30" onclick="return confirm('Hapus produk {{ $prod->activeCode() }}?')">Hapus</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="text-center py-10 text-xs text-muted space-y-2">
                            <div>Belum ada produk di database (atau kata kunci pencarian tidak cocok).</div>
                            <div>Klik tombol <strong>Impor PDF Daftar Harga</strong> di atas untuk mengunggah file daftar harga OrderKuota.</div>
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($products->hasPages())
        <div class="pt-2">
            {{ $products->links() }}
        </div>
    @endif
</div>
@endsection

@section('dialogs')
    <!-- Dialog: Import OrderKuota PDF -->
    <dialog id="product-import-dialog" closedby="any" class="app-dialog" aria-labelledby="prod-import-title">
        <div class="p-5 sm:p-6 space-y-4">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <h1 id="prod-import-title" class="text-base font-bold">Impor Daftar Harga (PDF OrderKuota)</h1>
                    <p class="text-xs text-muted mt-0.5">Ribuan produk &amp; modal akan masuk otomatis. Jika sudah pernah impor, kode custom &amp; harga jualmu tetap aman.</p>
                </div>
                <form method="dialog">
                    <button type="submit" aria-label="Tutup dialog impor PDF" class="m3-icon-btn border border-[var(--outline-variant)]">✕</button>
                </form>
            </div>

            <form method="POST" action="{{ route('products.importPdf') }}" enctype="multipart/form-data" class="space-y-4" data-validate-form>
                @csrf
                <div>
                    <label for="price-pdf-file" class="block text-xs font-semibold mb-1.5">Pilih File PDF Daftar Harga <span aria-hidden="true">*</span></label>
                    <input id="price-pdf-file" name="price_pdf" type="file" accept="application/pdf,.pdf" required class="m3-input min-h-11 py-2 text-xs">
                    <p class="text-[11px] text-muted mt-1">Mendukung PDF hingga 15 MB (termasuk file 390+ halaman seperti all.pdf OrderKuota).</p>
                </div>

                <div class="flex justify-end gap-2">
                    <button type="button" data-close-dialog class="m3-chip px-4">Batal</button>
                    <button type="submit" class="m3-btn-primary">Mulai Impor PDF</button>
                </div>
            </form>
        </div>
    </dialog>

    <!-- Dialog: Bulk Markup by Category -->
    <dialog id="product-bulk-dialog" closedby="any" class="app-dialog" aria-labelledby="prod-bulk-title">
        <div class="p-5 sm:p-6 space-y-4">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <h1 id="prod-bulk-title" class="text-base font-bold">Atur Harga Jual Massal</h1>
                    <p class="text-xs text-muted mt-0.5">Tambahkan keuntungan langsung di atas harga modal untuk satu kategori sekaligus.</p>
                </div>
                <form method="dialog">
                    <button type="submit" aria-label="Tutup dialog atur margin massal" class="m3-icon-btn border border-[var(--outline-variant)]">✕</button>
                </form>
            </div>

            <form method="POST" action="{{ route('products.bulkMarkup') }}" class="space-y-3" data-validate-form>
                @csrf
                <div>
                    <label for="bulk-category" class="block text-xs font-semibold mb-1">Pilih Kategori</label>
                    <select id="bulk-category" name="category_group" class="m3-input min-h-10 py-2 text-sm">
                        <option value="__ALL__">Semua Kategori</option>
                        @foreach ($categories as $cat)
                            <option value="{{ $cat }}">{{ $cat }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label for="bulk-markup" class="block text-xs font-semibold mb-1">Tambah Laba (Rp) <span aria-hidden="true">*</span></label>
                        <input id="bulk-markup" name="markup_amount" type="number" min="0" value="2000" required inputmode="numeric" class="m3-input min-h-10 py-2 text-sm font-mono-num">
                    </div>
                    <div>
                        <label for="bulk-round" class="block text-xs font-semibold mb-1">Bulatkan Ke Atas</label>
                        <select id="bulk-round" name="round_to" class="m3-input min-h-10 py-2 text-sm">
                            <option value="0">Tanpa pembulatan</option>
                            <option value="500" selected>Kelipatan Rp 500</option>
                            <option value="1000">Kelipatan Rp 1.000</option>
                        </select>
                    </div>
                </div>

                <label class="flex items-center gap-2 text-xs font-medium cursor-pointer pt-1">
                    <input type="checkbox" name="only_unpriced" value="1" checked class="w-4 h-4 accent-[var(--primary)]">
                    <span>Hanya ubah produk yang harga jualnya masih kosong</span>
                </label>

                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" data-close-dialog class="m3-chip px-4">Batal</button>
                    <button type="submit" class="m3-btn-primary">Terapkan Harga Jual</button>
                </div>
            </form>
        </div>
    </dialog>

    <!-- Dialog: Add Manual Product -->
    <dialog id="product-create-dialog" closedby="any" class="app-dialog" aria-labelledby="prod-create-title">
        <div class="p-5 sm:p-6 space-y-4">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <h1 id="prod-create-title" class="text-base font-bold">Tambah Produk Manual</h1>
                    <p class="text-xs text-muted mt-0.5">Tambahkan kode produk dan harga jual satuan.</p>
                </div>
                <form method="dialog">
                    <button type="submit" aria-label="Tutup form tambah produk" class="m3-icon-btn border border-[var(--outline-variant)]">✕</button>
                </form>
            </div>

            <form method="POST" action="{{ route('products.store') }}" class="space-y-3" data-validate-form>
                @csrf
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label for="cp-server" class="block text-xs font-semibold mb-1">Kode Server <span aria-hidden="true">*</span></label>
                        <input id="cp-server" name="server_code" type="text" required placeholder="S15" autocorrect="off" autocapitalize="characters" spellcheck="false" class="m3-input min-h-10 py-2 text-sm font-mono-num uppercase">
                    </div>
                    <div>
                        <label for="cp-custom" class="block text-xs font-semibold mb-1">Kode Singkat Custom (Opsional)</label>
                        <input id="cp-custom" name="custom_code" type="text" placeholder="T15" autocorrect="off" autocapitalize="characters" spellcheck="false" class="m3-input min-h-10 py-2 text-sm font-mono-num uppercase">
                    </div>
                </div>
                <div>
                    <label for="cp-name" class="block text-xs font-semibold mb-1">Nama Produk <span aria-hidden="true">*</span></label>
                    <input id="cp-name" name="name" type="text" required placeholder="Telkomsel 15.000" class="m3-input min-h-10 py-2 text-sm">
                </div>
                <div>
                    <label for="cp-category" class="block text-xs font-semibold mb-1">Kategori / Operator</label>
                    <input id="cp-category" name="category_group" type="text" placeholder="Telkomsel" class="m3-input min-h-10 py-2 text-sm">
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label for="cp-cost" class="block text-xs font-semibold mb-1">Harga Modal (Rp) <span aria-hidden="true">*</span></label>
                        <input id="cp-cost" name="cost_price" type="number" required placeholder="14875" class="m3-input min-h-10 py-2 text-sm font-mono-num">
                    </div>
                    <div>
                        <label for="cp-sell" class="block text-xs font-semibold mb-1">Harga Jual (Rp)</label>
                        <input id="cp-sell" name="sell_price" type="number" min="0" placeholder="17000" class="m3-input min-h-10 py-2 text-sm font-mono-num">
                    </div>
                </div>

                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" data-close-dialog class="m3-chip px-4">Batal</button>
                    <button type="submit" class="m3-btn-primary">Simpan Produk</button>
                </div>
            </form>
        </div>
    </dialog>

    <!-- Dialog: Edit Product Custom Code & Prices -->
    <dialog id="product-edit-dialog" closedby="any" class="app-dialog" aria-labelledby="prod-edit-title">
        <div class="p-5 sm:p-6 space-y-4">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <h1 id="prod-edit-title" class="text-base font-bold">Ubah Kode Singkat &amp; Harga Jual</h1>
                    <p id="ep-subtitle" class="text-xs text-muted mt-0.5">Kode asli server tetap terjaga; kode singkat mempermudah ketik di WA.</p>
                </div>
                <form method="dialog">
                    <button type="submit" aria-label="Tutup edit produk" class="m3-icon-btn border border-[var(--outline-variant)]">✕</button>
                </form>
            </div>

            <form id="product-edit-form" method="POST" action="" class="space-y-3" data-validate-form>
                @csrf
                @method('PUT')

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label for="ep-server" class="block text-xs font-semibold mb-1">Kode Asli Server</label>
                        <input id="ep-server" type="text" readonly class="m3-input min-h-10 py-2 text-sm font-mono-num opacity-75">
                    </div>
                    <div>
                        <label for="ep-custom" class="block text-xs font-semibold mb-1">Kode Singkat Custom (WA)</label>
                        <input id="ep-custom" name="custom_code" type="text" placeholder="Contoh: T15 atau AX5" autocorrect="off" autocapitalize="characters" spellcheck="false" class="m3-input min-h-10 py-2 text-sm font-mono-num uppercase">
                    </div>
                </div>

                <div>
                    <label for="ep-name" class="block text-xs font-semibold mb-1">Nama Produk <span aria-hidden="true">*</span></label>
                    <input id="ep-name" name="name" type="text" required class="m3-input min-h-10 py-2 text-sm">
                </div>

                <div>
                    <label for="ep-category" class="block text-xs font-semibold mb-1">Kategori / Operator</label>
                    <input id="ep-category" name="category_group" type="text" class="m3-input min-h-10 py-2 text-sm">
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label for="ep-cost" class="block text-xs font-semibold mb-1">Harga Modal (Rp) <span aria-hidden="true">*</span></label>
                        <input id="ep-cost" name="cost_price" type="number" required class="m3-input min-h-10 py-2 text-sm font-mono-num">
                    </div>
                    <div>
                        <label for="ep-sell" class="block text-xs font-semibold mb-1">Harga Jual (Rp)</label>
                        <input id="ep-sell" name="sell_price" type="number" min="0" placeholder="Misal: 17000" class="m3-input min-h-10 py-2 text-sm font-mono-num">
                    </div>
                </div>

                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" data-close-dialog class="m3-chip px-4">Batal</button>
                    <button type="submit" class="m3-btn-primary">Simpan Perubahan</button>
                </div>
            </form>
        </div>
    </dialog>

    <!-- Dialog: Bulk Delete Products (All or By Category) -->
    <dialog id="product-bulk-delete-dialog" closedby="any" class="app-dialog" aria-labelledby="prod-bulk-del-title">
        <div class="p-5 sm:p-6 space-y-4">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <h1 id="prod-bulk-del-title" class="text-base font-bold text-rose-700 dark:text-rose-400">Hapus Produk Massal</h1>
                    <p class="text-xs text-muted mt-0.5">Hapus semua produk hasil impor PDF atau per kategori tertentu. Riwayat transaksi lama tidak ikut terhapus.</p>
                </div>
                <form method="dialog">
                    <button type="submit" aria-label="Tutup dialog hapus massal" class="m3-icon-btn border border-[var(--outline-variant)]">✕</button>
                </form>
            </div>

            <form method="POST" action="{{ route('products.bulkDestroy') }}" class="space-y-3" data-validate-form onsubmit="return confirm('Yakin ingin menghapus produk sesuai pilihan ini? Tindakan ini tidak bisa dibatalkan.')">
                @csrf
                @method('DELETE')

                <div>
                    <label for="bulk-del-cat" class="block text-xs font-semibold mb-1">Target Produk yang Dihapus</label>
                    <select id="bulk-del-cat" name="target_category" class="m3-input min-h-10 py-2 text-sm">
                        <option value="__ALL__">Semua Produk ({{ number_format($stats['total'], 0, ',', '.') }} item)</option>
                        @foreach ($categories as $cat)
                            <option value="{{ $cat }}">Kategori: {{ $cat }}</option>
                        @endforeach
                    </select>
                </div>

                <label class="flex items-center gap-2 text-xs font-medium cursor-pointer pt-1">
                    <input type="checkbox" name="preserve_custom" value="1" class="w-4 h-4 accent-[var(--primary)]">
                    <span>Sisakan produk yang sudah punya kode custom atau harga jual</span>
                </label>

                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" data-close-dialog class="m3-chip px-4" autofocus>Batal</button>
                    <button type="submit" class="m3-btn-primary bg-rose-600 hover:bg-rose-700 border-rose-600">Hapus Produk Terpilih</button>
                </div>
            </form>
        </div>
    </dialog>
@endsection
