<dialog id="tx-create-dialog" closedby="any" class="app-dialog" aria-labelledby="tx-create-title">
    <div class="p-5 sm:p-6 space-y-4">
        <div class="flex items-start justify-between gap-3">
            <div>
                <h1 id="tx-create-title" class="text-base font-bold">Catat Transaksi Baru</h1>
                <p class="text-xs text-muted mt-0.5">Langsung tersimpan ke database dan memperbarui saldo dompet terkait.</p>
            </div>
            <form method="dialog">
                <button type="submit" aria-label="Tutup form transaksi" class="m3-icon-btn border border-[var(--outline-variant)]">✕</button>
            </form>
        </div>

        <form method="POST" action="{{ route('transactions.store') }}" class="space-y-3" data-tx-form data-validate-form>
            @csrf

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

            <div class="field-wrap">
                <label for="create-tx-title" class="block text-xs font-semibold mb-1">Keterangan <span aria-hidden="true">*</span></label>
                <input id="create-tx-title" name="title" type="text" required autofocus placeholder="Contoh: Pulsa Tsel 20rb / Makan Siang" class="m3-input min-h-10 py-2 text-sm">
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label for="create-tx-wallet" class="block text-xs font-semibold mb-1" data-tx-wallet-label>Dompet</label>
                    <select id="create-tx-wallet" name="wallet_id" required class="m3-input min-h-10 py-2 text-sm">
                        @foreach ($wallets as $w)
                            <option value="{{ $w->id }}">{{ $w->name }} (Rp {{ number_format($w->balance, 0, ',', '.') }})</option>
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
                    <input id="create-tx-amount" name="amount" type="number" min="1" required placeholder="25000" class="m3-input min-h-10 py-2 text-sm font-mono-num" data-tx-amount-input>
                </div>

                <div data-tx-cost-wrap hidden>
                    <label for="create-tx-cost" class="block text-xs font-semibold mb-1">Harga Modal Server (Rp)</label>
                    <input id="create-tx-cost" name="cost_amount" type="number" min="0" value="0" placeholder="20150" class="m3-input min-h-10 py-2 text-sm font-mono-num" data-tx-cost-input>
                    <div class="text-[11px] text-muted mt-1" data-tx-profit-preview></div>
                </div>
            </div>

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
