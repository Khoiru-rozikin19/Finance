const path = require('path');
const fs = require('fs');
require('dotenv').config({ path: path.resolve(__dirname, '../.env') });

const {
    default: makeWASocket,
    useMultiFileAuthState,
    DisconnectReason,
    fetchLatestBaileysVersion,
    downloadMediaMessage,
    extractMessageContent,
    Browsers,
} = require('@whiskeysockets/baileys');
const express = require('express');
const pino = require('pino');
const QRCode = require('qrcode');

// Anti-crash protection
process.on('uncaughtException', (err) => {
    console.error('[FinBot WA] Uncaught Exception:', err?.message || err);
});
process.on('unhandledRejection', (reason) => {
    console.error('[FinBot WA] Unhandled Rejection:', reason?.message || reason);
});

const GATEWAY_PORT = Number(process.env.WA_GATEWAY_PORT || 3001);
const LARAVEL_PORT = Number(process.env.APP_PORT || 8000);
const WEBHOOK_URL = process.env.WA_LARAVEL_WEBHOOK_URL || `http://127.0.0.1:${LARAVEL_PORT}/api/wa/webhook`;
const LARAVEL_API_BASE = WEBHOOK_URL.replace(/\/wa\/webhook\/?$/, '');
const WEBHOOK_SECRET = process.env.WA_WEBHOOK_SECRET || '';

const authPath = path.join(__dirname, 'auth_info');
if (!fs.existsSync(authPath)) {
    fs.mkdirSync(authPath, { recursive: true });
}

let sock = null;
let connectionStatus = 'connecting'; // connecting | qr | ready
let latestQrDataUrl = null;
let connectedPhone = null;
let isConnecting = false;
let reconnectTimer = null;

// Cache LID <-> phone digits learned from contacts, chats & outgoing sends
const lidToPhoneMap = new Map();
const phoneToJidMap = new Map();
const phoneJidMapFile = path.join(authPath, 'phone-jid-map.json');

try {
    if (fs.existsSync(phoneJidMapFile)) {
        const saved = JSON.parse(fs.readFileSync(phoneJidMapFile, 'utf8'));
        if (saved && typeof saved === 'object') {
            for (const [phone, jid] of Object.entries(saved)) {
                if (phone && jid) {
                    phoneToJidMap.set(String(phone), String(jid));
                    if (String(jid).endsWith('@lid')) {
                        lidToPhoneMap.set(String(jid), String(phone));
                    }
                }
            }
        }
    }
} catch (_) {}

function persistPhoneJidMap() {
    try {
        const obj = Object.fromEntries(phoneToJidMap.entries());
        fs.writeFileSync(phoneJidMapFile, JSON.stringify(obj), 'utf8');
    } catch (_) {}
}

function savePhoneJidMapping(phone, jid) {
    const digits = extractPhoneDigits(phone);
    const cleanJid = String(jid || '').trim();
    if (!digits || !cleanJid) return;

    const normalizedJid = cleanJid.includes('@')
        ? `${cleanJid.split('@')[0].split(':')[0]}@${cleanJid.split('@')[1]}`
        : cleanJid;

    if (normalizedJid.endsWith('@lid')) {
        lidToPhoneMap.set(normalizedJid, digits);
    }

    if (phoneToJidMap.get(digits) !== normalizedJid) {
        const existing = phoneToJidMap.get(digits);
        if (!existing || normalizedJid.endsWith('@lid') || !existing.endsWith('@lid')) {
            phoneToJidMap.set(digits, normalizedJid);
            persistPhoneJidMap();
        }
    }
}

// Track message IDs sent by this bot so "Message Yourself" never loops
const sentMessageIds = new Set();
const trackSentId = (id) => {
    if (!id) return;
    sentMessageIds.add(id);
    if (sentMessageIds.size > 500) {
        const first = sentMessageIds.values().next().value;
        sentMessageIds.delete(first);
    }
};

function cleanupOldSocket() {
    if (sock) {
        try {
            sock.ev?.removeAllListeners();
            sock.ws?.close();
            sock.end?.(new Error('Cleaning up socket'));
        } catch (_) {}
        sock = null;
    }
}

function extractPhoneDigits(jid) {
    if (!jid) return '';
    return String(jid).split('@')[0].split(':')[0].replace(/\D+/g, '');
}

function rememberContactMapping(contact) {
    if (!contact) return;
    const lid = contact.lid || (String(contact.id || '').endsWith('@lid') ? contact.id : null);
    const pn = contact.phoneNumber || (String(contact.id || '').endsWith('@s.whatsapp.net') ? contact.id : null);
    if (lid && pn) {
        const digits = extractPhoneDigits(pn);
        if (digits) {
            savePhoneJidMapping(digits, lid);
        }
    }
}

