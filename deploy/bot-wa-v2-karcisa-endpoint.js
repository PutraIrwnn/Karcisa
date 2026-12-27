'use strict';

/**
 * Bridge endpoint HTTP lokal untuk repo bot-wa-v2 (Baileys).
 * Zero external dependency (memakai modul bawaan Node.js `http` & `crypto`).
 *
 * Cara pasang di PutraIrwnn/bot-wa-v2:
 * 1. Salin file ini ke folder root bot-wa-v2 sebagai `karcisaWebhook.js`.
 * 2. Tambahkan ke `.env` bot-wa-v2:
 *      KARCISA_WA_PORT=3009
 *      KARCISA_WA_TOKEN=ganti-dengan-token-acak-panjang
 * 3. Di `index.js` bot-wa-v2, panggil setelah `sock` terhubung (`connection === 'open'`):
 *      const { startKarcisaServer, setSocket } = require('./karcisaWebhook');
 *      startKarcisaServer();
 *      setSocket(sock); // di dalam connectToWhatsApp() setiap socket baru dibuat
 * 4. Di pool PHP-FPM VPS Karcisa (`/etc/php/8.3/fpm/pool.d/tiketsync.conf`):
 *      env[WA_WEBHOOK_URL] = http://127.0.0.1:3009/send
 *      env[WA_WEBHOOK_BEARER_TOKEN] = <sama dengan KARCISA_WA_TOKEN>
 */

const http = require('http');
const crypto = require('crypto');

let activeSocket = null;
let serverStarted = false;

function setSocket(sock) {
    activeSocket = sock;
}

function normalizeWaJid(rawPhone) {
    let digits = String(rawPhone || '').replace(/\D+/g, '');
    if (!digits) return null;
    if (digits.startsWith('0')) {
        digits = '62' + digits.slice(1);
    } else if (digits.startsWith('8')) {
        digits = '62' + digits;
    }
    if (digits.length < 9 || digits.length > 15) {
        return null;
    }
    return `${digits}@s.whatsapp.net`;
}

function verifyBearer(authHeader, expectedToken) {
    if (!expectedToken) return false;
    const match = /^Bearer\s+(.+)$/i.exec(String(authHeader || '').trim());
    if (!match) return false;
    const provided = Buffer.from(match[1], 'utf8');
    const expected = Buffer.from(expectedToken, 'utf8');
    if (provided.length !== expected.length) return false;
    return crypto.timingSafeEqual(provided, expected);
}

function sendJson(res, status, body) {
    const raw = JSON.stringify(body);
    res.writeHead(status, {
        'Content-Type': 'application/json; charset=utf-8',
        'Content-Length': Buffer.byteLength(raw),
    });
    res.end(raw);
}

function startKarcisaServer() {
    if (serverStarted) return;
    const port = Number(process.env.KARCISA_WA_PORT || 3009);
    const token = String(process.env.KARCISA_WA_TOKEN || '').trim();

    if (!token) {
        console.warn('[Karcisa WA Bridge] KARCISA_WA_TOKEN belum diisi; server tetap ditolak sampai token diset.');
    }

    const server = http.createServer((req, res) => {
        if (req.method === 'GET' && req.url === '/health') {
            return sendJson(res, 200, { ok: true, connected: Boolean(activeSocket) });
        }

        if (req.method !== 'POST' || req.url !== '/send') {
            return sendJson(res, 404, { ok: false, error: 'not_found' });
        }

        if (!verifyBearer(req.headers.authorization, token)) {
            return sendJson(res, 401, { ok: false, error: 'unauthorized' });
        }

        let body = '';
        let tooLarge = false;
        req.on('data', (chunk) => {
            body += chunk;
            // Allow up to 1 MB JSON body for in-memory base64 PDF e-tickets (never persisted to disk).
            if (body.length > 1048576) {
                tooLarge = true;
                req.destroy();
            }
        });

        req.on('end', async () => {
            if (tooLarge) {
                return sendJson(res, 413, { ok: false, error: 'payload_too_large' });
            }
            let payload;
            try {
                payload = JSON.parse(body || '{}');
            } catch {
                return sendJson(res, 400, { ok: false, error: 'invalid_json' });
            }

            const jid = normalizeWaJid(payload.to);
            const message = String(payload.message || '').trim();
            if (!jid || !message) {
                return sendJson(res, 422, { ok: false, error: 'invalid_to_or_message' });
            }
            if (!activeSocket) {
                return sendJson(res, 503, { ok: false, error: 'wa_socket_not_ready' });
            }

            try {
                let content;
                if (typeof payload.pdf_base64 === 'string' && payload.pdf_base64.trim() !== '') {
                    const pdfBuffer = Buffer.from(payload.pdf_base64, 'base64');
                    if (pdfBuffer.length < 5 || pdfBuffer.subarray(0, 5).toString('ascii') !== '%PDF-') {
                        return sendJson(res, 422, { ok: false, error: 'invalid_pdf_payload' });
                    }
                    const rawName = String(payload.pdf_filename || `Karcisa-${payload.order_code || 'tiket'}.pdf`);
                    const safeName = rawName.replace(/[^A-Za-z0-9._-]+/g, '-').replace(/^-+|-+$/g, '') || 'Karcisa-tiket.pdf';
                    content = {
                        document: pdfBuffer,
                        mimetype: 'application/pdf',
                        fileName: safeName.toLowerCase().endsWith('.pdf') ? safeName : `${safeName}.pdf`,
                        caption: message,
                    };
                } else {
                    content = { text: message };
                }

                const sent = await activeSocket.sendMessage(jid, content);
                return sendJson(res, 200, {
                    ok: true,
                    to: jid,
                    order_code: payload.order_code || null,
                    mode: content.document ? 'pdf_document' : 'text',
                    message_id: sent?.key?.id || null,
                });
            } catch (err) {
                console.error('[Karcisa WA Bridge] Gagal kirim pesan:', err.message);
                return sendJson(res, 502, { ok: false, error: 'send_failed' });
            }
        });
    });

    // Listen STRICTLY on loopback 127.0.0.1 so the bot endpoint is never exposed to the public internet.
    server.listen(port, '127.0.0.1', () => {
        serverStarted = true;
        console.log(`[Karcisa WA Bridge] Listening on http://127.0.0.1:${port}/send`);
    });
}

module.exports = { startKarcisaServer, setSocket, normalizeWaJid };
