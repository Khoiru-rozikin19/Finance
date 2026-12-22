<?php

namespace Database\Seeders;

use App\Models\Budget;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WaLog;
use App\Models\WhatsappSetting;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database with realistic personal + konter pulsa starter data.
     */
    public function run(): void
    {
        $user = User::updateOrCreate(
            ['email' => 'rozikin@finbot.local'],
            [
                'name' => 'Rozikin',
                'password' => Hash::make('password123'),
                'whatsapp_number' => '6281234567890',
                'default_scope' => 'all',
                'email_verified_at' => now(),
            ]
        );

        // Skip duplicating starter ledger data if wallets already exist
        if ($user->wallets()->exists()) {
            return;
        }

        $bca = Wallet::create([
            'user_id' => $user->id,
            'name' => 'Bank BCA',
            'type' => 'bank',
            'balance' => 6500000,
            'aliases' => ['bca', 'mbca', 'tahapan'],
            'is_server_balance' => false,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $ewallet = Wallet::create([
            'user_id' => $user->id,
            'name' => 'DANA & GoPay',
            'type' => 'ewallet',
            'balance' => 2450000,
            'aliases' => ['dana', 'gopay', 'qris', 'ovo'],
            'is_server_balance' => false,
            'is_active' => true,
            'sort_order' => 2,
        ]);

        $cash = Wallet::create([
            'user_id' => $user->id,
            'name' => 'Cash / Laci Konter',
            'type' => 'cash',
            'balance' => 1150000,
            'aliases' => ['cash', 'tunai', 'laci', 'dompet'],
            'is_server_balance' => false,
            'is_active' => true,
            'sort_order' => 3,
        ]);

        $server = Wallet::create([
            'user_id' => $user->id,
            'name' => 'Saldo Server Pulsa',
            'type' => 'server_pulsa',
            'balance' => 3200000,
            'aliases' => ['server', 'chip', 'deposit', 'digipos', 'mitra'],
            'is_server_balance' => true,
            'is_active' => true,
            'sort_order' => 4,
        ]);

        // Categories
        $catPulsa = Category::create([
            'user_id' => $user->id,
            'name' => 'Penjualan Pulsa & Kuota',
            'scope' => 'konter',
            'type' => 'sale',
            'keywords' => ['pulsa', 'kuota', 'data', 'paket', 'p5', 'p10', 'p20', 'p50'],
            'sort_order' => 1,
        ]);

        $catToken = Category::create([
            'user_id' => $user->id,
            'name' => 'Token Listrik & PPOB',
            'scope' => 'konter',
            'type' => 'sale',
            'keywords' => ['token', 'pln', 'pdam', 'bpjs', 'ppob', 'topup'],
            'sort_order' => 2,
        ]);

        $catJasa = Category::create([
            'user_id' => $user->id,
            'name' => 'Jasa Transfer & Admin',
            'scope' => 'konter',
            'type' => 'income',
            'keywords' => ['admin', 'tarik', 'jasa', 'aksesoris', 'kabel'],
            'sort_order' => 3,
        ]);

        $catOpsKonter = Category::create([
            'user_id' => $user->id,
            'name' => 'Operasional Konter',
            'scope' => 'konter',
            'type' => 'expense',
            'keywords' => ['wifi konter', 'listrik konter', 'nota', 'plastik', 'sewa'],
            'sort_order' => 4,
        ]);

        $catMakan = Category::create([
            'user_id' => $user->id,
            'name' => 'Makan & Minum',
            'scope' => 'pribadi',
            'type' => 'expense',
            'keywords' => ['makan', 'minum', 'kopi', 'nasgor', 'bakso', 'jajan'],
            'sort_order' => 5,
        ]);

        $catTransport = Category::create([
            'user_id' => $user->id,
            'name' => 'Transportasi & BBM',
            'scope' => 'pribadi',
            'type' => 'expense',
            'keywords' => ['bensin', 'pertalite', 'pertamax', 'parkir', 'servis'],
            'sort_order' => 6,
        ]);

        $catRumah = Category::create([
            'user_id' => $user->id,
            'name' => 'Kebutuhan Rumah & Pribadi',
            'scope' => 'pribadi',
            'type' => 'expense',
            'keywords' => ['sabun', 'beras', 'galon', 'belanja', 'indomaret'],
            'sort_order' => 7,
        ]);

        $catTransfer = Category::create([
            'user_id' => $user->id,
            'name' => 'Kulak / Transfer Dompet',
            'scope' => 'konter',
            'type' => 'transfer',
            'keywords' => ['kulak', 'deposit', 'tf', 'transfer', 'pindah'],
            'sort_order' => 8,
        ]);

        $monthKey = now()->format('Y-m');
        Budget::create(['user_id' => $user->id, 'category_id' => $catMakan->id, 'month' => $monthKey, 'limit_amount' => 1500000]);
        Budget::create(['user_id' => $user->id, 'category_id' => $catTransport->id, 'month' => $monthKey, 'limit_amount' => 500000]);
        Budget::create(['user_id' => $user->id, 'category_id' => $catRumah->id, 'month' => $monthKey, 'limit_amount' => 1200000]);
        Budget::create(['user_id' => $user->id, 'category_id' => $catOpsKonter->id, 'month' => $monthKey, 'limit_amount' => 700000]);

        // Transactions spanning this month for realistic weekly cashflow + konter vs pribadi separation
        $now = now();

        $tx1 = Transaction::create([
            'user_id' => $user->id,
            'scope' => 'konter',
            'type' => 'sale',
            'wallet_id' => $cash->id,
            'target_wallet_id' => $server->id,
            'category_id' => $catPulsa->id,
            'title' => 'Pulsa Telkomsel 20rb',
            'amount' => 22000,
            'cost_amount' => 20150,
            'source' => 'wa_rule',
            'raw_message' => 'tsel 20rb m 20150 j 22rb cash',
            'transacted_at' => $now->copy()->subMinutes(18),
        ]);

        $tx2 = Transaction::create([
            'user_id' => $user->id,
            'scope' => 'konter',
            'type' => 'sale',
            'wallet_id' => $ewallet->id,
            'target_wallet_id' => $server->id,
            'category_id' => $catToken->id,
            'title' => 'Token PLN 50rb',
            'amount' => 53000,
            'cost_amount' => 50300,
            'source' => 'wa_rule',
            'raw_message' => 'token 50 50300 53000 dana',
            'transacted_at' => $now->copy()->subHours(2),
        ]);

        $tx3 = Transaction::create([
            'user_id' => $user->id,
            'scope' => 'pribadi',
            'type' => 'expense',
            'wallet_id' => $cash->id,
            'category_id' => $catMakan->id,
            'title' => 'Makan Malam Nasi Goreng',
            'amount' => 24000,
            'cost_amount' => 0,
            'source' => 'wa_ai',
            'raw_message' => 'makan malam nasgor 24rb ambil dari laci',
            'transacted_at' => $now->copy()->subHours(4),
        ]);

        Transaction::create([
            'user_id' => $user->id,
            'scope' => 'konter',
            'type' => 'income',
            'wallet_id' => $cash->id,
            'category_id' => $catJasa->id,
            'title' => 'Admin Tarik Tunai BRI',
            'amount' => 10000,
            'cost_amount' => 0,
            'source' => 'wa_rule',
            'raw_message' => 'admin tarik tunai 10rb cash',
            'transacted_at' => $now->copy()->subHours(6),
        ]);

        Transaction::create([
            'user_id' => $user->id,
            'scope' => 'pribadi',
            'type' => 'expense',
            'wallet_id' => $ewallet->id,
            'category_id' => $catTransport->id,
            'title' => 'Isi Pertalite Motor',
            'amount' => 35000,
            'cost_amount' => 0,
            'source' => 'wa_ai',
            'raw_message' => 'isi bensin 35rb pakai dana',
            'transacted_at' => $now->copy()->subDay()->setHour(15)->setMinute(20),
        ]);

        Transaction::create([
            'user_id' => $user->id,
            'scope' => 'konter',
            'type' => 'transfer',
            'wallet_id' => $bca->id,
            'target_wallet_id' => $server->id,
            'category_id' => $catTransfer->id,
            'title' => 'Kulak Deposit Server Pulsa',
            'amount' => 1500000,
            'cost_amount' => 0,
            'source' => 'wa_rule',
            'raw_message' => 'kulak server 1.5jt bca',
            'transacted_at' => $now->copy()->subDays(2)->setHour(10)->setMinute(15),
        ]);

        Transaction::create([
            'user_id' => $user->id,
            'scope' => 'konter',
            'type' => 'sale',
            'wallet_id' => $cash->id,
            'target_wallet_id' => $server->id,
            'category_id' => $catPulsa->id,
            'title' => 'Paket Data XL 15GB',
            'amount' => 58000,
            'cost_amount' => 53500,
            'source' => 'wa_rule',
            'raw_message' => 'xl 15gb 53500 58000 cash',
            'transacted_at' => $now->copy()->subDays(3)->setHour(19)->setMinute(40),
        ]);

        Transaction::create([
            'user_id' => $user->id,
            'scope' => 'konter',
            'type' => 'expense',
            'wallet_id' => $bca->id,
            'category_id' => $catOpsKonter->id,
            'title' => 'Bayar WiFi Konter IndiHome',
            'amount' => 345000,
            'cost_amount' => 0,
            'source' => 'wa_receipt',
            'raw_message' => '[Foto Struk] Pembayaran WiFi Konter',
            'transacted_at' => $now->copy()->subDays(5)->setHour(11)->setMinute(0),
        ]);

        Transaction::create([
            'user_id' => $user->id,
            'scope' => 'pribadi',
            'type' => 'expense',
            'wallet_id' => $ewallet->id,
            'category_id' => $catRumah->id,
            'title' => 'Belanja Kebutuhan Rumah',
            'amount' => 285000,
            'cost_amount' => 0,
            'source' => 'web',
            'raw_message' => null,
            'transacted_at' => $now->copy()->subDays(8)->setHour(17)->setMinute(10),
        ]);

        Transaction::create([
            'user_id' => $user->id,
            'scope' => 'konter',
            'type' => 'sale',
            'wallet_id' => $bca->id,
            'target_wallet_id' => $server->id,
            'category_id' => $catToken->id,
            'title' => 'Token PLN 200rb (Pelanggan Tetap)',
            'amount' => 203000,
            'cost_amount' => 200300,
            'source' => 'wa_rule',
            'raw_message' => 'token 200 200300 203000 bca',
            'transacted_at' => $now->copy()->subDays(12)->setHour(14)->setMinute(25),
        ]);

        Transaction::create([
            'user_id' => $user->id,
            'scope' => 'pribadi',
            'type' => 'expense',
            'wallet_id' => $cash->id,
            'category_id' => $catMakan->id,
            'title' => 'Kopi & Belanja Mingguan',
            'amount' => 145000,
            'cost_amount' => 0,
            'source' => 'wa_ai',
            'raw_message' => 'kopi dan jajan minggu ini 145rb cash',
            'transacted_at' => $now->copy()->subDays(15)->setHour(16)->setMinute(5),
        ]);

        WhatsappSetting::create([
            'user_id' => $user->id,
            'allowed_numbers' => ['6281234567890'],
            'ai_provider' => 'gemini',
            'ai_enabled' => false,
            'connection_status' => 'disconnected',
            'default_server_wallet_id' => $server->id,
        ]);

        WaLog::create([
            'user_id' => $user->id,
            'sender_number' => '6281234567890',
            'message_type' => 'text',
            'raw_message' => 'tsel 20rb m 20150 j 22rb cash',
            'parsed_payload' => ['scope' => 'konter', 'type' => 'sale', 'amount' => 22000, 'cost_amount' => 20150],
            'status' => 'processed',
            'transaction_id' => $tx1->id,
        ]);

        WaLog::create([
            'user_id' => $user->id,
            'sender_number' => '6281234567890',
            'message_type' => 'text',
            'raw_message' => 'token 50 50300 53000 dana',
            'parsed_payload' => ['scope' => 'konter', 'type' => 'sale', 'amount' => 53000, 'cost_amount' => 50300],
            'status' => 'processed',
            'transaction_id' => $tx2->id,
        ]);

        WaLog::create([
            'user_id' => $user->id,
            'sender_number' => '6281234567890',
            'message_type' => 'text',
            'raw_message' => 'makan malam nasgor 24rb ambil dari laci',
            'parsed_payload' => ['scope' => 'pribadi', 'type' => 'expense', 'amount' => 24000],
            'status' => 'processed',
            'transaction_id' => $tx3->id,
        ]);

        WaLog::create([
            'user_id' => $user->id,
            'sender_number' => '6281234567890',
            'message_type' => 'text',
            'raw_message' => 'pulsa orang tadi lupa bayar',
            'parsed_payload' => null,
            'status' => 'failed',
            'error_message' => 'Nominal harga jual tidak ditemukan pada pesan.',
            'transaction_id' => null,
        ]);
    }
}
