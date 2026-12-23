@extends('layouts.app')

@section('title', 'Kategori & Anggaran | FinBot Ledger')

@section('content')
<div class="max-w-7xl mx-auto space-y-6">
    <section class="m3-hero-card flex flex-col sm:flex-row sm:items-end justify-between gap-4" aria-labelledby="cat-page-title">
        <div class="space-y-1.5">
            <span class="m3-eyebrow-pill">KATEGORI &amp; KONTROL ANGGARAN</span>
            <h1 id="cat-page-title" class="text-[22px] sm:text-2xl font-bold tracking-tight">Kategori &amp; Batas Anggaran</h1>
            <p class="text-[12.5px] text-muted">Atur kategori ruang Pribadi maupun Konter Pulsa beserta kata kunci otomatisnya dan batas belanja bulanan.</p>
        </div>

        <div class="flex flex-wrap gap-2">
            <button type="button" command="show-modal" commandfor="budget-upsert-dialog" class="m3-btn-tonal">
                <span>+ Atur Anggaran</span>
            </button>
            <button type="button" command="show-modal" commandfor="cat-create-dialog" class="m3-btn-primary">
                <span>+ Tambah Kategori</span>
            </button>
        </div>
    </section>

    @if (session('status_category'))
        <div role="status" class="rounded-2xl p-3.5 text-xs font-medium bg-emerald-500/15 text-emerald-800 dark:text-emerald-200 border border-emerald-500/30">
            {{ session('status_category') }}
        </div>
    @endif

    @if (session('status_budget'))
        <div role="status" class="rounded-2xl p-3.5 text-xs font-medium bg-emerald-500/15 text-emerald-800 dark:text-emerald-200 border border-emerald-500/30">
            {{ session('status_budget') }}
        </div>
    @endif

    @if ($errors->any())
        <div role="alert" class="rounded-2xl p-3.5 text-xs bg-rose-500/10 text-rose-800 dark:text-rose-200 border border-rose-500/30 space-y-1">
            @foreach ($errors->all() as $error)
                <div>{{ $error }}</div>
            @endforeach
        </div>
    @endif

    <!-- Monthly Budgets Section -->
    <section class="m3-tonal-card space-y-4" aria-labelledby="monthly-budgets-heading">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div>
                <h2 id="monthly-budgets-heading" class="text-[15.75px] font-bold">Batas Anggaran Bulan {{ $monthLabel }}</h2>
                <p class="text-[11.5px] text-muted">Pantau pengeluaran agar tidak melampaui batas bulanan.</p>
            </div>

            <form method="GET" action="{{ route('categories.index') }}" class="flex items-center gap-2">
                <label for="budget-month-filter" class="visually-hidden">Pilih Bulan</label>
                <input id="budget-month-filter" name="month" type="month" value="{{ $month }}" class="min-h-9 px-3 py-1 rounded-full text-xs border border-[var(--outline-variant)] font-mono-num" style="background-color: var(--surface-lowest);">
                <button type="submit" class="m3-chip">Tampilkan</button>
            </form>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-3.5">
            @forelse ($budgets as $item)
                @php
                    $b = $item['budget'];
                    $pct = $item['pct'];
                    $barColor = $pct >= 90 ? 'bg-rose-500' : ($pct >= 75 ? 'bg-amber-500' : 'bg-blue-600');
                @endphp
                <article class="rounded-2xl p-4 border border-[var(--outline-variant)] space-y-2.5" style="background-color: var(--surface-lowest);">
                    <div class="flex items-start justify-between gap-2">
                        <div>
                            <div class="font-bold text-sm">{{ $b->category->name }}</div>
                            <div class="text-[11px] text-muted">
                                Ruang: {{ ucfirst($b->category->scope) }} · {{ $item['count'] }} transaksi ({{ $pct }}%)
                            </div>
                        </div>
                        <form method="POST" action="{{ route('budgets.destroy', $b) }}">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="text-xs text-rose-700 dark:text-rose-400 hover:underline cursor-pointer" onclick="return confirm('Hapus batas anggaran ini?')">Hapus</button>
                        </form>
                    </div>

                    <div class="w-full h-2.5 rounded-full bg-slate-500/15 overflow-hidden" role="progressbar" aria-valuenow="{{ $pct }}" aria-valuemin="0" aria-valuemax="100" aria-label="Progress {{ $b->category->name }}">
                        <div class="h-full rounded-full {{ $barColor }}" style="inline-size: {{ $pct }}%"></div>
                    </div>

                    <div class="flex items-center justify-between text-xs font-mono-num">
                        <span>Terpakai: <strong>Rp {{ number_format($item['spent'], 0, ',', '.') }}</strong></span>
                        <span class="text-muted">Batas: Rp {{ number_format($b->limit_amount, 0, ',', '.') }}</span>
                    </div>
                </article>
            @empty
                <div class="md:col-span-2 m3-row-card text-center py-6 text-xs text-muted">
                    Belum ada batas anggaran untuk bulan {{ $monthLabel }}. Klik <strong>+ Atur Anggaran</strong> di kanan atas.
                </div>
            @endforelse
        </div>
    </section>

    <!-- Categories Grouped by Scope -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
        @foreach (['konter' => ['label' => 'Kategori Usaha Konter Pulsa', 'items' => $konterCategories, 'tone' => 'm3-card-blue'], 'pribadi' => ['label' => 'Kategori Keuangan Pribadi', 'items' => $pribadiCategories, 'tone' => 'm3-card-violet']] as $scopeKey => $group)
            <section class="m3-tonal-card {{ $group['tone'] }} space-y-3.5" aria-labelledby="cat-group-{{ $scopeKey }}">
                <div class="flex items-center justify-between">
                    <h2 id="cat-group-{{ $scopeKey }}" class="text-[15.75px] font-bold">{{ $group['label'] }}</h2>
                    <span class="px-2.5 py-0.5 rounded-full text-[10.5px] font-semibold" style="background-color: var(--primary-container); color: var(--on-primary-container);">{{ $group['items']->count() }}</span>
                </div>

                <div class="space-y-2.5">
                    @forelse ($group['items'] as $cat)
                        @php
                            $kwText = implode(', ', $cat->keywords ?? []);
                        @endphp
                        <div class="rounded-2xl p-3 border border-[var(--outline-variant)] flex items-center justify-between gap-3" style="background-color: var(--surface-lowest);">
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <span class="font-semibold text-[13px] truncate">{{ $cat->name }}</span>
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-semibold bg-blue-500/10 text-blue-700 dark:text-blue-300 uppercase">{{ $cat->type }}</span>
                                </div>
                                <div class="text-[11px] text-muted truncate mt-0.5">
                                    Keyword WA: <span class="font-mono-num">{{ $kwText !== '' ? $kwText : '-' }}</span> · {{ $cat->transactions_count }} tx
                                </div>
                            </div>

                            <div class="flex items-center gap-1.5 shrink-0">
                                <button
                                    type="button"
                                    data-edit-category
                                    data-action="{{ route('categories.update', $cat) }}"
                                    data-name="{{ $cat->name }}"
                                    data-scope="{{ $cat->scope }}"
                                    data-type="{{ $cat->type }}"
                                    data-keywords="{{ $kwText }}"
                                    class="m3-chip min-h-8 px-3 text-[11px]"
                                >Edit</button>
                                <form method="POST" action="{{ route('categories.destroy', $cat) }}">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="m3-chip min-h-8 px-2.5 text-[11px] text-rose-700 dark:text-rose-400 border-rose-500/30" onclick="return confirm('Hapus kategori ini? Transaksi lama tetap aman.')">✕</button>
                                </form>
                            </div>
                        </div>
                    @empty
                        <div class="m3-row-card text-center py-6 text-xs text-muted">Belum ada kategori di ruang ini.</div>
                    @endforelse
                </div>
            </section>
        @endforeach
    </div>