async function resolveSenderPhone(currentSock, msg) {
    const key = msg.key || {};
    const jid = key.remoteJid || '';

    // 1. Explicit alternate/PN fields added in Baileys 6.7+
    const altCandidates = [key.senderPn, key.remoteJidAlt, key.participantAlt, key.participant];
    for (const candidate of altCandidates) {
        if (candidate && String(candidate).includes('@s.whatsapp.net')) {
            const digits = extractPhoneDigits(candidate);
            if (digits) {
                if (jid.endsWith('@lid')) {
                    savePhoneJidMapping(digits, jid);
                } else {
                    savePhoneJidMapping(digits, candidate);
                }
                return digits;
            }
        }
    }

    // 2. Standard phone JID directly in remoteJid
    if (jid.endsWith('@s.whatsapp.net')) {
        return extractPhoneDigits(jid);
    }

    // 3. Baileys internal signalRepository LID mapping
    if (jid.endsWith('@lid')) {
        try {
            const lidMapper = currentSock?.signalRepository?.lidMapping;
            if (lidMapper?.getPNForLID) {
                const pnJid = await Promise.resolve(lidMapper.getPNForLID(jid));
                const digits = extractPhoneDigits(pnJid);
                if (digits) {
                    savePhoneJidMapping(digits, jid);
                    return digits;
                }
            }
        } catch (_) {}

        // 4. Cached contact mapping
        if (lidToPhoneMap.has(jid)) {
            return lidToPhoneMap.get(jid);
        }
    }

    return extractPhoneDigits(jid);
}

