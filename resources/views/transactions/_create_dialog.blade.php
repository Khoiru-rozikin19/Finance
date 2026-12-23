<dialog id="tx-create-dialog" closedby="any" class="app-dialog" aria-labelledby="tx-create-title">
    <div class="p-5 sm:p-6 space-y-4">
        <div class="flex items-start justify-between gap-3">
            <div>
                <h1 id="tx-create-title" class="text-base font-bold">Catat Transaksi Baru</h1>
                <p class="text-xs text-muted mt-0.5">Mendukung pilih produk konter, pembayaran split multi-dompet, dan catat piutang pelanggan.</p>
            </div>
            <form method="dialog">
                <button type="submit" aria-label="Tutup form transaksi" class="m3-icon-btn border border-[var(--outline-variant)]">✕</button>
            </form>
        </div>

        <form method="POST" action="{{ route('transactions.store') }}" class="space-y-3" data-tx-form data-validate-form>
            @csrf
            <input type="hidden" name="product_id" value="" data-tx-product-id>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label for="create-tx-type" class="block text-xs font-semibold mb-1">Jenis Transaksi</label>
                    <select id="create-tx-type" name="type" class="m3-input min-h-10 py-2 text-sm" data-tx-type-select>
                        <option value="sale">Penjualan Konter (Pulsa/Token/PPOB)</option>
                        <option value="expense" selected>Pengeluaran</option>
                        <option value="income">Pemasukan / Jasa Admin</option>
                        <option value="transfer">Kulak Server / Transfer Dompet</option>
                    </select>
                </div>

                <div>
                    <label for="create-tx-scope" class="block text-xs font-semibold mb-1">Ruang Pembukuan</label>
                    <select id="create-tx-scope" name="scope" class="m3-input min-h-10 py-2 text-sm" data-tx-scope-select>
                        <option value="pribadi">Pribadi</option>
                        <option value="konter">Konter Pulsa</option>
                    </select>
                </div>
            </div>

            <!-- Live Search Product Picker (shown only when type === 'sale') -->
            <div data-tx-product-wrap hidden class="rounded-2xl p-3 border border-[var(--outline-variant)] space-y-2" style="background-color: var(--surface-low);">
                <label for="create-tx-product-search" class="block text-xs font-semibold">Cari Kode / Nama Produk Konter (Opsional)</label>
                <input
                    id="create-tx-product-search"
                    type="search"
                    placeholder="Ketik kode (S15 / t15) atau nama produk..."
                    autocorrect="off"
                    autocapitalize="none"
                    spellcheck="false"
                    data-product-search-url="{{ route('products.search') }}"
                    class="m3-input min-h-9 py-1.5 text-xs"
                >
                <div id="create-tx-product-results" class="flex flex-wrap gap-1.5 empty:hidden"></div>
            </div>

            <div class="field-wrap">
                <label for="create-tx-title" class="block text-xs font-semibold mb-1">Keterangan <span aria-hidden="true">*</span></label>
                <input id="create-tx-title" name="title" type="text" required autofocus placeholder="Contoh: Pulsa Tsel 20rb / Makan Siang" class="m3-input min-h-10 py-2 text-sm" data-tx-title-input>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label for="create-tx-wallet" class="block text-xs font-semibold mb-1" data-tx-wallet-label>Dompet</label>
                    <select id="create-tx-wallet" name="wallet_id" class="m3-input min-h-10 py-2 text-sm" data-tx-wallet-select>
                        <option value="">-- Tanpa Dompet (Full Hutang) --</option>
                        @foreach ($wallets as $w)
                            <option value="{{ $w->id }}" @selected(! $w->is_server_balance && $loop->first)>{{ $w->name }} (Rp {{ number_format($w->balance, 0, ',', '.') }})</option>
                        @endforeach
                    </select>
                </div>

                <div data-tx-target-wrap hidden>
                    <label for="create-tx-target" class="block text-xs font-semibold mb-1" data-tx-target-label>Dompet Tujuan / Server</label>
                    <select id="create-tx-target" name="target_wallet_id" class="m3-input min-h-10 py-2 text-sm" data-default-server="{{ $defaultServerWalletId ?? '' }}">
                        <option value="">-- Tidak dipilih --</option>
                        @foreach ($wallets as $w)
                            <option value="{{ $w->id }}">{{ $w->name }} (Rp {{ number_format($w->balance, 0, ',', '.') }})</option>
                        @endforeach
                    </select>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div class="field-wrap">
                    <label for="create-tx-amount" class="block text-xs font-semibold mb-1" data-tx-amount-label>Nominal (Rp) <span aria-hidden="true">*</span></label>
                    <input id="create-tx-amount" name="amount" type="number" min="1" required placeholder="25000" inputmode="numeric" class="m3-input min-h-10 py-2 text-sm font-mono-num" data-tx-amount-input>
                </div>

                <div data-tx-cost-wrap hidden>
                    <label for="create-tx-cost" class="block text-xs font-semibold mb-1">Harga Modal Server (Rp)</label>
                    <input id="create-tx-cost" name="cost_amount" type="number" value="0" placeholder="20150" inputmode="numeric" class="m3-input min-h-10 py-2 text-sm font-mono-num" data-tx-cost-input>
                    <div class="text-[11px] text-muted mt-1" data-tx-profit-preview></div>
                </div>
            </div>

            <!-- Optional Split Payment & Customer Debt Section (for Sales) -->
            <details data-tx-split-wrap class="rounded-2xl border border-[var(--outline-variant)] p-3 text-xs" style="background-color: var(--surface-low);">
                <summary class="font-semibold cursor-pointer select-none">Pembayaran Campuran (2 Dompet) atau Hutang / Kasbon (Opsional)</summary>
                <div class="pt-3 space-y-3">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label for="create-tx-debt-amount" class="block text-[11px] font-semibold mb-1">Kurang Bayar / Hutang (Rp)</label>
                            <input id="create-tx-debt-amount" name="debt_amount" type="number" min="0" value="0" inputmode="numeric" class="m3-input min-h-9 py-1.5 text-xs font-mono-num" data-tx-debt-input>
                        </div>
                        <div>
                            <label for="create-tx-debtor" class="block text-[11px] font-semibold mb-1">Nama Penghutang</label>
                            <input id="create-tx-debtor" name="debtor_name" type="text" placeholder="Otomatis masuk daftar hutang (misal: Dimas)" class="m3-input min-h-9 py-1.5 text-xs" data-tx-debtor-input>
                        </div>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label for="create-tx-split-wallet" class="block text-[11px] font-semibold mb-1">Dompet Tambahan Kedua (Jika Split)</label>
                            <select id="create-tx-split-wallet" name="split_wallet_id" class="m3-input min-h-9 py-1.5 text-xs" data-tx-split-wallet>
                                <option value="">-- Hanya 1 Dompet --</option>
                                @foreach ($wallets as $w)
                                    <option value="{{ $w->id }}">{{ $w->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label for="create-tx-split-amount" class="block text-[11px] font-semibold mb-1">Nominal Dompet Kedua (Rp)</label>
                            <input id="create-tx-split-amount" name="split_amount" type="number" min="0" value="0" inputmode="numeric" class="m3-input min-h-9 py-1.5 text-xs font-mono-num" data-tx-split-amount>
                        </div>
                    </div>
                    <div class="text-[11px] text-muted font-mono-num" data-tx-split-summary></div>
                </div>
            </details>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label for="create-tx-category" class="block text-xs font-semibold mb-1">Kategori</label>
                    <select id="create-tx-category" name="category_id" class="m3-input min-h-10 py-2 text-sm">
                        <option value="">-- Tanpa Kategori --</option>
                        @foreach ($categories as $cat)
                            <option value="{{ $cat->id }}">[{{ ucfirst($cat->scope) }}] {{ $cat->name }}</option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label for="create-tx-date" class="block text-xs font-semibold mb-1">Waktu Transaksi</label>
                    <input id="create-tx-date" name="transacted_at" type="datetime-local" value="{{ now()->format('Y-m-d\TH:i') }}" class="m3-input min-h-10 py-2 text-sm font-mono-num">
                </div>
            </div>

            <div>
                <label for="create-tx-notes" class="block text-xs font-semibold mb-1">Catatan Tambahan (Opsional)</label>
                <input id="create-tx-notes" name="notes" type="text" placeholder="Nomor HP pelanggan, keterangan, dll." class="m3-input min-h-10 py-2 text-sm">
            </div>

            <div class="flex justify-end gap-2 pt-2">
                <button type="button" data-close-dialog class="m3-chip px-4">Batal</button>
                <button type="submit" class="m3-btn-primary">Simpan Transaksi</button>
            </div>
        </form>
    </div>
</dialog>
