# FinBot Ledger

Aplikasi pencatatan keuangan pribadi dan pembukuan **konter pulsa** berbasis **Laravel 13** dengan **Dompet Bersama** (`Semua` | `Pribadi` | `Konter`) serta dukungan integrasi Bot WhatsApp & AI.

## 1. Setup Pertama Kali di Server (Ubuntu / Docker / Altare Sandbox)

Masuk ke terminal server, lalu clone repository ini dan jalankan script instalasi awal:

```bash
git clone https://github.com/Khoiru-rozikin19/<NAMA_REPO>.git /root/finance
cd /root/finance
bash scripts/setup-server.sh --port=8000 --seed
```

> Catatan:
> - Jika menggunakan HTTPS proxy / domain publik (misal URL dari panel Altare Network), sertakan `--url=https://domain-anda` atau ubah nilai `APP_URL=` di `.env` lalu jalankan `php artisan config:cache`.
> - Script `setup-server.sh` otomatis menginstal PHP, SQLite, Composer, Node.js 22, PM2 (berjalan tanpa `systemd`), membuild Vite, menjalankan migrasi, dan mendaftarkan perintah global `finbot-update` serta `finbot-status`.
> - Akun awal hasil `--seed`: `rozikin@finbot.local` / `password123` (segera ubah email & kata sandi di menu **Profil & Pengaturan** setelah login).

## 2. Menarik Pembaruan dari GitHub (`Auto-Update`)

Setiap kali ada pembaruan yang sudah di-push ke GitHub, cukup jalankan salah satu perintah berikut di server:

```bash
finbot-update
```

Atau dari dalam folder project:

```bash
bash scripts/update.sh
```

Opsi tambahan:
- `finbot-update --full` — Paksa install ulang Composer, NPM, dan build Vite dari awal.
- `finbot-update --force-git` — Reset perubahan lokal pada file ter-track di server agar mengikuti `origin/main` (aman untuk `.env` dan `database/database.sqlite` karena keduanya di-ignore oleh Git).
- `finbot-status` — Cek commit aktif, status port, `/up` healthcheck, dan log PM2.