async function connectToWhatsApp() {
    if (isConnecting) return;
    isConnecting = true;

    try {
        cleanupOldSocket();

        const { state, saveCreds } = await useMultiFileAuthState(authPath);
        let version = [2, 3000, 1017551065];
        try {
            const latest = await fetchLatestBaileysVersion();
            version = latest.version;
        } catch (_) {}

        sock = makeWASocket({
            version,
            auth: state,
            logger: pino({ level: 'error' }),
            browser: Browsers.ubuntu('FinBot Ledger'),
            syncFullHistory: false,
            markOnlineOnConnect: false,
            generateHighQualityLinkPreview: false,
            shouldIgnoreJid: (jid) => jid.endsWith('@broadcast') || jid.endsWith('@g.us') || jid.includes('status'),
            getMessage: async () => undefined,
            keepAliveIntervalMs: 25000,
            defaultQueryTimeoutMs: 60000,
            connectTimeoutMs: 60000,
            retryRequestDelayMs: 2000,
            printQRInTerminal: false,
        });

        sock.ev.on('connection.update', async (update) => {
            const { connection, lastDisconnect, qr } = update;

            if (qr) {
                connectionStatus = 'qr';
                try {
                    latestQrDataUrl = await QRCode.toDataURL(qr, { width: 260, margin: 1 });
                } catch (_) {
                    latestQrDataUrl = null;
                }
                console.log('[FinBot WA] QR Code baru siap di-scan dari halaman /whatsapp');
            }

            if (connection === 'close') {
                const statusCode = lastDisconnect?.error?.output?.statusCode;
                const shouldReconnect = statusCode !== DisconnectReason.loggedOut;

                connectionStatus = 'connecting';
                latestQrDataUrl = null;
                connectedPhone = null;

                clearTimeout(reconnectTimer);
                if (shouldReconnect) {
                    const delay = statusCode === DisconnectReason.restartRequired ? 1500 : 5000;
                    reconnectTimer = setTimeout(scheduleReconnect, delay);
                } else {
                    try {
                        if (fs.existsSync(authPath)) {
                            fs.rmSync(authPath, { recursive: true, force: true });
                        }
                    } catch (_) {}
                    reconnectTimer = setTimeout(scheduleReconnect, 3000);
                }
            } else if (connection === 'open') {
                connectionStatus = 'ready';
                latestQrDataUrl = null;
                connectedPhone = extractPhoneDigits(sock.user?.id || '');
                if (sock.user?.lid && connectedPhone) {
                    savePhoneJidMapping(connectedPhone, sock.user.lid.split(':')[0] + '@lid');
                }
                console.log(`[FinBot WA] Terhubung sebagai +${connectedPhone}`);
                setTimeout(() => { pollDueReminders(); }, 4000);
            }
        });

        sock.ev.on('creds.update', saveCreds);

        sock.ev.on('contacts.upsert', (contacts) => {
            for (const c of contacts || []) rememberContactMapping(c);
        });
        sock.ev.on('contacts.update', (contacts) => {
            for (const c of contacts || []) rememberContactMapping(c);
        });
        sock.ev.on('messaging-history.set', ({ contacts }) => {
            for (const c of contacts || []) rememberContactMapping(c);
        });

        sock.ev.on('messages.upsert', async ({ messages, type }) => {
            if (type !== 'notify' && type !== 'append') return;

            for (const msg of messages) {
                try {
                    if (!msg?.message || !msg?.key?.remoteJid) continue;
                    const jid = msg.key.remoteJid;
                    if (jid.endsWith('@g.us') || jid.endsWith('@broadcast') || jid.includes('status')) continue;

                    // Prevent replying to our own bot replies
                    if (msg.key.id && sentMessageIds.has(msg.key.id)) continue;

                    const botPhone = extractPhoneDigits(sock.user?.id || '');
                    const senderPhone = await resolveSenderPhone(sock, msg);
                    if (senderPhone && (jid.endsWith('@lid') || jid.endsWith('@s.whatsapp.net'))) {
                        savePhoneJidMapping(senderPhone, jid);
                    }
                    const botLidPrefix = sock.user?.lid ? sock.user.lid.split(':')[0] : '__none__';

                    const isSelfChat = Boolean(
                        msg.key.fromMe &&
                        botPhone &&
                        (senderPhone === botPhone || jid.includes(botLidPrefix))
                    );
                    if (msg.key.fromMe && !isSelfChat) continue;

                    const content = extractMessageContent(msg.message) || msg.message;
                    const text =
                        content.conversation ||
                        content.extendedTextMessage?.text ||
                        content.imageMessage?.caption ||
                        '';

                    let imageBase64 = null;
                    let mimeType = 'image/jpeg';

                    if (content.imageMessage) {
                        mimeType = content.imageMessage.mimetype || 'image/jpeg';
                        const buffer = await downloadMediaMessage(
                            msg,
                            'buffer',
                            {},
                            { logger: pino({ level: 'error' }), reuploadRequest: sock.updateMediaMessage }
                        );
                        imageBase64 = buffer.toString('base64');
                    }

                    if (!text.trim() && !imageBase64) continue;

                    const response = await fetch(WEBHOOK_URL, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-Finbot-Secret': WEBHOOK_SECRET,
                        },
                        body: JSON.stringify({
                            sender_number: senderPhone || botPhone,
                            message: text,
                            image_base64: imageBase64,
                            mime_type: mimeType,
                            is_self: isSelfChat,
                        }),
                    });

                    const data = await response.json().catch(() => null);
                    console.log(`[FinBot WA] Pesan jid=${jid} senderPn=${msg.key.senderPn || '-'} resolved=${senderPhone} -> HTTP ${response.status} status=${data?.status || '-'} error=${data?.error || '-'}`);

                    if (data && data.reply) {
                        const sent = await sock.sendMessage(jid, { text: data.reply }, { quoted: msg });
                        trackSentId(sent?.key?.id);
                    }
                } catch (err) {
                    console.error('[FinBot WA] Gagal memproses pesan:', err?.message || err);
                }
            }
        });
    } catch (err) {
        console.error('[FinBot WA] Init error:', err?.message || err);
        connectionStatus = 'connecting';
        clearTimeout(reconnectTimer);
        reconnectTimer = setTimeout(scheduleReconnect, 5000);
    } finally {
        isConnecting = false;
    }
}

function scheduleReconnect() {
    connectToWhatsApp().catch((err) => {
        console.error('[FinBot WA] Reconnect error:', err?.message || err);
    });
}

const app = express();
app.use(express.json());

app.get('/status', (req, res) => {
    res.json({
        status: connectionStatus,
        qr_data_url: latestQrDataUrl,
        phone: connectedPhone,
        timestamp: Date.now(),
    });
});

async function resolveCandidateTargetJids(digits) {
    const candidates = [];
    const pushUnique = (jid) => {
        const clean = String(jid || '').trim();
        if (!clean || !clean.includes('@')) return;
        const normalized = `${clean.split('@')[0].split(':')[0]}@${clean.split('@')[1]}`;
        if (!candidates.includes(normalized)) {
            candidates.push(normalized);
        }
    };

    // 1. Cached active JID learned from incoming chats / contacts (often @lid on Baileys 6.7+)
    if (phoneToJidMap.has(digits)) {
        pushUnique(phoneToJidMap.get(digits));
    }

    // 2. Reverse lookup in lidToPhoneMap
    for (const [lid, phone] of lidToPhoneMap.entries()) {
        if (phone === digits) {
            pushUnique(lid);
        }
    }

    // 3. Baileys internal signalRepository PN -> LID lookup
    try {
        const lidMapper = sock?.signalRepository?.lidMapping;
        if (lidMapper?.getLIDForPN) {
            const lid = await Promise.resolve(lidMapper.getLIDForPN(`${digits}@s.whatsapp.net`));
            if (lid) pushUnique(lid);
        }
    } catch (_) {}

    // 4. Connected account's own LID when notifying self
    if (connectedPhone && digits === connectedPhone && sock?.user?.lid) {
        pushUnique(`${sock.user.lid.split(':')[0]}@lid`);
    }

    // 5. Baileys onWhatsApp lookup (may return .lid or canonical .jid)
    try {
        if (typeof sock?.onWhatsApp === 'function') {
            const results = await sock.onWhatsApp(digits);
            if (Array.isArray(results)) {
                for (const item of results) {
                    if (item?.lid) pushUnique(item.lid);
                    if (item?.jid) pushUnique(item.jid);
                }
            }
        }
    } catch (_) {}

    // 6. Standard phone JID fallback
    pushUnique(`${digits}@s.whatsapp.net`);

    return candidates;
}

