<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WhatsappSetting;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class StageOneAuthAndDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_page_renders_and_authenticates_seeded_owner(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->get('/login')
            ->assertStatus(200)
            ->assertSee('autocomplete="username"', false)
            ->assertSee('autocomplete="current-password"', false);

        $this->post('/login', [
            'email' => 'rozikin@finbot.local',
            'password' => 'wrong-password',
        ])->assertSessionHasErrors('email');

        $this->assertGuest();

        $this->post('/login', [
            'email' => 'rozikin@finbot.local',
            'password' => 'password123',
        ])->assertRedirect(route('dashboard'));

        $this->assertAuthenticated();

        $this->post('/logout')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_authenticated_user_sees_shared_wallets_and_scope_filtering(): void
    {
        $this->seed(DatabaseSeeder::class);
        $user = User::where('email', 'rozikin@finbot.local')->firstOrFail();

        $this->actingAs($user)
            ->get('/?scope=all')
            ->assertStatus(200)
            ->assertSee('Bank BCA')
            ->assertSee('Saldo Server Pulsa')
            ->assertSee('Arus Keuangan')
            ->assertSee('Masuk / Omzet')
            ->assertSee('Modal Keluar')
            ->assertSee('Kasbon &amp; Titipan Aktif', false)
            ->assertSee('Pengingat Pesanan Aktif', false)
            ->assertDontSee('FinBot Ledger Siap Digunakan')
            ->assertDontSee('Scan QR &amp; Uji Chat Bot WA', false)
            ->assertDontSee('Laba Kotor Penjualan Eceran');

        $this->actingAs($user)
            ->get('/?scope=konter')
            ->assertStatus(200)
            ->assertSee('Laba Bersih Konter')
            ->assertSee('Arus Keuangan')
            ->assertSee('Modal Keluar');

        $this->actingAs($user)
            ->get('/?scope=pribadi')
            ->assertStatus(200)
            ->assertSee('Uang Masuk')
            ->assertSee('Belanja Pribadi')
            ->assertDontSee('Modal Keluar');

        $this->actingAs($user)
            ->get('/transactions?scope=all')
            ->assertStatus(200)
            ->assertSee('Arus Keuangan')
            ->assertSee('Modal Keluar')
            ->assertSee('Pulsa Telkomsel 20rb');

        $this->actingAs($user)
            ->get('/transactions?scope=pribadi')
            ->assertStatus(200)
            ->assertSee('Uang Masuk')
            ->assertDontSee('Modal Keluar');

        $this->actingAs($user)
            ->get('/transactions?scope=konter')
            ->assertStatus(200)
            ->assertSee('Token PLN 50rb')
            ->assertDontSee('Makan Malam Nasi Goreng');

        $this->actingAs($user)
            ->get('/transactions?scope=pribadi')
            ->assertStatus(200)
            ->assertSee('Makan Malam Nasi Goreng')
            ->assertDontSee('Token PLN 50rb');
    }

    public function test_profile_and_password_can_be_updated_and_wa_number_syncs(): void
    {
        $this->seed(DatabaseSeeder::class);
        $user = User::where('email', 'rozikin@finbot.local')->firstOrFail();

        $this->actingAs($user)
            ->get('/settings')
            ->assertStatus(200)
            ->assertSee('Data Pemilik');

        $this->actingAs($user)
            ->put('/settings/profile', [
                'name' => 'Rozikin Konter',
                'email' => 'rozikin@finbot.local',
                'whatsapp_number' => '085612345678',
                'default_scope' => 'konter',
            ])
            ->assertRedirect(route('settings.edit'))
            ->assertSessionHas('status_profile');

        $user->refresh();
        $this->assertSame('Rozikin Konter', $user->name);
        $this->assertSame('6285612345678', $user->whatsapp_number);
        $this->assertSame('konter', $user->default_scope);

        $waSetting = WhatsappSetting::where('user_id', $user->id)->firstOrFail();
        $this->assertContains('6285612345678', $waSetting->allowed_numbers);

        $this->actingAs($user)
            ->put('/settings/password', [
                'current_password' => 'password123',
                'password' => 'newsecurepass99',
                'password_confirmation' => 'newsecurepass99',
            ])
            ->assertRedirect(route('settings.edit'))
            ->assertSessionHas('status_password');

        $user->refresh();
        $this->assertTrue(Hash::check('newsecurepass99', $user->password));
    }

    public function test_dashboard_cashflow_chart_computes_real_inflow_outflow_profit_and_debts(): void
    {
        $this->seed(DatabaseSeeder::class);
        $user = User::where('email', 'rozikin@finbot.local')->firstOrFail();

        $res = $this->actingAs($user)
            ->get('/?scope=konter&period=month')
            ->assertStatus(200)
            ->assertSee('Arus Kas Bulan Ini')
            ->assertSee('4 Metrik Mingguan')
            ->assertSee('Fokus Laba &amp; Hutang', false)
            ->assertSee('Masuk Bulan Ini')
            ->assertSee('Keluar Bulan Ini')
            ->assertSee('Laba Bulan Ini')
            ->assertSee('Hutang Bulan Ini')
            ->assertSee('cf-detail-dialog-income')
            ->assertSee('cf-detail-dialog-expense')
            ->assertSee('cf-detail-dialog-profit')
            ->assertSee('cf-detail-dialog-debt')
            ->assertSee('kpi-dialog-konter-profit')
            ->assertSee('Rincian Uang Masuk Bulan Ini')
            ->assertSee('Rincian Laba Bersih Konter');

        $cashflow = $res->viewData('cashflow');
        $this->assertCount(4, $cashflow);
        foreach ($cashflow as $week) {
            $this->assertArrayHasKey('income', $week);
            $this->assertArrayHasKey('expense', $week);
            $this->assertArrayHasKey('modal', $week);
            $this->assertArrayHasKey('profit', $week);
            $this->assertArrayHasKey('debt', $week);
        }
    }
}
