<?php

namespace App\Services;

use App\Models\Budget;
use App\Models\Category;
use App\Models\Debt;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

class AiDatabaseToolsService
{
    /** @var list<int> */
    private array $touchedTransactionIds = [];

    /** @var list<string> */
    private array $successfulWriteTools = [];

    /** @var list<string> */
    private array $failedWriteErrors = [];

    public function __construct(
        private readonly LedgerService $ledger,
        private readonly DebtService $debts,
        private readonly ProductImportService $products,
    ) {}

    public function resetTurnTracking(): void
    {
        $this->touchedTransactionIds = [];
        $this->successfulWriteTools = [];
        $this->failedWriteErrors = [];
    }

    /**
     * @return list<string>
     */
    public function getSuccessfulWriteTools(): array
    {
        return $this->successfulWriteTools;
    }

    public function getLastWriteError(): ?string
    {
        if ($this->failedWriteErrors === []) {
            return null;
        }

        return $this->failedWriteErrors[count($this->failedWriteErrors) - 1];
    }

    public function getLastTouchedTransactionId(): ?int
    {
        if ($this->touchedTransactionIds === []) {
            return null;
        }

        return $this->touchedTransactionIds[count($this->touchedTransactionIds) - 1];
    }

    /**
     * Gemini Function Declarations (Read tools always included; Write tools only when $allowWrites is true).
     *
     * @return list<array<string, mixed>>
     */
    public function getDeclarations(bool $allowWrites): array
    {
        $readTools = [
            [
                'name' => 'get_wallets',
                'description' => 'Ambil daftar semua dompet beserta saldo terkini, tipe, alias WA, dan total saldo.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'include_archived' => [
                            'type' => 'BOOLEAN',
                            'description' => 'Set true jika ingin menampilkan dompet yang sudah diarsipkan juga.',
                        ],
                    ],
                ],
            ],
            [
                'name' => 'query_transactions',
                'description' => 'Cari dan filter daftar transaksi dari database beserta ringkasan total nominal, modal, dan laba.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'scope' => ['type' => 'STRING', 'description' => 'Filter ruang: all, pribadi, atau konter.'],
                        'type' => ['type' => 'STRING', 'description' => 'Filter jenis: all, sale, expense, income, transfer, atau adjustment.'],
                        'wallet_name' => ['type' => 'STRING', 'description' => 'Nama atau alias dompet, misal Cash, DANA, BCA.'],
                        'category_name' => ['type' => 'STRING', 'description' => 'Nama kategori (opsional).'],
                        'start_date' => ['type' => 'STRING', 'description' => 'Tanggal mulai format YYYY-MM-DD (opsional).'],
                        'end_date' => ['type' => 'STRING', 'description' => 'Tanggal akhir format YYYY-MM-DD (opsional).'],
                        'search' => ['type' => 'STRING', 'description' => 'Kata kunci keterangan/chat mentah (opsional).'],
                        'limit' => ['type' => 'INTEGER', 'description' => 'Maksimal baris yang dikembalikan (default 20, maks 40).'],
                    ],
                ],
            ],
            [
                'name' => 'get_financial_summary',
                'description' => 'Hitung laporan lengkap pemasukan, pengeluaran, omzet konter, modal terpakai, laba bersih konter, dan pengeluaran per kategori untuk rentang tanggal tertentu.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'start_date' => ['type' => 'STRING', 'description' => 'Tanggal mulai YYYY-MM-DD (default awal bulan ini).'],
                        'end_date' => ['type' => 'STRING', 'description' => 'Tanggal akhir YYYY-MM-DD (default hari ini).'],
                    ],
                ],
            ],
            [
                'name' => 'get_categories_and_budgets',
                'description' => 'Ambil daftar kategori (konter & pribadi) beserta batas anggaran bulanan dan realisasi pemakaiannya.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'month' => ['type' => 'STRING', 'description' => 'Bulan target format YYYY-MM (default bulan berjalan).'],
                    ],
                ],
            ],
            [
                'name' => 'search_products',
                'description' => 'Cari daftar produk pulsa/kuota/PPOB berdasarkan kode server, custom_code, nama produk, atau kategori untuk cek harga modal & harga jual.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'query' => ['type' => 'STRING', 'description' => 'Kata kunci kode atau nama produk (misal S15, t15, Axis, Token PLN).'],
                        'limit' => ['type' => 'INTEGER', 'description' => 'Maksimal hasil (default 15, maks 30).'],
                    ],
                    'required' => ['query'],
                ],
            ],
            [
                'name' => 'list_debts',
                'description' => 'Ambil daftar piutang pelanggan & hutang aktif (belum lunas atau lunas) beserta sisa tagihan.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'status' => ['type' => 'STRING', 'description' => 'open (belum lunas + cicil, default), paid, atau all.'],
                        'debtor_name' => ['type' => 'STRING', 'description' => 'Filter nama penghutang tertentu (opsional).'],
                    ],
                ],
            ],
        ];

        if (! $allowWrites) {
            return $readTools;
        }

        $writeTools = [
            [
                'name' => 'create_transaction',
                'description' => 'Catat transaksi baru ke database (termasuk split bayar multi-dompet dan piutang pelanggan) dan perbarui saldo dompet secara otomatis.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'scope' => ['type' => 'STRING', 'description' => 'Wajib: pribadi atau konter.'],
                        'type' => ['type' => 'STRING', 'description' => 'Wajib: sale, expense, income, atau transfer.'],
                        'title' => ['type' => 'STRING', 'description' => 'Keterangan singkat transaksi.'],
                        'amount' => ['type' => 'INTEGER', 'description' => 'Nominal utama (untuk sale = total harga jual).'],
                        'cost_amount' => ['type' => 'INTEGER', 'description' => 'Harga modal (khusus type sale; selain sale isi 0).'],
                        'product_code' => ['type' => 'STRING', 'description' => 'Kode server atau kode custom produk konter jika transaksi memakai daftar produk (opsional).'],
                        'wallet_name' => ['type' => 'STRING', 'description' => 'Nama/alias dompet utama penerima uang atau pembayar (boleh kosong HANYA jika 100% masuk hutang pelanggan).'],
                        'target_wallet_name' => ['type' => 'STRING', 'description' => 'Dompet tujuan transfer, atau dompet asal modal yang dipotong untuk sale (misal Order Kuota atau DANA).'],
                        'split_payments' => [
                            'type' => 'ARRAY',
                            'description' => 'Rincian jika pembeli bayar gabungan beberapa dompet (misal Cash 15000 + DANA 10000).',
                            'items' => [
                                'type' => 'OBJECT',
                                'properties' => [
                                    'wallet_name' => ['type' => 'STRING'],
                                    'amount' => ['type' => 'INTEGER'],
                                ],
                                'required' => ['wallet_name', 'amount'],
                            ],
                        ],
                        'debt_amount' => ['type' => 'INTEGER', 'description' => 'Nominal yang belum dibayar & dicatat sebagai piutang/hutang (opsional).'],
                        'debtor_name' => ['type' => 'STRING', 'description' => 'Nama penghutang jika debt_amount > 0; otomatis terdaftar walau belum ada di web.'],
                        'category_name' => ['type' => 'STRING', 'description' => 'Nama kategori jika ada yang cocok (opsional).'],
                        'transacted_at' => ['type' => 'STRING', 'description' => 'Waktu transaksi ISO / YYYY-MM-DD HH:MM (opsional, default sekarang).'],
                        'notes' => ['type' => 'STRING', 'description' => 'Catatan tambahan (opsional).'],
                    ],
                    'required' => ['scope', 'type', 'title', 'amount'],
                ],
            ],
            [
                'name' => 'create_debt',
                'description' => 'Catat pinjaman uang tunai/transfer (misal orang pinjam cash dari kita = receivable dan saldo dompet kita langsung berkurang; atau kita pinjam uang dari orang = payable dan saldo dompet bertambah). JANGAN pakai create_transaction untuk pinjaman uang tunai!',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'type' => ['type' => 'STRING', 'description' => 'receivable (orang pinjam uang ke kita) atau payable (kita pinjam uang dari orang).'],
                        'debtor_name' => ['type' => 'STRING', 'description' => 'Nama peminjam / pemberi pinjaman (misal Toso, Bik Mar).'],
                        'amount' => ['type' => 'INTEGER', 'description' => 'Nominal pinjaman dalam rupiah.'],
                        'wallet_name' => ['type' => 'STRING', 'description' => 'Nama/alias dompet asal uang keluar atau tujuan uang masuk (misal Cash, BCA, DANA). WAJIB tanya user dulu jika belum disebut!'],
                        'affect_wallet' => ['type' => 'BOOLEAN', 'description' => 'True (default) untuk memotong/menambah saldo dompet saat ini; set false HANYA jika mencatat hutang lama yang tidak mengubah saldo sekarang.'],
                        'notes' => ['type' => 'STRING', 'description' => 'Keterangan pinjaman (opsional).'],
                    ],
                    'required' => ['type', 'debtor_name', 'amount', 'wallet_name'],
                ],
            ],
            [
                'name' => 'record_debt_payment',
                'description' => 'Catat pembayaran/pelunasan baik piutang pelanggan (receivable -> menambah saldo dompet tujuan) MAUPUN hutang/titipan kita ke orang lain (payable -> memotong saldo dompet pembayar seperti OK/Order Kuota, Cash, DANA). WAJIB pakai tool ini (bukan delete_debt) untuk setiap pelunasan atau cicilan.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'debtor_name' => ['type' => 'STRING', 'description' => 'Nama orang/pelanggan (misal Dimas atau Mbak Maryam).'],
                        'amount' => ['type' => 'INTEGER', 'description' => 'Nominal pembayaran dalam rupiah.'],
                        'wallet_name' => ['type' => 'STRING', 'description' => 'WAJIB diisi dompet penerima (untuk piutang) atau dompet sumber pembayar (untuk hutang/titipan kita, misal OK, Order Kuota, Cash, DANA).'],
                        'type' => ['type' => 'STRING', 'description' => 'Opsional: receivable atau payable jika perlu memperjelas.'],
                        'notes' => ['type' => 'STRING', 'description' => 'Catatan cicilan/pelunasan (opsional).'],
                    ],
                    'required' => ['debtor_name', 'amount', 'wallet_name'],
                ],
            ],
            [
                'name' => 'update_debt',
                'description' => 'Ubah nominal, harga modal terkait, nama penghutang, atau catatan hutang/piutang yang sudah ada TANPA mengubah saldo dompet atau saldo server mana pun. WAJIB dipakai jika user minta edit nominal piutang tanpa ubah saldo.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'debt_id' => ['type' => 'INTEGER', 'description' => 'ID hutang dari list_debts (opsional jika debtor_name unik).'],
                        'debtor_name' => ['type' => 'STRING', 'description' => 'Nama penghutang yang akan diedit (cari dulu via list_debts jika ragu).'],
                        'new_total_amount' => ['type' => 'INTEGER', 'description' => 'Total nominal piutang/hutang terbaru dalam rupiah (opsional).'],
                        'new_cost_amount' => ['type' => 'INTEGER', 'description' => 'Harga modal baru jika piutang terkait transaksi penjualan konter ikut berubah jumlah itemnya (opsional).'],
                        'new_debtor_name' => ['type' => 'STRING', 'description' => 'Nama baru penghutang jika ingin diganti (opsional).'],
                        'notes' => ['type' => 'STRING', 'description' => 'Catatan baru (opsional).'],
                    ],
                ],
            ],
            [
                'name' => 'update_transaction',
                'description' => 'Ubah transaksi yang sudah ada berdasarkan transaction_id, sekaligus menghitung ulang saldo dompet lama dan baru.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'transaction_id' => ['type' => 'INTEGER', 'description' => 'ID transaksi yang akan diubah (cari dulu via query_transactions).'],
                        'scope' => ['type' => 'STRING', 'description' => 'pribadi atau konter (opsional).'],
                        'type' => ['type' => 'STRING', 'description' => 'sale, expense, income, atau transfer (opsional).'],
                        'title' => ['type' => 'STRING', 'description' => 'Keterangan baru (opsional).'],
                        'amount' => ['type' => 'INTEGER', 'description' => 'Nominal/harga jual baru (opsional).'],
                        'cost_amount' => ['type' => 'INTEGER', 'description' => 'Harga modal baru untuk sale (opsional).'],
                        'wallet_name' => ['type' => 'STRING', 'description' => 'Nama/alias dompet utama baru (opsional).'],
                        'target_wallet_name' => ['type' => 'STRING', 'description' => 'Nama/alias dompet target/modal baru (opsional, kirim "-" untuk mengosongkan).'],
                        'category_name' => ['type' => 'STRING', 'description' => 'Nama kategori baru (opsional).'],
                        'notes' => ['type' => 'STRING', 'description' => 'Catatan baru (opsional).'],
                    ],
                    'required' => ['transaction_id'],
                ],
            ],
            [
                'name' => 'delete_transaction',
                'description' => 'Hapus 1 transaksi tertentu berdasarkan transaction_id dan mengembalikan mutasi saldonya ke dompet terkait.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'transaction_id' => ['type' => 'INTEGER', 'description' => 'ID transaksi yang akan dihapus (cari dulu via query_transactions).'],
                    ],
                    'required' => ['transaction_id'],
                ],
            ],
            [
                'name' => 'delete_debt',
                'description' => 'HANYA untuk membatalkan/menghapus catatan hutang/piutang yang salah input berdasarkan debt_id. DILARANG KERAS dipakai untuk melunasi atau membayar hutang/titipan (gunakan record_debt_payment).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'debt_id' => ['type' => 'INTEGER', 'description' => 'ID hutang dari list_debts.'],
                    ],
                    'required' => ['debt_id'],
                ],
            ],
            [
                'name' => 'reset_financial_data',
                'description' => 'Hapus massal seluruh riwayat transaksi dan/atau seluruh catatan hutang piutang, sekaligus mereset saldo semua dompet aktif ke nominal tertentu dalam 1 langkah (tanpa menghapus daftar dompet/kategori/produk). WAJIB minta konfirmasi user dulu sebelum memanggil tool ini.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'clear_transactions' => ['type' => 'BOOLEAN', 'description' => 'True untuk menghapus seluruh riwayat transaksi user.'],
                        'clear_debts' => ['type' => 'BOOLEAN', 'description' => 'True untuk menghapus seluruh catatan hutang & piutang user.'],
                        'reset_wallets_balance' => ['type' => 'INTEGER', 'description' => 'Jika diisi (misal 0 atau 100000), seluruh dompet aktif direset ke nominal ini dalam rupiah.'],
                        'confirm' => ['type' => 'BOOLEAN', 'description' => 'Wajib true setelah user menyetujui tindakan ini.'],
                    ],
                    'required' => ['confirm'],
                ],
            ],
            [
                'name' => 'update_product',
                'description' => 'Ubah harga jual, harga modal, kode singkat custom, atau nama produk di katalog daftar harga konter.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'product_code' => ['type' => 'STRING', 'description' => 'Kode server atau kode custom produk saat ini (cari dulu via search_products jika belum pasti).'],
                        'sell_price' => ['type' => 'INTEGER', 'description' => 'Harga jual baru dalam rupiah (opsional, >= 0).'],
                        'cost_price' => ['type' => 'INTEGER', 'description' => 'Harga modal baru dalam rupiah (opsional).'],
                        'custom_code' => ['type' => 'STRING', 'description' => 'Kode singkat custom baru (opsional, huruf/angka tanpa spasi, kirim "-" untuk hapus kode custom).'],
                        'name' => ['type' => 'STRING', 'description' => 'Nama produk baru (opsional).'],
                    ],
                    'required' => ['product_code'],
                ],
            ],
            [
                'name' => 'batch_update_products',
                'description' => 'Ubah harga jual atau kode custom beberapa produk sekaligus dalam 1 panggilan (hemat kuota & cepat).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'items' => [
                            'type' => 'ARRAY',
                            'description' => 'Daftar produk yang akan diubah.',
                            'items' => [
                                'type' => 'OBJECT',
                                'properties' => [
                                    'product_code' => ['type' => 'STRING', 'description' => 'Kode server/custom produk saat ini.'],
                                    'sell_price' => ['type' => 'INTEGER', 'description' => 'Harga jual baru (opsional).'],
                                    'custom_code' => ['type' => 'STRING', 'description' => 'Kode custom baru (opsional).'],
                                ],
                                'required' => ['product_code'],
                            ],
                        ],
                    ],
                    'required' => ['items'],
                ],
            ],
            [
                'name' => 'bulk_update_product_prices',
                'description' => 'Atur harga jual massal untuk satu kategori produk (atau semua kategori) berdasarkan modal ATAU nominal angka produk (misal untung 5k dari nominal pulsa mulai 60rb ke atas).',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'category_group' => ['type' => 'STRING', 'description' => 'Nama kategori operator (misal Axis, Telkomsel, Indosat) atau "__ALL__" untuk semua kategori.'],
                        'markup_amount' => ['type' => 'INTEGER', 'description' => 'Tambahan nominal keuntungan dalam rupiah (misal 2000 atau 5000).'],
                        'base_on' => ['type' => 'STRING', 'description' => 'cost_price (dari harga modal, default) atau nominal (dari nominal pulsa/produk di nama seperti 60.000 + markup).'],
                        'min_base' => ['type' => 'INTEGER', 'description' => 'Batas minimum nilai modal/nominal yang ikut diubah (opsional, misal 60000 untuk pulsa 60k ke atas).'],
                        'max_base' => ['type' => 'INTEGER', 'description' => 'Batas maksimum nilai modal/nominal (opsional).'],
                        'round_to' => ['type' => 'INTEGER', 'description' => 'Pembulatan ke atas: 0 (tanpa), 500, atau 1000.'],
                        'only_unpriced' => ['type' => 'BOOLEAN', 'description' => 'True = hanya produk yang harga jualnya masih kosong; false = timpa harga jual produk yang cocok.'],
                    ],
                    'required' => ['category_group', 'markup_amount'],
                ],
            ],
            [
                'name' => 'adjust_wallet_balance',
                'description' => 'Opname saldo akhir atau tambah/kurangi saldo suatu dompet secara non-arus-kas (tanpa dihitung pemasukan, omzet, laba, atau pengeluaran). Gunakan delta untuk menambah/mengurangi nominal tertentu (contoh +1050000 atau -50000), atau actual_balance untuk menyamakan ke saldo fisik total.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'wallet_name' => ['type' => 'STRING', 'description' => 'Nama atau alias dompet.'],
                        'actual_balance' => ['type' => 'INTEGER', 'description' => 'Saldo akhir terbaru dalam rupiah (opsional jika delta diisi).'],
                        'delta' => ['type' => 'INTEGER', 'description' => 'Selisih perubahan saldo (+/- rupiah), misal +1050000 untuk tambah saldo tanpa laba (opsional jika actual_balance diisi).'],
                        'notes' => ['type' => 'STRING', 'description' => 'Alasan penyesuaian (opsional).'],
                    ],
                    'required' => ['wallet_name'],
                ],
            ],
            [
                'name' => 'manage_wallet',
                'description' => 'Tambah dompet baru, ubah nama/alias dompet, atau arsipkan dompet.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'action' => ['type' => 'STRING', 'description' => 'create, update, atau archive.'],
                        'wallet_name' => ['type' => 'STRING', 'description' => 'Nama dompet yang ingin dibuat atau dicari.'],
                        'new_name' => ['type' => 'STRING', 'description' => 'Nama baru (khusus update).'],
                        'type' => ['type' => 'STRING', 'description' => 'bank, ewallet, cash, server_pulsa, atau savings.'],
                        'initial_balance' => ['type' => 'INTEGER', 'description' => 'Saldo awal untuk action create.'],
                        'aliases' => [
                            'type' => 'ARRAY',
                            'items' => ['type' => 'STRING'],
                            'description' => 'Daftar kata kunci alias WA.',
                        ],
                        'is_server_balance' => ['type' => 'BOOLEAN', 'description' => 'True jika dompet ini adalah saldo server pulsa.'],
                    ],
                    'required' => ['action', 'wallet_name'],
                ],
            ],
            [
                'name' => 'manage_category_or_budget',
                'description' => 'Buat kategori baru atau atur batas anggaran bulanan untuk kategori tertentu.',
                'parameters' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'action' => ['type' => 'STRING', 'description' => 'create_category atau set_budget.'],
                        'name' => ['type' => 'STRING', 'description' => 'Nama kategori.'],
                        'scope' => ['type' => 'STRING', 'description' => 'pribadi atau konter (untuk create_category).'],
                        'type' => ['type' => 'STRING', 'description' => 'expense, income, sale, atau transfer (untuk create_category).'],
                        'keywords' => [
                            'type' => 'ARRAY',
                            'items' => ['type' => 'STRING'],
                            'description' => 'Kata kunci WA untuk create_category.',
                        ],
                        'month' => ['type' => 'STRING', 'description' => 'Bulan anggaran YYYY-MM untuk set_budget (default bulan ini).'],
                        'limit_amount' => ['type' => 'INTEGER', 'description' => 'Nominal batas anggaran untuk set_budget.'],
                    ],
                    'required' => ['action', 'name'],
                ],
            ],
        ];

        return array_merge($readTools, $writeTools);
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function execute(User $user, string $name, array $args, bool $allowWrites, string $rawMessage = ''): array
    {
        $writeTools = [
            'create_transaction',
            'create_debt',
            'update_debt',
            'update_transaction',
            'delete_transaction',
            'delete_debt',
            'reset_financial_data',
            'update_product',
            'batch_update_products',
            'bulk_update_product_prices',
            'adjust_wallet_balance',
            'manage_wallet',
            'manage_category_or_budget',
            'record_debt_payment',
        ];

        if (in_array($name, $writeTools, true) && ! $allowWrites) {
            return [
                'ok' => false,
                'error' => 'Aksi ditolak: saat ini Bot dalam Mode Chatbot Biasa (hanya baca). Minta user mengaktifkan Mode Manajemen Keuangan (/mode keuangan) untuk mengubah data.',
            ];
        }

        try {
            $result = match ($name) {
                'get_wallets' => $this->toolGetWallets($user, (bool) ($args['include_archived'] ?? false)),
                'query_transactions' => $this->toolQueryTransactions($user, $args),
                'get_financial_summary' => $this->toolGetFinancialSummary($user, $args),
                'get_categories_and_budgets' => $this->toolGetCategoriesAndBudgets($user, (string) ($args['month'] ?? '')),
                'search_products' => $this->toolSearchProducts($user, $args),
                'list_debts' => $this->toolListDebts($user, $args),
                'create_transaction' => $this->toolCreateTransaction($user, $args, $rawMessage),
                'create_debt' => $this->toolCreateDebt($user, $args),
                'record_debt_payment' => $this->toolRecordDebtPayment($user, $args),
                'update_debt' => $this->toolUpdateDebt($user, $args),
                'update_transaction' => $this->toolUpdateTransaction($user, $args),
                'delete_transaction' => $this->toolDeleteTransaction($user, (int) ($args['transaction_id'] ?? 0)),
                'delete_debt' => $this->toolDeleteDebt($user, (int) ($args['debt_id'] ?? 0)),
                'reset_financial_data' => $this->toolResetFinancialData($user, $args),
                'update_product' => $this->toolUpdateProduct($user, $args),
                'batch_update_products' => $this->toolBatchUpdateProducts($user, $args),
                'bulk_update_product_prices' => $this->toolBulkUpdateProductPrices($user, $args),
                'adjust_wallet_balance' => $this->toolAdjustWalletBalance($user, $args),
                'manage_wallet' => $this->toolManageWallet($user, $args),
                'manage_category_or_budget' => $this->toolManageCategoryOrBudget($user, $args),
                default => ['ok' => false, 'error' => "Tool '{$name}' tidak dikenal."],
            };
        } catch (Throwable $e) {
            $result = ['ok' => false, 'error' => $e->getMessage()];
        }

        if (in_array($name, $writeTools, true)) {
            if (($result['ok'] ?? false) === true) {
                $this->successfulWriteTools[] = $name;
            } else {
                $this->failedWriteErrors[] = (string) ($result['error'] ?? 'Operasi gagal.');
            }
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function toolGetWallets(User $user, bool $includeArchived): array
    {
        $query = $user->wallets();
        if (! $includeArchived) {
            $query->where('is_active', true);
        }

        $wallets = $query->get();

        return [
            'ok' => true,
            'total_active_balance' => (int) $wallets->where('is_active', true)->sum('balance'),
            'total_server_balance' => (int) $wallets->where('is_active', true)->where('is_server_balance', true)->sum('balance'),
            'wallets' => $wallets->map(fn (Wallet $w) => [
                'id' => $w->id,
                'name' => $w->name,
                'type' => $w->type,
                'balance' => $w->balance,
                'aliases' => $w->aliases ?? [],
                'is_server_balance' => $w->is_server_balance,
                'is_active' => $w->is_active,
            ])->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function toolQueryTransactions(User $user, array $args): array
    {
        $query = Transaction::query()
            ->where('user_id', $user->id)
            ->with(['wallet', 'targetWallet', 'category']);

        $scope = (string) ($args['scope'] ?? 'all');
        if (in_array($scope, ['pribadi', 'konter'], true)) {
            $query->where('scope', $scope);
        }

        $type = (string) ($args['type'] ?? 'all');
        if (in_array($type, ['sale', 'expense', 'income', 'transfer', 'adjustment', 'debt_payment'], true)) {
            $query->where('type', $type);
        }

        if (! empty($args['wallet_name'])) {
            $wallet = $this->findWalletByNameOrAlias($user, (string) $args['wallet_name']);
            if ($wallet) {
                $query->where(fn (Builder $q) => $q->where('wallet_id', $wallet->id)->orWhere('target_wallet_id', $wallet->id));
            }
        }

        if (! empty($args['category_name'])) {
            $cat = $this->findCategoryByName($user, (string) $args['category_name']);
            if ($cat) {
                $query->where('category_id', $cat->id);
            }
        }

        if (! empty($args['start_date'])) {
            $query->where('transacted_at', '>=', CarbonImmutable::parse((string) $args['start_date'])->startOfDay());
        }

        if (! empty($args['end_date'])) {
            $query->where('transacted_at', '<=', CarbonImmutable::parse((string) $args['end_date'])->endOfDay());
        }

        if (! empty($args['search'])) {
            $term = '%'.trim((string) $args['search']).'%';
            $query->where(fn (Builder $q) => $q->where('title', 'like', $term)
                ->orWhere('raw_message', 'like', $term)
                ->orWhere('notes', 'like', $term));
        }

        $allMatching = (clone $query)->get(['id', 'type', 'amount', 'cost_amount']);
        $limit = min(40, max(1, (int) ($args['limit'] ?? 20)));

        $items = $query->latest('transacted_at')->latest('id')->limit($limit)->get();

        return [
            'ok' => true,
            'total_matched' => $allMatching->count(),
            'summary' => [
                'total_in_or_omzet' => (int) $allMatching->whereIn('type', ['income', 'sale'])->sum('amount'),
                'total_expense' => (int) $allMatching->where('type', 'expense')->sum('amount'),
                'total_sale_cost' => (int) $allMatching->where('type', 'sale')->sum('cost_amount'),
                'total_sale_profit' => (int) $allMatching->where('type', 'sale')->sum(fn ($t) => (int) $t->amount - (int) $t->cost_amount),
            ],
            'transactions' => $items->map(fn (Transaction $t) => [
                'id' => $t->id,
                'transacted_at' => $t->transacted_at->format('Y-m-d H:i'),
                'scope' => $t->scope,
                'type' => $t->type,
                'title' => $t->title,
                'amount' => $t->amount,
                'balance_delta' => $t->balance_delta,
                'cost_amount' => $t->cost_amount,
                'profit' => $t->profitAmount(),
                'wallet' => $t->wallet?->name,
                'target_wallet' => $t->targetWallet?->name,
                'category' => $t->category?->name,
                'source' => $t->source,
                'raw_message' => $t->raw_message,
                'notes' => $t->notes,
            ])->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function toolGetFinancialSummary(User $user, array $args): array
    {
        $now = CarbonImmutable::now();
        $start = ! empty($args['start_date'])
            ? CarbonImmutable::parse((string) $args['start_date'])->startOfDay()
            : $now->startOfMonth();
        $end = ! empty($args['end_date'])
            ? CarbonImmutable::parse((string) $args['end_date'])->endOfDay()
            : $now->endOfDay();

        $rows = $user->transactions()
            ->with(['category', 'debt'])
            ->whereBetween('transacted_at', [$start, $end])
            ->get();

        $konterOmzet = (int) $rows->where('scope', 'konter')->whereIn('type', ['sale', 'income'])->sum('amount');
        $konterModal = (int) $rows->where('type', 'sale')->sum('cost_amount');
        $konterRealizedSaleProfit = (int) $rows->where('type', 'sale')->sum(fn (Transaction $t) => $t->realizedProfitAmount());
        $konterPendingDebtProfit = (int) $rows->where('type', 'sale')->sum(fn (Transaction $t) => $t->pendingDebtProfitAmount());
        $konterIncomeOther = (int) $rows->where('scope', 'konter')->where('type', 'income')->sum('amount');
        $konterExpense = (int) $rows->where('scope', 'konter')->where('type', 'expense')->sum('amount');
        $konterNetProfit = $konterRealizedSaleProfit + $konterIncomeOther - $konterExpense;

        $pribadiIncome = (int) $rows->where('scope', 'pribadi')->where('type', 'income')->sum('amount');
        $pribadiExpense = (int) $rows->where('scope', 'pribadi')->where('type', 'expense')->sum('amount');
        $receivablePaidPeriod = (int) $user->debtPayments()
            ->whereBetween('paid_at', [$start, $end])
            ->whereHas('debt', fn (Builder $q) => $q->where('type', 'receivable'))
            ->sum('amount');
        $payablePaidPeriod = (int) $user->debtPayments()
            ->whereBetween('paid_at', [$start, $end])
            ->whereHas('debt', fn (Builder $q) => $q->where('type', 'payable'))
            ->sum('amount');

        $byCategory = $rows->where('type', 'expense')
            ->groupBy(fn (Transaction $t) => ($t->category?->name ?? 'Tanpa Kategori')." ({$t->scope})")
            ->map(fn ($group) => [
                'count' => $group->count(),
                'total' => (int) $group->sum('amount'),
            ])
            ->sortByDesc('total')
            ->all();

        return [
            'ok' => true,
            'period' => [
                'start' => $start->format('Y-m-d'),
                'end' => $end->format('Y-m-d'),
                'transaction_count' => $rows->count(),
            ],
            'konter' => [
                'omzet_penjualan' => $konterOmzet,
                'modal_terpakai' => $konterModal,
                'laba_kotor_penjualan_lunas' => $konterRealizedSaleProfit,
                'potensi_laba_masih_piutang' => $konterPendingDebtProfit,
                'jasa_admin_lain' => $konterIncomeOther,
                'biaya_operasional' => $konterExpense,
                'laba_bersih' => $konterNetProfit,
                'total_laba_jika_piutang_lunas' => $konterNetProfit + $konterPendingDebtProfit,
            ],
            'pribadi' => [
                'pemasukan' => $pribadiIncome,
                'pengeluaran' => $pribadiExpense,
            ],
            'arus_hutang_piutang' => [
                'pelunasan_piutang_masuk' => $receivablePaidPeriod,
                'pembayaran_hutang_keluar' => $payablePaidPeriod,
            ],
            'pengeluaran_per_kategori' => $byCategory,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function toolGetCategoriesAndBudgets(User $user, string $month): array
    {
        $monthKey = preg_match('/^\d{4}-\d{2}$/', $month) ? $month : CarbonImmutable::now()->format('Y-m');
        $start = CarbonImmutable::createFromFormat('Y-m', $monthKey)->startOfMonth();
        $end = $start->endOfMonth();

        $spentByCategory = $user->transactions()
            ->where('type', 'expense')
            ->whereBetween('transacted_at', [$start, $end])
            ->selectRaw('category_id, COALESCE(SUM(amount), 0) as total_spent')
            ->groupBy('category_id')
            ->pluck('total_spent', 'category_id');

        $categories = $user->categories()->get();
        $budgets = $user->budgets()->with('category')->where('month', $monthKey)->get();

        return [
            'ok' => true,
            'month' => $monthKey,
            'categories' => $categories->map(fn (Category $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'scope' => $c->scope,
                'type' => $c->type,
                'keywords' => $c->keywords ?? [],
            ])->values()->all(),
            'budgets' => $budgets->map(function (Budget $b) use ($spentByCategory) {
                $spent = (int) ($spentByCategory[$b->category_id] ?? 0);

                return [
                    'id' => $b->id,
                    'category' => $b->category?->name,
                    'limit_amount' => $b->limit_amount,
                    'spent_amount' => $spent,
                    'remaining_amount' => $b->limit_amount - $spent,
                ];
            })->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function toolCreateTransaction(User $user, array $args, string $rawMessage): array
    {
        $product = null;
        if (! empty($args['product_code'])) {
            $product = $this->products->findByCode($user, (string) $args['product_code']);
        }

        $splitPayments = [];
        if (is_array($args['split_payments'] ?? null)) {
            foreach ($args['split_payments'] as $item) {
                $w = $this->findWalletByNameOrAlias($user, (string) ($item['wallet_name'] ?? ''));
                $pAmt = (int) ($item['amount'] ?? 0);
                if (! $w) {
                    return ['ok' => false, 'error' => 'Dompet split "'.($item['wallet_name'] ?? '').'" tidak ditemukan.'];
                }
                if ($pAmt > 0) {
                    $splitPayments[] = ['wallet_id' => $w->id, 'amount' => $pAmt];
                }
            }
        }

        $type = in_array($args['type'] ?? '', ['sale', 'expense', 'income', 'transfer'], true) ? $args['type'] : 'expense';
        $debtAmount = max(0, (int) ($args['debt_amount'] ?? 0));
        $debtorName = trim((string) ($args['debtor_name'] ?? ''));

        if ($debtAmount > 0 && $type !== 'sale') {
            return [
                'ok' => false,
                'error' => 'Untuk pinjaman uang tunai / kasbon tanpa penjualan pulsa, WAJIB gunakan tool create_debt agar saldo dompet terpotong/bertambah dengan benar.',
            ];
        }

        $rawAmount = isset($args['amount']) ? (int) $args['amount'] : 0;
        if ($rawAmount <= 0 && $product !== null && $product->sell_price !== null) {
            $rawAmount = (int) $product->sell_price;
        }
        if ($rawAmount <= 0) {
            return ['ok' => false, 'error' => 'Nominal / harga jual (amount) belum diketahui. Tanya harga jualnya ke user terlebih dahulu.'];
        }
        $amount = $rawAmount;

        $costAmount = isset($args['cost_amount'])
            ? (int) $args['cost_amount']
            : ($type === 'sale' && $product !== null ? (int) $product->cost_price : 0);

        // Guardrail: never silently record a manual sale with cost_amount = 0 unless backed by a 0-cost/cashback catalog product
        if ($type === 'sale' && $product === null && $costAmount <= 0) {
            return [
                'ok' => false,
                'error' => 'Penjualan konter (type="sale") wajib memiliki harga modal (cost_amount > 0) atau product_code yang valid. Jika modal belum disebut user, tanya user berapa modalnya atau kode produknya.',
            ];
        }

        $wallet = null;
        if (! empty($args['wallet_name'])) {
            $wallet = $this->findWalletByNameOrAlias($user, (string) $args['wallet_name']);
            if (! $wallet) {
                return ['ok' => false, 'error' => 'Dompet "'.$args['wallet_name'].'" tidak ditemukan.'];
            }
        } elseif ($splitPayments === [] && $debtAmount < $amount) {
            return ['ok' => false, 'error' => 'Dompet penerima/pembayar wajib disebutkan kecuali seluruhnya masuk hutang pelanggan.'];
        }

        $targetWallet = null;
        if (! empty($args['target_wallet_name'])) {
            $targetWallet = $this->findWalletByNameOrAlias($user, (string) $args['target_wallet_name']);
            if (! $targetWallet) {
                return ['ok' => false, 'error' => 'Dompet tujuan/modal "'.$args['target_wallet_name'].'" tidak ditemukan.'];
            }
        } elseif ($type === 'sale') {
            $targetWallet = $user->whatsappSetting?->defaultServerWallet
                ?? $user->wallets()->where('is_active', true)->where('is_server_balance', true)->first();
        }

        $category = ! empty($args['category_name'])
            ? $this->findCategoryByName($user, (string) $args['category_name'])
            : null;

        $tx = $this->ledger->recordTransaction($user, [
            'scope' => in_array($args['scope'] ?? '', ['pribadi', 'konter'], true) ? $args['scope'] : 'pribadi',
            'type' => $type,
            'wallet_id' => $wallet?->id,
            'target_wallet_id' => $targetWallet?->id,
            'category_id' => $category?->id,
            'product_id' => $product?->id,
            'title' => (string) $args['title'],
            'amount' => $amount,
            'cost_amount' => $costAmount,
            'debt_amount' => $debtAmount,
            'debtor_name' => $debtorName,
            'payments' => $splitPayments,
            'source' => 'wa_ai',
            'raw_message' => $rawMessage !== '' ? $rawMessage : null,
            'notes' => $args['notes'] ?? null,
            'transacted_at' => $args['transacted_at'] ?? null,
        ]);

        $this->touchedTransactionIds[] = $tx->id;

        return [
            'ok' => true,
            'transaction_id' => $tx->id,
            'title' => $tx->title,
            'amount' => $tx->amount,
            'cost_amount' => $tx->cost_amount,
            'debt_amount' => $tx->debt_amount,
            'debtor_name' => $tx->debt?->debtor_name,
            'profit' => $tx->profitAmount(),
            'wallet_balance_after' => $tx->wallet?->balance,
            'target_wallet_balance_after' => $tx->targetWallet?->balance,
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function toolSearchProducts(User $user, array $args): array
    {
        $q = trim((string) ($args['query'] ?? ''));
        $limit = min(30, max(1, (int) ($args['limit'] ?? 15)));

        $items = Product::where('user_id', $user->id)
            ->where('is_active', true)
            ->when($q !== '', function (Builder $builder) use ($q): void {
                $like = '%'.$q.'%';
                $builder->where(function (Builder $sub) use ($like): void {
                    $sub->where('server_code', 'like', $like)
                        ->orWhere('custom_code', 'like', $like)
                        ->orWhere('name', 'like', $like)
                        ->orWhere('category_group', 'like', $like);
                });
            })
            ->orderByRaw('CASE WHEN LOWER(custom_code) = ? OR LOWER(server_code) = ? THEN 0 ELSE 1 END', [mb_strtolower($q), mb_strtolower($q)])
            ->orderBy('server_code')
            ->limit($limit)
            ->get();

        return [
            'ok' => true,
            'count' => $items->count(),
            'products' => $items->map(fn (Product $p) => [
                'id' => $p->id,
                'server_code' => $p->server_code,
                'custom_code' => $p->custom_code,
                'category_group' => $p->category_group,
                'name' => $p->name,
                'cost_price' => $p->cost_price,
                'sell_price' => $p->sell_price,
                'margin' => $p->marginAmount(),
            ])->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function toolListDebts(User $user, array $args): array
    {
        $status = (string) ($args['status'] ?? 'open');
        $debtorFilter = trim((string) ($args['debtor_name'] ?? ''));

        $query = Debt::where('user_id', $user->id);
        if ($status === 'open') {
            $query->whereIn('status', ['unpaid', 'partial'])->where('remaining_amount', '>', 0);
        } elseif ($status === 'paid') {
            $query->where('status', 'paid');
        }

        if ($debtorFilter !== '') {
            $query->where('normalized_name', 'like', '%'.DebtService::normalizeName($debtorFilter).'%');
        }

        $items = $query->with('wallet')->orderBy('status')->orderByDesc('created_at')->limit(40)->get();

        return [
            'ok' => true,
            'total_receivable_open' => (int) Debt::where('user_id', $user->id)->where('type', 'receivable')->whereIn('status', ['unpaid', 'partial'])->sum('remaining_amount'),
            'total_payable_open' => (int) Debt::where('user_id', $user->id)->where('type', 'payable')->whereIn('status', ['unpaid', 'partial'])->sum('remaining_amount'),
            'debts' => $items->map(fn (Debt $d) => [
                'id' => $d->id,
                'type' => $d->type,
                'debtor_name' => $d->debtor_name,
                'total_amount' => $d->total_amount,
                'paid_amount' => $d->paid_amount,
                'remaining_amount' => $d->remaining_amount,
                'status' => $d->status,
                'wallet_name' => $d->wallet?->name,
                'wallet_impact' => $d->wallet_impact,
                'transaction_id' => $d->transaction_id,
                'notes' => $d->notes,
                'created_at' => $d->created_at->format('Y-m-d H:i'),
            ])->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function toolCreateDebt(User $user, array $args): array
    {
        $affectWallet = array_key_exists('affect_wallet', $args) && $args['affect_wallet'] !== null
            ? (bool) $args['affect_wallet']
            : true;

        $walletName = trim((string) ($args['wallet_name'] ?? ''));
        $wallet = null;

        if ($affectWallet) {
            if ($walletName === '') {
                return ['ok' => false, 'error' => 'Dompet asal/tujuan uang wajib disebutkan. Tanya user dulu uang ini keluar/masuk dari dompet mana (misal Cash, DANA, atau BCA).'];
            }
            $wallet = $this->findWalletByNameOrAlias($user, $walletName);
            if (! $wallet) {
                return ['ok' => false, 'error' => "Dompet \"{$walletName}\" tidak ditemukan."];
            }
        } elseif ($walletName !== '') {
            $wallet = $this->findWalletByNameOrAlias($user, $walletName);
        }

        $walletBalanceBefore = $wallet?->balance;

        $debt = $this->debts->createStandaloneDebt($user, [
            'type' => ($args['type'] ?? 'receivable') === 'payable' ? 'payable' : 'receivable',
            'debtor_name' => (string) ($args['debtor_name'] ?? ''),
            'total_amount' => (int) ($args['amount'] ?? 0),
            'wallet_id' => $wallet?->id,
            'affect_wallet' => $affectWallet,
            'notes' => $args['notes'] ?? null,
        ]);

        return [
            'ok' => true,
            'debt_id' => $debt->id,
            'type' => $debt->type,
            'debtor_name' => $debt->debtor_name,
            'amount' => $debt->total_amount,
            'wallet_name' => $wallet?->name,
            'wallet_impact' => $debt->wallet_impact,
            'wallet_balance_before' => $walletBalanceBefore,
            'wallet_balance_after' => $wallet?->fresh()?->balance,
            'total_receivable_open' => (int) Debt::where('user_id', $user->id)->where('type', 'receivable')->whereIn('status', ['unpaid', 'partial'])->sum('remaining_amount'),
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function toolRecordDebtPayment(User $user, array $args): array
    {
        $walletName = trim((string) ($args['wallet_name'] ?? ''));
        if ($walletName === '') {
            return ['ok' => false, 'error' => 'Dompet penerima/pembayar belum disebutkan. Tanya user dulu memakai dompet mana (misal Cash, OK/Order Kuota, DANA, atau BCA).'];
        }

        $wallet = $this->findWalletByNameOrAlias($user, $walletName);
        if (! $wallet) {
            return ['ok' => false, 'error' => 'Dompet "'.$walletName.'" tidak ditemukan.'];
        }

        $debtType = in_array($args['type'] ?? '', ['receivable', 'payable'], true)
            ? (string) $args['type']
            : null;

        $res = $this->debts->recordPaymentByName(
            user: $user,
            debtorQuery: (string) ($args['debtor_name'] ?? ''),
            amount: (int) ($args['amount'] ?? 0),
            wallet: $wallet,
            type: $debtType,
            notes: $args['notes'] ?? null,
            source: 'wa_ai',
            rawMessage: null,
        );

        if (! empty($res['transaction_id'])) {
            $this->touchedTransactionIds[] = (int) $res['transaction_id'];
        }

        return ['ok' => true] + $res + [
            'wallet_balance_after' => $wallet->fresh()?->balance,
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function toolUpdateTransaction(User $user, array $args): array
    {
        $tx = Transaction::where('user_id', $user->id)->with(['debt', 'payments'])->find((int) ($args['transaction_id'] ?? 0));
        if (! $tx) {
            return ['ok' => false, 'error' => 'Transaksi tidak ditemukan.'];
        }
        if ($tx->type === 'adjustment') {
            return ['ok' => false, 'error' => 'Catatan penyesuaian saldo (opname) tidak dapat diubah; gunakan adjust_wallet_balance atau hapus transaksi ini.'];
        }

        $walletId = $tx->wallet_id;
        if (! empty($args['wallet_name'])) {
            $w = $this->findWalletByNameOrAlias($user, (string) $args['wallet_name']);
            if (! $w) {
                return ['ok' => false, 'error' => 'Dompet "'.$args['wallet_name'].'" tidak ditemukan.'];
            }
            $walletId = $w->id;
        }

        $targetWalletId = $tx->target_wallet_id;
        if (array_key_exists('target_wallet_name', $args) && $args['target_wallet_name'] !== null) {
            $twName = trim((string) $args['target_wallet_name']);
            if ($twName === '' || $twName === '-') {
                $targetWalletId = null;
            } else {
                $tw = $this->findWalletByNameOrAlias($user, $twName);
                if (! $tw) {
                    return ['ok' => false, 'error' => 'Dompet target/modal "'.$twName.'" tidak ditemukan.'];
                }
                $targetWalletId = $tw->id;
            }
        }

        $categoryId = $tx->category_id;
        if (! empty($args['category_name'])) {
            $cat = $this->findCategoryByName($user, (string) $args['category_name']);
            if ($cat) {
                $categoryId = $cat->id;
            }
        }

        $payload = [
            'scope' => $args['scope'] ?? $tx->scope,
            'type' => $args['type'] ?? $tx->type,
            'wallet_id' => $walletId,
            'target_wallet_id' => $targetWalletId,
            'category_id' => $categoryId,
            'title' => $args['title'] ?? $tx->title,
            'amount' => $args['amount'] ?? $tx->amount,
            'cost_amount' => $args['cost_amount'] ?? $tx->cost_amount,
            'debt_amount' => $args['debt_amount'] ?? $tx->debt_amount,
            'debtor_name' => $args['debtor_name'] ?? $tx->debt?->debtor_name,
            'notes' => $args['notes'] ?? $tx->notes,
        ];
        if (empty($args['wallet_name']) && $tx->payments->isNotEmpty()) {
            $payload['payments'] = $tx->payments->map(fn ($p) => [
                'wallet_id' => $p->wallet_id,
                'amount' => $p->amount,
            ])->all();
        }

        $updated = $this->ledger->updateTransaction($user, $tx, $payload);

        $this->touchedTransactionIds[] = $updated->id;

        return [
            'ok' => true,
            'transaction_id' => $updated->id,
            'title' => $updated->title,
            'amount' => $updated->amount,
            'cost_amount' => $updated->cost_amount,
            'wallet_balance_after' => $updated->wallet?->balance,
            'target_wallet_balance_after' => $updated->targetWallet?->balance,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function toolDeleteTransaction(User $user, int $transactionId): array
    {
        $tx = Transaction::where('user_id', $user->id)->find($transactionId);
        if (! $tx) {
            return ['ok' => false, 'error' => "Transaksi #{$transactionId} tidak ditemukan."];
        }

        $title = $tx->title;
        $amount = $tx->amount;
        $this->ledger->deleteTransaction($user, $tx);

        return [
            'ok' => true,
            'deleted_id' => $transactionId,
            'deleted_title' => $title,
            'reverted_amount' => $amount,
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function toolUpdateDebt(User $user, array $args): array
    {
        $debtId = (int) ($args['debt_id'] ?? 0);
        $debtorName = trim((string) ($args['debtor_name'] ?? ''));

        $debt = null;
        if ($debtId > 0) {
            $debt = Debt::where('user_id', $user->id)->find($debtId);
        } elseif ($debtorName !== '') {
            $norm = DebtService::normalizeName($debtorName);
            $matches = Debt::where('user_id', $user->id)
                ->whereIn('status', ['unpaid', 'partial'])
                ->where('normalized_name', $norm)
                ->get();

            if ($matches->isEmpty()) {
                $matches = Debt::where('user_id', $user->id)
                    ->whereIn('status', ['unpaid', 'partial'])
                    ->where('debtor_name', 'like', "%{$debtorName}%")
                    ->get();
            }

            if ($matches->count() > 1) {
                return [
                    'ok' => false,
                    'ambiguous' => true,
                    'error' => "Ada {$matches->count()} catatan piutang/hutang aktif atas nama \"{$debtorName}\". Tanyakan ke user atau pilih debt_id spesifik.",
                    'matches' => $matches->map(fn (Debt $d) => [
                        'debt_id' => $d->id,
                        'debtor_name' => $d->debtor_name,
                        'remaining_amount' => $d->remaining_amount,
                        'notes' => $d->notes,
                    ])->values()->all(),
                ];
            }

            $debt = $matches->first();
        }

        if (! $debt) {
            return ['ok' => false, 'error' => 'Catatan hutang/piutang yang akan diubah tidak ditemukan.'];
        }

        $newTotal = array_key_exists('new_total_amount', $args) && $args['new_total_amount'] !== null
            ? max(1, (int) $args['new_total_amount'])
            : (int) $debt->total_amount;

        if ($newTotal < (int) $debt->paid_amount) {
            return [
                'ok' => false,
                'error' => 'Total baru tidak boleh lebih kecil dari cicilan yang sudah terbayar (Rp '.number_format($debt->paid_amount, 0, ',', '.').').',
            ];
        }

        $newName = trim((string) ($args['new_debtor_name'] ?? '')) ?: $debt->debtor_name;
        $newNotes = array_key_exists('notes', $args) && $args['notes'] !== null
            ? trim((string) $args['notes'])
            : $debt->notes;

        $fresh = DB::transaction(function () use ($user, $debt, $args, $newTotal, $newName, $newNotes): Debt {
            $lockedDebt = Debt::where('user_id', $user->id)->lockForUpdate()->findOrFail($debt->id);
            $paid = (int) $lockedDebt->paid_amount;
            $remaining = max(0, $newTotal - $paid);
            $status = $remaining === 0 ? 'paid' : ($paid > 0 ? 'partial' : 'unpaid');
            $oldTotal = (int) $lockedDebt->total_amount;

            $lockedDebt->update([
                'debtor_name' => $newName,
                'normalized_name' => DebtService::normalizeName($newName),
                'total_amount' => $newTotal,
                'remaining_amount' => $remaining,
                'status' => $status,
                'notes' => $newNotes,
            ]);

            if ($lockedDebt->transaction_id !== null) {
                $tx = Transaction::where('user_id', $user->id)->lockForUpdate()->find($lockedDebt->transaction_id);
                if ($tx) {
                    $upfrontCash = max(0, (int) $tx->amount - $oldTotal);
                    $txUpdates = [
                        'amount' => $upfrontCash + $newTotal,
                        'debt_amount' => $newTotal,
                    ];

                    if (array_key_exists('new_cost_amount', $args) && $args['new_cost_amount'] !== null) {
                        $txUpdates['cost_amount'] = max(0, (int) $args['new_cost_amount']);
                    }

                    $tx->update($txUpdates);
                }
            }

            return $lockedDebt->fresh() ?? $lockedDebt;
        });

        return [
            'ok' => true,
            'debt_id' => $fresh->id,
            'debtor_name' => $fresh->debtor_name,
            'total_amount' => $fresh->total_amount,
            'remaining_amount' => $fresh->remaining_amount,
            'status' => $fresh->status,
            'wallet_balances_untouched' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function toolDeleteDebt(User $user, int $debtId): array
    {
        $debt = Debt::where('user_id', $user->id)->find($debtId);
        if (! $debt) {
            return ['ok' => false, 'error' => "Catatan hutang #{$debtId} tidak ditemukan."];
        }

        if ($debt->transaction_id !== null && ! $debt->isPaid()) {
            return [
                'ok' => false,
                'error' => "Hutang #{$debtId} terhubung dengan transaksi penjualan konter #{$debt->transaction_id}. Hapus transaksi tersebut lewat delete_transaction agar saldo modal server juga ikut kembali.",
            ];
        }

        $name = $debt->debtor_name;
        $remaining = $debt->remaining_amount;
        $walletId = $debt->wallet_id;
        $this->debts->deleteStandaloneDebt($user, $debt);

        return [
            'ok' => true,
            'deleted_debt_id' => $debtId,
            'debtor_name' => $name,
            'reverted_remaining_amount' => $remaining,
            'wallet_balance_after' => $walletId ? Wallet::where('user_id', $user->id)->find($walletId)?->balance : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function toolResetFinancialData(User $user, array $args): array
    {
        if (! ($args['confirm'] ?? false)) {
            return ['ok' => false, 'error' => 'Aksi dibatalkan: parameter confirm harus true setelah user menyetujui.'];
        }

        $clearTx = (bool) ($args['clear_transactions'] ?? false);
        $clearDebts = (bool) ($args['clear_debts'] ?? false);
        $hasBalanceReset = array_key_exists('reset_wallets_balance', $args) && $args['reset_wallets_balance'] !== null;
        $targetBalance = $hasBalanceReset ? max(0, (int) $args['reset_wallets_balance']) : null;

        return DB::transaction(function () use ($user, $clearTx, $clearDebts, $targetBalance): array {
            $deletedTx = 0;
            $deletedDebts = 0;
            $updatedWallets = [];

            if ($clearDebts) {
                $deletedDebts = Debt::where('user_id', $user->id)->delete();
            }

            if ($clearTx) {
                $deletedTx = Transaction::where('user_id', $user->id)->delete();
            }

            if ($targetBalance !== null) {
                $wallets = Wallet::where('user_id', $user->id)->where('is_active', true)->lockForUpdate()->get();
                foreach ($wallets as $wallet) {
                    $wallet->update(['balance' => $targetBalance]);
                    $updatedWallets[] = [
                        'name' => $wallet->name,
                        'balance' => $targetBalance,
                    ];
                }
            }

            return [
                'ok' => true,
                'deleted_transactions' => $deletedTx,
                'deleted_debts' => $deletedDebts,
                'wallets_reset_to' => $targetBalance,
                'wallets' => $updatedWallets,
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function toolUpdateProduct(User $user, array $args): array
    {
        $code = trim((string) ($args['product_code'] ?? ''));
        $product = $code !== '' ? $this->products->findByCode($user, $code) : null;

        if (! $product) {
            return ['ok' => false, 'error' => "Produk dengan kode \"{$code}\" tidak ditemukan. Cek dulu via search_products."];
        }

        $updates = [];

        if (array_key_exists('sell_price', $args) && $args['sell_price'] !== null) {
            $sellPrice = (int) $args['sell_price'];
            if ($sellPrice < 0) {
                return ['ok' => false, 'error' => 'Harga jual tidak boleh negatif.'];
            }
            $updates['sell_price'] = $sellPrice;
        }

        if (array_key_exists('cost_price', $args) && $args['cost_price'] !== null) {
            $updates['cost_price'] = (int) $args['cost_price'];
        }

        if (array_key_exists('name', $args) && trim((string) $args['name']) !== '') {
            $updates['name'] = trim((string) $args['name']);
        }

        if (array_key_exists('custom_code', $args) && $args['custom_code'] !== null) {
            $rawCustom = trim((string) $args['custom_code']);
            if ($rawCustom === '-') {
                $updates['custom_code'] = null;
            } elseif ($rawCustom !== '') {
                if (! preg_match('/^[A-Za-z0-9._-]+$/', $rawCustom)) {
                    return ['ok' => false, 'error' => 'Kode custom hanya boleh huruf, angka, titik, garis bawah, atau strip (tanpa spasi).'];
                }
                $upperCustom = mb_strtoupper($rawCustom);
                $exists = Product::where('user_id', $user->id)
                    ->where('id', '!=', $product->id)
                    ->whereRaw('LOWER(custom_code) = ?', [mb_strtolower($upperCustom)])
                    ->exists();
                if ($exists) {
                    return ['ok' => false, 'error' => "Kode singkat \"{$upperCustom}\" sudah dipakai produk lain."];
                }
                $updates['custom_code'] = $upperCustom;
            }
        }

        if ($updates === []) {
            return ['ok' => false, 'error' => 'Tidak ada perubahan yang dikirim (isi sell_price, cost_price, custom_code, atau name).'];
        }

        $product->update($updates);
        $fresh = $product->fresh() ?? $product;

        return [
            'ok' => true,
            'product_id' => $fresh->id,
            'server_code' => $fresh->server_code,
            'custom_code' => $fresh->custom_code,
            'active_code' => $fresh->activeCode(),
            'name' => $fresh->name,
            'cost_price' => $fresh->cost_price,
            'sell_price' => $fresh->sell_price,
            'margin' => $fresh->marginAmount(),
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function toolBatchUpdateProducts(User $user, array $args): array
    {
        $items = is_array($args['items'] ?? null) ? $args['items'] : [];
        if ($items === []) {
            return ['ok' => false, 'error' => 'Daftar items produk yang ingin diubah kosong.'];
        }

        $updated = [];
        $errors = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $res = $this->toolUpdateProduct($user, $item);
            if ($res['ok'] ?? false) {
                $updated[] = [
                    'code' => $res['active_code'],
                    'name' => $res['name'],
                    'cost_price' => $res['cost_price'],
                    'sell_price' => $res['sell_price'],
                    'margin' => $res['margin'],
                ];
            } else {
                $errors[] = (string) ($res['error'] ?? 'Gagal update item');
            }
        }

        return [
            'ok' => $updated !== [],
            'updated_count' => count($updated),
            'updated_items' => $updated,
            'errors' => $errors,
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function toolBulkUpdateProductPrices(User $user, array $args): array
    {
        $category = trim((string) ($args['category_group'] ?? ''));
        if ($category === '') {
            return ['ok' => false, 'error' => 'Kategori produk wajib disebutkan (atau "__ALL__" untuk semua kategori).'];
        }

        $markup = max(0, (int) ($args['markup_amount'] ?? 0));
        $baseOn = ($args['base_on'] ?? 'cost_price') === 'nominal' ? 'nominal' : 'cost_price';
        $defaultRound = $baseOn === 'nominal' ? 0 : 500;
        $requestedRound = isset($args['round_to']) ? (int) $args['round_to'] : $defaultRound;
        $roundTo = in_array($requestedRound, [0, 500, 1000], true) ? $requestedRound : $defaultRound;
        $minBase = isset($args['min_base']) && $args['min_base'] !== null ? (int) $args['min_base'] : null;
        $maxBase = isset($args['max_base']) && $args['max_base'] !== null ? (int) $args['max_base'] : null;
        $onlyUnpriced = (bool) ($args['only_unpriced'] ?? false);

        $query = Product::where('user_id', $user->id)->where('cost_price', '>', 0);

        if ($category !== '__ALL__') {
            $matchedCategory = Product::where('user_id', $user->id)
                ->whereNotNull('category_group')
                ->whereRaw('LOWER(category_group) = ?', [mb_strtolower($category)])
                ->value('category_group');

            if ($matchedCategory === null) {
                $matchedCategory = Product::where('user_id', $user->id)
                    ->whereNotNull('category_group')
                    ->where('category_group', 'like', '%'.$category.'%')
                    ->value('category_group');
            }

            if ($matchedCategory === null) {
                return ['ok' => false, 'error' => "Kategori \"{$category}\" tidak ditemukan di daftar produk."];
            }

            $category = (string) $matchedCategory;
            $query->where('category_group', $category);
        }

        if ($onlyUnpriced) {
            $query->whereNull('sell_price');
        }

        $updated = 0;
        $samples = [];

        foreach ($query->orderBy('cost_price')->get(['id', 'server_code', 'custom_code', 'name', 'cost_price']) as $item) {
            $baseValue = $baseOn === 'nominal'
                ? $this->extractNominalFromProductName($item->name)
                : (int) $item->cost_price;

            if ($baseValue === null || $baseValue <= 0) {
                continue;
            }

            if ($minBase !== null && $baseValue < $minBase) {
                continue;
            }
            if ($maxBase !== null && $baseValue > $maxBase) {
                continue;
            }

            $rawSell = $baseValue + $markup;
            if ($roundTo > 0) {
                $rawSell = (int) (ceil($rawSell / $roundTo) * $roundTo);
            }

            Product::whereKey($item->id)->update(['sell_price' => $rawSell]);
            $updated++;

            if (count($samples) < 25) {
                $samples[] = [
                    'code' => $item->custom_code ?: $item->server_code,
                    'name' => $item->name,
                    'cost_price' => (int) $item->cost_price,
                    'sell_price' => $rawSell,
                    'profit' => $rawSell - (int) $item->cost_price,
                ];
            }
        }

        return [
            'ok' => true,
            'category_group' => $category === '__ALL__' ? 'Semua Kategori' : $category,
            'base_on' => $baseOn,
            'updated_count' => $updated,
            'markup_amount' => $markup,
            'round_to' => $roundTo,
            'updated_samples' => $samples,
        ];
    }

    private function extractNominalFromProductName(string $name): ?int
    {
        // Match Indonesian thousands format e.g. "Telkomsel 60.000", "Axis 1.000.000"
        if (preg_match('/\b(\d{1,3}(?:\.\d{3})+)\b/', $name, $m)) {
            return (int) str_replace('.', '', $m[1]);
        }

        // Fallback match explicit "60k" / "60rb" / "1jt"
        if (preg_match('/\b(\d+(?:[.,]\d+)?)\s*(k|rb|ribu|jt|juta)\b/i', $name, $m)) {
            $base = (float) str_replace(',', '.', $m[1]);
            $unit = mb_strtolower($m[2]);

            return in_array($unit, ['jt', 'juta'], true)
                ? (int) round($base * 1_000_000)
                : (int) round($base * 1_000);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function toolAdjustWalletBalance(User $user, array $args): array
    {
        $wallet = $this->findWalletByNameOrAlias($user, (string) ($args['wallet_name'] ?? ''));
        if (! $wallet) {
            return ['ok' => false, 'error' => 'Dompet tidak ditemukan.'];
        }

        if (isset($args['delta']) && (int) $args['delta'] !== 0) {
            $delta = (int) $args['delta'];
            $tx = $this->ledger->recordTransaction($user, [
                'scope' => $wallet->is_server_balance ? 'konter' : 'pribadi',
                'type' => 'adjustment',
                'wallet_id' => $wallet->id,
                'title' => ($delta >= 0 ? 'Tambah Saldo: ' : 'Kurangi Saldo: ').$wallet->name,
                'amount' => abs($delta),
                'balance_delta' => $delta,
                'source' => 'wa_ai',
                'notes' => $args['notes'] ?? 'Perubahan saldo non-laba via AI',
            ]);
            $this->touchedTransactionIds[] = $tx->id;
            $wallet->refresh();

            return [
                'ok' => true,
                'wallet' => $wallet->name,
                'new_balance' => (int) $wallet->balance,
                'diff' => $delta,
                'counted_as_income_or_expense' => false,
                'adjustment_tx_id' => $tx->id,
            ];
        }

        if (! isset($args['actual_balance'])) {
            return ['ok' => false, 'error' => 'Isi actual_balance (saldo akhir) atau delta (nominal tambah/kurang).'];
        }

        $actualBalance = max(0, (int) $args['actual_balance']);
        $tx = $this->ledger->adjustWalletBalance($user, $wallet, $actualBalance, $args['notes'] ?? null, 'wa_ai');
        if ($tx) {
            $this->touchedTransactionIds[] = $tx->id;
        }

        return [
            'ok' => true,
            'wallet' => $wallet->name,
            'new_balance' => $actualBalance,
            'diff' => $tx ? (int) $tx->balance_delta : 0,
            'counted_as_income_or_expense' => false,
            'adjustment_tx_id' => $tx?->id,
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function toolManageWallet(User $user, array $args): array
    {
        $action = (string) ($args['action'] ?? '');
        $walletName = trim((string) ($args['wallet_name'] ?? ''));

        if ($action === 'create') {
            $type = in_array($args['type'] ?? '', ['bank', 'ewallet', 'cash', 'server_pulsa', 'savings'], true)
                ? $args['type']
                : 'bank';
            $isServer = (bool) ($args['is_server_balance'] ?? ($type === 'server_pulsa'));
            $aliases = collect($args['aliases'] ?? [])->map(fn ($v) => trim(mb_strtolower((string) $v)))->filter()->values()->all();
            if ($aliases === []) {
                $aliases = [mb_strtolower($walletName)];
            }

            $wallet = Wallet::create([
                'user_id' => $user->id,
                'name' => $walletName,
                'type' => $type,
                'balance' => max(0, (int) ($args['initial_balance'] ?? 0)),
                'aliases' => $aliases,
                'is_server_balance' => $isServer,
                'is_active' => true,
                'sort_order' => ((int) $user->wallets()->max('sort_order')) + 1,
            ]);

            return ['ok' => true, 'wallet_id' => $wallet->id, 'name' => $wallet->name, 'balance' => $wallet->balance];
        }

        $wallet = $this->findWalletByNameOrAlias($user, $walletName, includeArchived: true);
        if (! $wallet) {
            return ['ok' => false, 'error' => "Dompet \"{$walletName}\" tidak ditemukan."];
        }

        if ($action === 'archive') {
            $wallet->update(['is_active' => false]);

            return ['ok' => true, 'archived_wallet' => $wallet->name];
        }

        if ($action === 'update') {
            $updates = [];
            if (! empty($args['new_name'])) {
                $updates['name'] = trim((string) $args['new_name']);
            }
            if (in_array($args['type'] ?? '', ['bank', 'ewallet', 'cash', 'server_pulsa', 'savings'], true)) {
                $updates['type'] = $args['type'];
            }
            if (isset($args['aliases']) && is_array($args['aliases'])) {
                $updates['aliases'] = collect($args['aliases'])->map(fn ($v) => trim(mb_strtolower((string) $v)))->filter()->values()->all();
            }
            if (array_key_exists('is_server_balance', $args)) {
                $updates['is_server_balance'] = (bool) $args['is_server_balance'];
            }
            $wallet->update($updates);

            return ['ok' => true, 'updated_wallet' => $wallet->fresh()?->name];
        }

        return ['ok' => false, 'error' => 'Aksi manage_wallet tidak valid.'];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function toolManageCategoryOrBudget(User $user, array $args): array
    {
        $action = (string) ($args['action'] ?? '');
        $name = trim((string) ($args['name'] ?? ''));

        if ($action === 'create_category') {
            $cat = Category::create([
                'user_id' => $user->id,
                'name' => $name,
                'scope' => in_array($args['scope'] ?? '', ['pribadi', 'konter'], true) ? $args['scope'] : 'pribadi',
                'type' => in_array($args['type'] ?? '', ['expense', 'income', 'sale', 'transfer'], true) ? $args['type'] : 'expense',
                'keywords' => collect($args['keywords'] ?? [])->map(fn ($v) => trim(mb_strtolower((string) $v)))->filter()->values()->all(),
                'sort_order' => ((int) $user->categories()->max('sort_order')) + 1,
            ]);

            return ['ok' => true, 'category_id' => $cat->id, 'name' => $cat->name];
        }

        if ($action === 'set_budget') {
            $cat = $this->findCategoryByName($user, $name);
            if (! $cat) {
                return ['ok' => false, 'error' => "Kategori \"{$name}\" tidak ditemukan."];
            }

            $month = preg_match('/^\d{4}-\d{2}$/', (string) ($args['month'] ?? ''))
                ? (string) $args['month']
                : CarbonImmutable::now()->format('Y-m');

            $budget = Budget::updateOrCreate(
                ['user_id' => $user->id, 'category_id' => $cat->id, 'month' => $month],
                ['limit_amount' => max(1000, (int) ($args['limit_amount'] ?? 0))]
            );

            return ['ok' => true, 'category' => $cat->name, 'month' => $month, 'limit_amount' => $budget->limit_amount];
        }

        return ['ok' => false, 'error' => 'Aksi manage_category_or_budget tidak valid.'];
    }

    private function findWalletByNameOrAlias(User $user, string $query, bool $includeArchived = false): ?Wallet
    {
        $needle = trim(mb_strtolower($query));
        if ($needle === '') {
            return null;
        }

        $wallets = $user->wallets()
            ->when(! $includeArchived, fn ($q) => $q->where('is_active', true))
            ->get();

        // Exact name or exact alias match first
        foreach ($wallets as $w) {
            if (mb_strtolower($w->name) === $needle) {
                return $w;
            }
            foreach ($w->aliases ?? [] as $alias) {
                if (mb_strtolower(trim((string) $alias)) === $needle) {
                    return $w;
                }
            }
        }

        // Partial match fallback
        foreach ($wallets as $w) {
            if (str_contains(mb_strtolower($w->name), $needle) || str_contains($needle, mb_strtolower($w->name))) {
                return $w;
            }
        }

        return null;
    }

    private function findCategoryByName(User $user, string $query): ?Category
    {
        $needle = trim(mb_strtolower($query));
        if ($needle === '') {
            return null;
        }

        $cats = $user->categories()->get();
        foreach ($cats as $c) {
            if (mb_strtolower($c->name) === $needle) {
                return $c;
            }
        }
        foreach ($cats as $c) {
            if (str_contains(mb_strtolower($c->name), $needle)) {
                return $c;
            }
        }

        return null;
    }
}