async function sendWhatsappText(to, message) {
    if (!sock || connectionStatus !== 'ready') {
        throw new Error('Gateway WhatsApp belum terhubung.');
    }

    const raw = String(to || '').trim();
    const digits = raw.replace(/\D+/g, '');
    if (!raw.includes('@') && !digits) {
        throw new Error('Nomor tujuan kosong.');
    }

    const candidates = raw.includes('@') ? [raw] : await resolveCandidateTargetJids(digits);
    const textPayload = { text: String(message || '') };
    let lastErr = null;

    for (const targetJid of candidates) {
        try {
            const sent = await sock.sendMessage(targetJid, textPayload);
            trackSentId(sent?.key?.id);
            if (digits) {
                savePhoneJidMapping(digits, targetJid);
            }
            return sent;
        } catch (err) {
            lastErr = err;
            console.warn(`[FinBot WA] Percobaan kirim ke ${targetJid} gagal (${err?.message || err}), coba kandidat lain...`);
        }
    }

    throw lastErr || new Error('Gagal mengirim pesan WhatsApp.');
}

let isPollingReminders = false;
async function pollDueReminders() {
    if (isPollingReminders || connectionStatus !== 'ready' || !sock) return;
    isPollingReminders = true;

    try {
        const res = await fetch(`${LARAVEL_API_BASE}/wa/reminders/tick`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-Finbot-Secret': WEBHOOK_SECRET,
            },
        });

        if (!res.ok) return;
        const data = await res.json().catch(() => null);
        const list = Array.isArray(data?.reminders) ? data.reminders : [];

        for (const item of list) {
            if (!item?.id || !item?.to || !item?.message) continue;
            try {
                await sendWhatsappText(item.to, item.message);
                await fetch(`${LARAVEL_API_BASE}/wa/reminders/${item.id}/sent`, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-Finbot-Secret': WEBHOOK_SECRET,
                    },
                });
                console.log(`[FinBot WA] Pengingat pesanan #${item.id} terkirim ke ${item.to} (ke-${item.attempt})`);
            } catch (sendErr) {
                console.error(`[FinBot WA] Gagal kirim pengingat #${item.id}:`, sendErr?.message || sendErr);
            }
        }
    } catch (_) {
        // Ignore transient network errors when web server restarts
    } finally {
        isPollingReminders = false;
    }
}

setInterval(() => {
    pollDueReminders();
}, 20000);

app.post('/send', async (req, res) => {
    const provided = req.header('X-Finbot-Secret') || '';
    if (WEBHOOK_SECRET && provided !== WEBHOOK_SECRET) {
        return res.status(401).json({ ok: false, error: 'Unauthorized' });
    }

    const { to, message } = req.body || {};
    if (!to || !message) {
        return res.status(400).json({ ok: false, error: 'Parameter to dan message wajib diisi.' });
    }

    try {
        await sendWhatsappText(to, message);
        res.json({ ok: true });
    } catch (err) {
        res.status(503).json({ ok: false, error: err?.message || 'Gagal mengirim pesan' });
    }
});

app.post('/disconnect', async (req, res) => {
    try {
        cleanupOldSocket();
        if (fs.existsSync(authPath)) {
            fs.rmSync(authPath, { recursive: true, force: true });
        }
        connectionStatus = 'connecting';
        latestQrDataUrl = null;
        connectedPhone = null;
        res.json({ success: true });
        setTimeout(scheduleReconnect, 1500);
    } catch (err) {
        res.status(500).json({ error: err?.message || 'Gagal disconnect' });
    }
});

app.listen(GATEWAY_PORT, '127.0.0.1', () => {
    console.log(`[FinBot WA] Gateway berjalan di http://127.0.0.1:${GATEWAY_PORT} -> webhook ${WEBHOOK_URL}`);
    scheduleReconnect();
});