</div>
@endsection

@section('dialogs')
    <!-- Create Category Dialog -->
    <dialog id="cat-create-dialog" closedby="any" class="app-dialog" aria-labelledby="cat-create-title">
        <div class="p-5 sm:p-6 space-y-4">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <h1 id="cat-create-title" class="text-base font-bold">Tambah Kategori Baru</h1>
                    <p class="text-xs text-muted mt-0.5">Atur ruang &amp; kata kunci agar Bot WA otomatis mengelompokkan transaksi.</p>
                </div>
                <form method="dialog">
                    <button type="submit" aria-label="Tutup" class="m3-icon-btn border border-[var(--outline-variant)]">✕</button>
                </form>
            </div>

            <form method="POST" action="{{ route('categories.store') }}" class="space-y-3" data-validate-form>
                @csrf
                <div>
                    <label for="cc-name" class="block text-xs font-semibold mb-1">Nama Kategori <span aria-hidden="true">*</span></label>
                    <input id="cc-name" name="name" type="text" required autofocus placeholder="Contoh: Aksesoris HP / Tagihan Listrik" class="m3-input min-h-10 py-2 text-sm">
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label for="cc-scope" class="block text-xs font-semibold mb-1">Ruang</label>
                        <select id="cc-scope" name="scope" class="m3-input min-h-10 py-2 text-sm">
                            <option value="pribadi">Pribadi</option>
                            <option value="konter">Konter Pulsa</option>
                        </select>
                    </div>
                    <div>
                        <label for="cc-type" class="block text-xs font-semibold mb-1">Jenis Default</label>
                        <select id="cc-type" name="type" class="m3-input min-h-10 py-2 text-sm">
                            <option value="expense">Pengeluaran</option>
                            <option value="sale">Penjualan Konter</option>
                            <option value="income">Pemasukan / Jasa</option>
                            <option value="transfer">Transfer / Kulak</option>
                        </select>
                    </div>
                </div>

                <div>
                    <label for="cc-keywords" class="block text-xs font-semibold mb-1">Kata Kunci Bot WA (pisah koma)</label>
                    <input id="cc-keywords" name="keywords_text" type="text" placeholder="Contoh: casing, temperglass, kabel" class="m3-input min-h-10 py-2 text-sm font-mono-num">
                </div>

                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" data-close-dialog class="m3-chip px-4">Batal</button>
                    <button type="submit" class="m3-btn-primary">Simpan Kategori</button>
                </div>
            </form>
        </div>
    </dialog>

    <!-- Edit Category Dialog -->
    <dialog id="cat-edit-dialog" closedby="any" class="app-dialog" aria-labelledby="cat-edit-title">
        <div class="p-5 sm:p-6 space-y-4">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <h1 id="cat-edit-title" class="text-base font-bold">Edit Kategori</h1>
                    <p class="text-xs text-muted mt-0.5">Ubah nama, ruang, atau kata kunci Bot WA.</p>
                </div>
                <form method="dialog">
                    <button type="submit" aria-label="Tutup" class="m3-icon-btn border border-[var(--outline-variant)]">✕</button>
                </form>
            </div>

            <form id="cat-edit-form" method="POST" action="" class="space-y-3" data-validate-form>
                @csrf
                @method('PUT')
                <div>
                    <label for="ec-name" class="block text-xs font-semibold mb-1">Nama Kategori <span aria-hidden="true">*</span></label>
                    <input id="ec-name" name="name" type="text" required class="m3-input min-h-10 py-2 text-sm">
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label for="ec-scope" class="block text-xs font-semibold mb-1">Ruang</label>
                        <select id="ec-scope" name="scope" class="m3-input min-h-10 py-2 text-sm">
                            <option value="pribadi">Pribadi</option>
                            <option value="konter">Konter Pulsa</option>
                        </select>
                    </div>
                    <div>
                        <label for="ec-type" class="block text-xs font-semibold mb-1">Jenis Default</label>
                        <select id="ec-type" name="type" class="m3-input min-h-10 py-2 text-sm">
                            <option value="expense">Pengeluaran</option>
                            <option value="sale">Penjualan Konter</option>
                            <option value="income">Pemasukan / Jasa</option>
                            <option value="transfer">Transfer / Kulak</option>
                        </select>
                    </div>
                </div>

                <div>
                    <label for="ec-keywords" class="block text-xs font-semibold mb-1">Kata Kunci Bot WA</label>
                    <input id="ec-keywords" name="keywords_text" type="text" class="m3-input min-h-10 py-2 text-sm font-mono-num">
                </div>

                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" data-close-dialog class="m3-chip px-4">Batal</button>
                    <button type="submit" class="m3-btn-primary">Simpan Perubahan</button>
                </div>
            </form>
        </div>
    </dialog>

    <!-- Upsert Budget Dialog -->
    <dialog id="budget-upsert-dialog" closedby="any" class="app-dialog" aria-labelledby="budget-upsert-title">
        <div class="p-5 sm:p-6 space-y-4">
            <div class="flex items-start justify-between gap-3">
                <div>
                    <h1 id="budget-upsert-title" class="text-base font-bold">Atur Batas Anggaran Bulanan</h1>
                    <p class="text-xs text-muted mt-0.5">Jika kategori &amp; bulan sama sudah ada, nominal akan diperbarui.</p>
                </div>
                <form method="dialog">
                    <button type="submit" aria-label="Tutup" class="m3-icon-btn border border-[var(--outline-variant)]">✕</button>
                </form>
            </div>

            <form method="POST" action="{{ route('budgets.upsert') }}" class="space-y-3" data-validate-form>
                @csrf
                <div>
                    <label for="bu-category" class="block text-xs font-semibold mb-1">Kategori Pengeluaran</label>
                    <select id="bu-category" name="category_id" required class="m3-input min-h-10 py-2 text-sm">
                        @foreach ($expenseCategories as $cat)
                            <option value="{{ $cat->id }}">[{{ ucfirst($cat->scope) }}] {{ $cat->name }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label for="bu-month" class="block text-xs font-semibold mb-1">Bulan</label>
                        <input id="bu-month" name="month" type="month" required value="{{ $month }}" class="m3-input min-h-10 py-2 text-sm font-mono-num">
                    </div>
                    <div>
                        <label for="bu-limit" class="block text-xs font-semibold mb-1">Batas Nominal (Rp)</label>
                        <input id="bu-limit" name="limit_amount" type="number" min="1000" required placeholder="1500000" class="m3-input min-h-10 py-2 text-sm font-mono-num">
                    </div>
                </div>

                <div class="flex justify-end gap-2 pt-2">
                    <button type="button" data-close-dialog class="m3-chip px-4">Batal</button>
                    <button type="submit" class="m3-btn-primary">Simpan Anggaran</button>
                </div>
            </form>
        </div>
    </dialog>
@endsection
