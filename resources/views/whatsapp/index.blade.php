@extends('layouts.app')

@section('title', 'Bot WhatsApp & AI | FinBot Ledger')

@section('content')
<div class="max-w-7xl mx-auto space-y-6">
    <section class="flex flex-col sm:flex-row sm:items-end justify-between gap-4" aria-labelledby="wa-page-title">
        <div class="space-y-1">
            <div class="text-[11px] font-bold uppercase tracking-wider" style="color: var(--primary);">OTOMASI WHATSAPP &amp; AI PARSER</div>
            <h1 id="wa-page-title" class="text-[22px] sm:text-2xl font-bold tracking-tight">Bot WhatsApp (Baileys) &amp; AI</h1>
            <p class="text-[12.5px] text-muted">Tautkan perangkat WhatsApp via QR, atur whitelist pengirim, uji format chat, dan aktifkan AI untuk kalimat bebas atau foto struk.</p>
        </div>

        <div class="flex flex-wrap gap-2">
            <button id="wa-refresh-status-btn" type="button" data-wa-status-url="{{ route('whatsapp.status') }}" class="m3-btn-tonal">
                <span>Refresh Status QR</span>
            </button>
        </div>
    </section>

    @if (session('status_wa'))
        <div role="status" class="rounded-2xl p-3.5 text-xs font-medium bg-emerald-500/15 text-emerald-800 dark:text-emerald-200 border border-emerald-500/30">
            {{ session('status_wa') }}
        </div>
    @endif

    @if ($errors->any())
        <div role="alert" class="rounded-2xl p-3.5 text-xs bg-rose-500/10 text-rose-800 dark:text-rose-200 border border-rose-500/30 space-y-1">
            @foreach ($errors->all() as $error)
                <div>{{ $error }}</div>
            @endforeach
        </div>
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
        <!-- Left Column: Live Baileys QR Status + Live DB Simulator -->
        <div class="lg:col-span-5 space-y-5">
            <section class="m3-tonal-card space-y-4" aria-labelledby="wa-qr-heading">
                @php
                    $gwStatus = $gatewayStatus['status'] ?? 'offline';
                    $statusBadge = match ($gwStatus) {
                        'ready' => ['label' => 'Terhubung (Online)', 'cls' => 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-300'],
                        'qr' => ['label' => 'Siap Scan QR', 'cls' => 'bg-blue-500/15 text-blue-700 dark:text-blue-300'],
                        'connecting' => ['label' => 'Menghubungkan...', 'cls' => 'bg-amber-500/15 text-amber-700 dark:text-amber-300'],
                        default => ['label' => 'Gateway Offline', 'cls' => 'bg-rose-500/15 text-rose-700 dark:text-rose-300'],
                    };
                @endphp

                <div class="flex items-start justify-between gap-2">
                    <div>
                        <h2 id="wa-qr-heading" class="text-[15.75px] font-bold">Status Koneksi WhatsApp</h2>
                        <p class="text-[11.5px] text-muted">Endpoint internal: <span class="font-mono-num">{{ $setting->gateway_url }}</span></p>
                    </div>
                    <span id="wa-status-badge" class="px-2.5 py-0.5 rounded-full text-[11px] font-semibold {{ $statusBadge['cls'] }}">
                        {{ $statusBadge['label'] }}
                    </span>
                </div>

                <div id="wa-qr-container" class="rounded-2xl p-4 border border-[var(--outline-variant)] text-center space-y-3" style="background-color: var(--surface-lowest);">
                    @if (! empty($gatewayStatus['qr_data_url']))
                        <div class="inline-block p-3 bg-white rounded-2xl border border-slate-200">
                            <img src="{{ $gatewayStatus['qr_data_url'] }}" alt="QR Code WhatsApp FinBot" class="w-52 h-52 mx-auto">
                        </div>
                        <p class="text-xs text-muted leading-relaxed">
                            Buka <strong>WhatsApp di HP</strong> → <strong>Perangkat Tertaut</strong> → <strong>Tautkan Perangkat</strong> lalu scan QR di atas.
                        </p>
                    @elseif ($gwStatus === 'ready')
                        <div class="py-4 space-y-1">
                            <div class="text-sm font-bold text-emerald-700 dark:text-emerald-400">WhatsApp Bot Aktif &amp; Siap Menerima Chat</div>
                            @if (! empty($gatewayStatus['phone']))
                                <div class="font-mono-num text-xs text-muted">Nomor Bot: +{{ $gatewayStatus['phone'] }}</div>
                            @endif
                            <p class="text-xs text-muted pt-1">Kirim chat dari nomor whitelist (contoh: <em>"saldo"</em> atau <em>"makan 20rb cash"</em>).</p>
                        </div>
                    @elseif ($gwStatus === 'offline')
                        <div class="py-4 space-y-1.5 text-xs text-muted">
                            <div class="font-bold text-[var(--on-surface)]">Gateway Baileys belum terdeteksi berjalan.</div>
                            <p>Di server Altare, jalankan <code class="font-mono-num">finbot-update</code> agar service PM2 <code class="font-mono-num">finbot-wa</code> ikut menyala di background.</p>
                        </div>
                    @else
                        <div class="py-4 text-xs text-muted">
                            Sedang menginisialisasi sesi Baileys... klik <strong>Refresh Status QR</strong> beberapa detik lagi.
                        </div>
                    @endif
                </div>

                <div class="flex items-center justify-between gap-2 pt-1">
                    <span class="text-[11px] text-muted">
                        Mode AI:
                        <strong>
                            {{ match($setting->effectiveAiMode()) {
                                'finance' => 'Manajemen Keuangan',
                                'chat' => 'Chatbot Biasa (Tanpa Log)',
                                default => 'Nonaktif',
                            } }}
                        </strong>
                    </span>
                    <form method="POST" action="{{ route('whatsapp.disconnect') }}">
                        @csrf
                        <button type="submit" class="m3-chip text-xs text-rose-700 dark:text-rose-400 border-rose-500/30" onclick="return confirm('Putuskan sesi WhatsApp saat ini agar muncul QR baru?')">
                            Reset / Ganti Perangkat
                        </button>
                    </form>
                </div>
            </section>

            <!-- Real Laravel Engine Test Simulator -->
            <section class="m3-tonal-card space-y-3.5" aria-labelledby="wa-tester-heading">
                <div>
                    <h2 id="wa-tester-heading" class="text-[15.75px] font-bold">Uji Coba Parser &amp; Simpan DB</h2>
                    <p class="text-[11.5px] text-muted">Menjalankan <code class="font-mono-num">WhatsappBotService</code> langsung ke dompet &amp; kategorimu di database.</p>
                </div>

                <div class="flex flex-wrap gap-1.5">
                    @foreach (['tsel 20rb m 20150 j 22rb cash', 'kulak server 500rb bca', 'makan siang 18rb cash', 'saldo', 'rekap'] as $sample)
                        <button type="button" data-wa-fill="{{ $sample }}" class="m3-chip min-h-8 px-2.5 text-[11px]">{{ $sample }}</button>
                    @endforeach
                </div>

                <form method="POST" action="{{ route('whatsapp.simulate') }}" class="space-y-3" data-validate-form>
                    @csrf
                    <div>
                        <label for="wa-test-input" class="block text-xs font-semibold mb-1">Pesan Simulasi</label>
                        <input
                            id="wa-test-input"
                            name="message"
                            type="text"
                            required
                            value="{{ session('wa_test_input', '') }}"
                            placeholder="Contoh: token 50 50300 53000 dana"
                            class="m3-input min-h-10 py-2 text-sm"
                        >
                    </div>

                    <label class="flex items-center gap-2 text-xs cursor-pointer">
                        <input type="checkbox" name="save_to_db" value="1" class="w-4 h-4 rounded">
                        <span>Simpan transaksi uji ini ke database (ubah saldo dompet)</span>
                    </label>

                    <button type="submit" class="m3-btn-primary w-full justify-center">Jalankan Uji Bot</button>
                </form>

                @if (session('wa_test_result'))
                    <div role="status" class="rounded-2xl p-3.5 border border-[var(--outline-variant)] text-xs whitespace-pre-line font-mono-num leading-relaxed" style="background-color: var(--surface-lowest);">{{ session('wa_test_result') }}</div>
                @endif
            </section>
        </div>

        <!-- Right Column: Whitelist, Server Wallet Default, & AI Configuration -->
        <div class="lg:col-span-7 space-y-5">
            <section class="m3-tonal-card space-y-4" aria-labelledby="wa-settings-heading">
                <div>
                    <h2 id="wa-settings-heading" class="text-[15.75px] font-bold">Konfigurasi Whitelist &amp; AI Parser</h2>
                    <p class="text-[11.5px] text-muted">Hanya nomor WhatsApp terdaftar yang diizinkan mencatat transaksi dan cek saldo.</p>
                </div>

                <form method="POST" action="{{ route('whatsapp.settings.update') }}" class="space-y-4" data-validate-form>
                    @csrf
                    @method('PUT')

                    <div>
                        <label for="wa-allowed" class="block text-xs font-semibold mb-1">Nomor WA Whitelist (pisah dengan koma)</label>
                        <input
                            id="wa-allowed"
                            name="allowed_numbers_text"
                            type="text"
                            value="{{ old('allowed_numbers_text', implode(', ', $setting->allowed_numbers ?? [])) }}"
                            placeholder="6281234567890"
                            class="m3-input min-h-10 py-2 text-sm font-mono-num"
                        >
                        <span class="block text-[11px] text-muted mt-1">Jika menggunakan WA pribadi sendiri (mode <em>Message Yourself</em>), masukkan nomor WA milikmu di sini.</span>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label for="wa-server-wallet" class="block text-xs font-semibold mb-1">Dompet Server Pulsa Default</label>
                            <select id="wa-server-wallet" name="default_server_wallet_id" class="m3-input min-h-10 py-2 text-sm">
                                <option value="">-- Pilih Dompet Server --</option>
                                @foreach ($wallets as $w)
                                    <option value="{{ $w->id }}" {{ (int) old('default_server_wallet_id', $setting->default_server_wallet_id) === $w->id ? 'selected' : '' }}>
                                        {{ $w->name }} {{ $w->is_server_balance ? '(Server)' : '' }}
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        <div>
                            <label for="wa-gateway-url" class="block text-xs font-semibold mb-1">URL Gateway Baileys Lokal</label>
                            <input
                                id="wa-gateway-url"
                                name="gateway_url"
                                type="url"
                                required
                                value="{{ old('gateway_url', $setting->gateway_url) }}"
                                class="m3-input min-h-10 py-2 text-sm font-mono-num"
                            >
                        </div>
                    </div>

                    <div class="rounded-2xl p-4 border border-[var(--outline-variant)] space-y-3.5" style="background-color: var(--surface-lowest);">
                        <div>
                            <div class="text-xs font-bold">Pilih Mode Asisten AI (Eksklusif — hanya 1 mode aktif)</div>
                            <div class="text-[11px] text-muted">Kedua mode tidak bisa aktif bersamaan, dan bisa dinonaktifkan bersamaan. Bisa juga diganti dari WA via <code class="font-mono-num">/mode keuangan</code>, <code class="font-mono-num">/mode chat</code>, atau <code class="font-mono-num">/mode off</code>.</div>
                        </div>

                        @php
                            $currentAiMode = old('ai_mode', $setting->effectiveAiMode());
                        @endphp
                        <fieldset class="space-y-2">
                            <legend class="visually-hidden">Mode Operasi AI WhatsApp</legend>
                            <label class="m3-row-card flex items-start gap-3 cursor-pointer">
                                <input type="radio" name="ai_mode" value="off" class="mt-0.5" {{ $currentAiMode === 'off' ? 'checked' : '' }}>
                                <div>
                                    <div class="text-xs font-semibold">Nonaktif (Kedua Mode Mati)</div>
                                    <div class="text-[11px] text-muted">Hanya memakai Rule Parser cepat &amp; perintah standar (<code class="font-mono-num">saldo</code>, <code class="font-mono-num">rekap</code>, <code class="font-mono-num">untung</code>).</div>
                                </div>
                            </label>

                            <label class="m3-row-card flex items-start gap-3 cursor-pointer">
                                <input type="radio" name="ai_mode" value="finance" class="mt-0.5" {{ $currentAiMode === 'finance' ? 'checked' : '' }}>
                                <div>
                                    <div class="text-xs font-semibold text-blue-700 dark:text-blue-300">Mode Manajemen Keuangan (AI-First · Baca + Ubah Database)</div>
                                    <div class="text-[11px] text-muted">Semua chat transaksi, piutang/hutang, split dompet &amp; foto struk langsung dipahami AI tanpa kaku aturan urutan kata (perintah cepat <code class="font-mono-num">saldo</code>, <code class="font-mono-num">cek hutang</code>, <code class="font-mono-num">rekap</code>, <code class="font-mono-num">batal</code> tetap instan 0 kuota).</div>
                                </div>
                            </label>

                            <label class="m3-row-card flex items-start gap-3 cursor-pointer">
                                <input type="radio" name="ai_mode" value="chat" class="mt-0.5" {{ $currentAiMode === 'chat' ? 'checked' : '' }}>
                                <div>
                                    <div class="text-xs font-semibold text-sky-700 dark:text-sky-300">Mode Chatbot Biasa (Seperti Gemini + Baca Database, Tanpa Log)</div>
                                    <div class="text-[11px] text-muted">Bebas tanya apa pun seperti aplikasi Gemini, tetap bisa membaca saldo/laporan web bila ditanya, tidak mengubah data, dan <strong>tidak mencatat log ke database</strong>.</div>
                                </div>
                            </label>
                        </fieldset>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label for="wa-ai-provider" class="block text-xs font-semibold mb-1">Provider AI</label>
                                <select id="wa-ai-provider" name="ai_provider" class="m3-input min-h-10 py-2 text-sm">
                                    <option value="none" {{ old('ai_provider', $setting->ai_provider) === 'none' ? 'selected' : '' }}>Tidak Aktif (Rule Parser Saja)</option>
                                    <option value="gemini" {{ old('ai_provider', $setting->ai_provider) === 'gemini' ? 'selected' : '' }}>Google Gemini (Teks + Foto Struk)</option>
                                    <option value="groq" {{ old('ai_provider', $setting->ai_provider) === 'groq' ? 'selected' : '' }}>Groq API (Cepat untuk Teks)</option>
                                </select>
                            </div>

                            <div>
                                <label for="wa-ai-model" class="block text-xs font-semibold mb-1">Nama Model (Opsional)</label>
                                <input
                                    id="wa-ai-model"
                                    name="ai_model"
                                    type="text"
                                    autocomplete="off"
                                    autocorrect="off"
                                    autocapitalize="none"
                                    spellcheck="false"
                                    value="{{ old('ai_model', $setting->ai_model) }}"
                                    placeholder="gemini-3.5-flash-lite / llama-3.3-70b-versatile"
                                    class="m3-input min-h-10 py-2 text-sm font-mono-num"
                                >
                            </div>
                        </div>

                        <div>
                            <label for="wa-ai-key" class="block text-xs font-semibold mb-1">
                                API Key AI
                                @if (! empty($setting->ai_api_key))
                                    <span class="text-emerald-700 dark:text-emerald-400 font-normal">(Sudah tersimpan terenkripsi — kosongkan jika tidak ingin mengubah)</span>
                                @endif
                            </label>
                            <input
                                id="wa-ai-key"
                                name="ai_api_key"
                                type="text"
                                autocomplete="off"
                                autocorrect="off"
                                autocapitalize="none"
                                spellcheck="false"
                                data-lpignore="true"
                                placeholder="{{ ! empty($setting->ai_api_key) ? '••••••••••••••••••••' : 'Tempel API Key Gemini / Groq' }}"
                                class="m3-input min-h-10 py-2 text-sm font-mono-num masked-secret"
                            >
                            @if (! empty($setting->ai_api_key))
                                <label class="inline-flex items-center gap-2 text-[11px] text-rose-700 dark:text-rose-400 mt-1.5 cursor-pointer">
                                    <input type="checkbox" name="clear_api_key" value="1" class="w-3.5 h-3.5 rounded">
                                    <span>Hapus API Key tersimpan</span>
                                </label>
                            @endif
                        </div>
                    </div>

                    <div class="flex justify-end">
                        <button type="submit" class="m3-btn-primary">Simpan Pengaturan Bot WA</button>
                    </div>
                </form>
            </section>

            <!-- Format Cheat Sheet -->
            <section class="m3-tonal-card space-y-3" aria-labelledby="wa-guide-heading">
                <h2 id="wa-guide-heading" class="text-[15.75px] font-bold">Panduan Singkat Format Chat WA</h2>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5 text-xs">
                    <div class="m3-row-card space-y-1">
                        <div class="font-bold text-blue-700 dark:text-blue-300">Penjualan Pulsa / Token</div>
                        <div class="font-mono-num">"tsel 20rb m 20150 j 22rb cash"</div>
                        <div class="font-mono-num text-muted">"token 50 50300 53000 dana"</div>
                    </div>
                    <div class="m3-row-card space-y-1">
                        <div class="font-bold text-blue-700 dark:text-blue-300">Kulak Saldo / Jasa Konter</div>
                        <div class="font-mono-num">"kulak server 1jt bca"</div>
                        <div class="font-mono-num text-muted">"admin tarik tunai 10rb cash"</div>
                    </div>
                    <div class="m3-row-card space-y-1">
                        <div class="font-bold text-blue-700 dark:text-blue-300">Pengeluaran Pribadi &amp; Konter</div>
                        <div class="font-mono-num">"makan siang 22rb cash"</div>
                        <div class="font-mono-num text-muted">"wifi konter 345rb bca"</div>
                    </div>
                    <div class="m3-row-card space-y-1">
                        <div class="font-bold text-blue-700 dark:text-blue-300">Cek Laporan, Undo &amp; Ganti Mode AI</div>
                        <div class="font-mono-num">"saldo" · "rekap" · "untung" · "batal"</div>
                        <div class="font-mono-num text-muted">"/mode keuangan" · "/mode chat" · "/mode off" · "/reset"</div>
                    </div>
                </div>
            </section>
        </div>
    </div>

    <!-- Incoming WhatsApp Logs Table -->
    <section class="space-y-3" aria-labelledby="wa-logs-heading">
        <div>
            <h2 id="wa-logs-heading" class="text-[15.75px] font-bold">Riwayat Log Pesan Masuk ({{ $waLogs->count() }} Terbaru)</h2>
            <p class="text-[11.5px] text-muted">Setiap pesan WhatsApp yang diproses atau gagal parse tercatat di sini.</p>
        </div>

        <div tabindex="0" role="region" aria-labelledby="wa-logs-heading" class="table-wrapper">
            <table class="tx-table">
                <caption class="visually-hidden">Log pesan Bot WhatsApp masuk</caption>
                <thead>
                    <tr>
                        <th scope="col">Waktu &amp; Pengirim</th>
                        <th scope="col">Pesan Asli</th>
                        <th scope="col">Status</th>
                        <th scope="col">Hasil Transaksi / Keterangan</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($waLogs as $log)
                        <tr>
                            <th scope="row">
                                <div class="font-mono-num text-xs font-semibold">{{ $log->sender_number }}</div>
                                <div class="text-[11px] text-muted">{{ $log->created_at?->format('d M Y, H:i') }} · {{ $log->message_type }}</div>
                            </th>
                            <td class="text-xs font-medium">"{{ $log->raw_message }}"</td>
                            <td>
                                @if ($log->status === 'processed')
                                    <span class="px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-emerald-500/15 text-emerald-700 dark:text-emerald-300">Berhasil</span>
                                @elseif ($log->status === 'chat')
                                    <span class="px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-blue-500/15 text-blue-700 dark:text-blue-300">Chat AI</span>
                                @elseif ($log->status === 'failed')
                                    <span class="px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-rose-500/15 text-rose-700 dark:text-rose-300">Gagal</span>
                                @else
                                    <span class="px-2.5 py-0.5 rounded-full text-[11px] font-medium bg-slate-500/15">Diabaikan</span>
                                @endif
                            </td>
                            <td class="text-xs">
                                @if ($log->transaction)
                                    <div>
                                        <strong>{{ $log->transaction->title }}</strong>
                                        ({{ $log->transaction->category?->name ?? '-' }} ·
                                        <span class="font-mono-num">Rp {{ number_format($log->transaction->amount, 0, ',', '.') }}</span>)
                                    </div>
                                @elseif ($log->status === 'chat' && ! empty($log->parsed_payload['reply']))
                                    <div class="text-muted line-clamp-2">{{ $log->parsed_payload['reply'] }}</div>
                                @elseif ($log->error_message)
                                    <div class="text-rose-700 dark:text-rose-400">{{ $log->error_message }}</div>
                                @else
                                    <span class="text-muted">-</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="text-center py-6 text-xs text-muted">Belum ada log pesan WhatsApp.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
</div>
@endsection
