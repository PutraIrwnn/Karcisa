# Referensi API, Kontrak HMAC & CLI

Seluruh rute aplikasi didefinisikan pada [`application/config/routes.php`](../application/config/routes.php).

## 1. Kontrak Tanda Tangan Kanonik (`HMAC-SHA256`)

Digunakan oleh [`HmacSigner`](../application/libraries/tiketsync/HmacSigner.php) untuk komunikasi antar-layanan (`INTERNAL_EAI_SECRET`) dan webhook pembayaran (`SYNCPAY_WEBHOOK_SECRET`).

### String Kanonik

```text
{timestamp}\n{UPPER(HTTP_METHOD)}\n{normalizedPathAndQuery}\n{sha256_hex(rawBody)}
```

- `normalizedPathAndQuery`: path dimulai dengan `/`, tanpa skema/host/fragment, tetap menyertakan query string bila ada.
- `sha256_hex(rawBody)`: hash SHA-256 huruf kecil dari body HTTP mentah (string kosong `""` untuk `GET`/`HEAD`/`DELETE` tanpa body).
- Verifikasi menggunakan `hash_equals()` (*constant-time*).
- Batas selisih waktu (*replay window*): **`300` detik**.

### Header Antar-Layanan

| Header | Wajib | Keterangan |
|---|---|---|
| `X-Service-Timestamp` | Ya | Unix epoch detik saat request ditandatangani |
| `X-Service-Signature` | Ya | `hash_hmac('sha256', canonicalString, secret)` |
| `X-Correlation-ID` | Disarankan | ID pelacakan tunggal end-to-end (otomatis dibuat jika kosong) |
| `X-Source-Service` | Disarankan | `CORE`, `SYNCPAY`, `GATE`, `OUTBOX`, atau `CLIENT` |
| `X-Idempotency-Key` | Webhook / Mutasi | Penanda deduplikasi pesan |

Header respons diagnostik yang dapat dikembalikan server internal: `X-Hmac-Status` (`VALID` / `INVALID` / `NA`), `X-Idempotency-Status` (`NEW` / `DUPLICATE` / `NA`), dan `X-Telemetry-Logged: 1`.

### Format Token QR (`TS1`)

```text
TS1.<ticket_public_id_32hex>.<hmac_sha256_64hex>
```

Signature dihitung sebagai:

```text
hash_hmac('sha256', 'TS1.' . ticket_public_id, APP_QR_SECRET)
```

Total panjang token adalah **101 karakter**. Nilai ini selalu dihitung ulang *in-memory* oleh `TicketSignerModule` dan tidak pernah disimpan mentah di basis data.

### Token Akses Pesanan Stateless (`?k=`)

Untuk membuka halaman pesanan lintas perangkat tanpa login, `HmacSigner::deriveOrderAccessToken()` menghitung:

```text
hash_hmac('sha256', 'order_access:' . order_code . ':' . access_salt, ORDER_ACCESS_SECRET)
```

---

## 2. Rute Publik Pembeli & Observabilitas

| Method | Path | Controller | Proteksi | Keterangan |
|---|---|---|---|---|
| `GET` | `/` | `Catalog::index` | Publik | Katalog event `PUBLISHED` |
| `GET` | `/event/{slug}` | `Catalog::event` | Publik | Detail event & pilihan *ticket tier* |
| `POST` | `/checkout` | `Catalog::checkout` | CSRF | Buat order baru (1–4 tiket), tahan kuota, buat charge SyncPay |
| `GET` | `/order/{order_code}` | `Orders::show` | Cookie `HttpOnly` / `?k=` HMAC | Halaman pass & e-tiket SVG QR |
| `GET` | `/order/{order_code}/status` | `Orders::status` | Cookie `HttpOnly` / `?k=` HMAC | Polling status order (JSON) |
| `POST` | `/order/{order_code}/reconcile` | `Orders::reconcile` | Cookie / `?k=` + CSRF | Rekonsiliasi status pembayaran/penerbitan tiket |
| `GET` | `/syncpay/pay/{charge_id}` | `Syncpay::pay` | Publik | Halaman pembayaran simulasi SyncPay (QRIS / VA / E-Wallet) |
| `POST` | `/syncpay/pay/{charge_id}/confirm` | `Syncpay::confirm` | CSRF | Simulasi bayar 1-tap, memicu webhook bertanda tangan ke Core |
| `GET` | `/xray` | `Xray::index` | Publik (read-only) | Halaman monitor arsitektur & *Live EAI X-Ray* |
| `GET` | `/api/xray/stream?after_id={id}` | `Xray::stream` | Publik (read-only) | Stream JSON `eai_wire_logs` yang sudah disamarkan |

---

## 3. Rute Staf / Mission Control

Seluruh rute staf dilindungi `MY_Controller::requireStaff($allowedRoles)` (redirect ke `/auth/login` untuk HTML, HTTP `401`/`403` JSON untuk API) serta proteksi CSRF CI3.

| Method | Path | Peran | Keterangan |
|---|---|---|---|
| `GET\|POST` | `/auth/login` | Publik | Halaman dan submit login staf |
| `POST` | `/auth/logout` | Staf | Logout sesi staf (wajib `POST`) |
| `GET` | `/admin` | `ADMIN` | Dashboard KPI operasional, alert konflik, daftar order & kontrol void |
| `GET` | `/admin/events` | `ADMIN` | Konsol manajemen event & *ticket tier* |
| `POST` | `/admin/events/create` | `ADMIN` | Tambah event baru (opsional dengan tier awal) |
| `POST` | `/admin/events/{id}/status` | `ADMIN` | Ubah status event (`DRAFT`, `PUBLISHED`, `CLOSED`) |
| `POST` | `/admin/tiers/create` | `ADMIN` | Tambah *ticket tier* pada event yang ada |
| `POST` | `/admin/tickets/{ticket_public_id}/void` | `ADMIN` | Cabut tiket `ISSUED` melalui panggilan REST ber-HMAC ke Gate |
| `GET` | `/admin/mailbox` | `ADMIN` | Tampilan outbox `IN_APP_MAILBOX` dengan pratinjau QR SVG langsung |
| `GET` | `/syncpay/console` | `ADMIN` | Konsol riwayat tagihan & webhook SyncPay |
| `POST` | `/syncpay/console/resend/{charge_id}` | `ADMIN` | Kirim ulang webhook idempoten (`PAYMENT_PAID`) |
| `POST` | `/syncpay/console/tamper/{charge_id}` | `ADMIN` | Uji kirim webhook dengan tanda tangan palsu (harus ditolak `401`) |
| `GET` | `/gate/scanner` | `GATE`, `ADMIN` | Antarmuka pemindai kamera `html5-qrcode` + fallback input manual/USB |
| `POST` | `/gate/api/v1/checkin` | `GATE`, `ADMIN` | Check-in atomik QR `TS1` (`VALID` `200`, `DUPLICATE` `409`, `INVALID_SIGNATURE` `401`, `NOT_FOUND` `404`) |
| `POST` | `/gate/outbox/dispatch` | `ADMIN` | Pemicu manual pengiriman antrean outbox (`SMTP_EMAIL` / `WA_WEBHOOK`) |

---

## 4. Rute Internal Antar-Layanan & Webhook

Seluruh rute ini dikecualikan dari CSRF (`csrf_exclude_uris` pada [`application/config/config.php`](../application/config/config.php)) dan diverifikasi menggunakan tanda tangan kanonik `HMAC-SHA256`. Pada server Nginx publik `:80`, seluruh rute internal selain `/api/webhooks/syncpay` dan `/gate/api/v1/checkin` **diblokir `403`** dan hanya dapat diakses melalui server loopback `http://127.0.0.1:8088`.

| Method | Path | Secret HMAC | Layanan Tujuan | Keterangan |
|---|---|---|---|---|
| `POST` | `/api/webhooks/syncpay` | `SYNCPAY_WEBHOOK_SECRET` | Core | Penerima notifikasi `PAYMENT_PAID`, `PAYMENT_FAILED`, `PAYMENT_EXPIRED` |
| `GET` | `/api/internal/events` | `INTERNAL_EAI_SECRET` | Core | Daftar event internal |
| `GET` | `/api/internal/summary` | `INTERNAL_EAI_SECRET` | Core | Ringkasan KPI Core |
| `POST` | `/syncpay/api/v1/charges` | `INTERNAL_EAI_SECRET` | SyncPay | Buat atau ambil tagihan secara idempoten |
| `GET` | `/syncpay/api/v1/charges/{charge_id}` | `INTERNAL_EAI_SECRET` | SyncPay | Cek status tagihan |
| `POST` | `/gate/api/v1/issue` | `INTERNAL_EAI_SECRET` | Gate | Terbitkan `qty` e-tiket secara idempoten + tulis outbox metadata-only |
| `GET` | `/gate/api/v1/orders/{order_code}/tickets` | `INTERNAL_EAI_SECRET` | Gate | Ambil tiket milik order beserta `qr_token` yang ditandatangani *in-memory* |
| `GET` | `/gate/api/v1/tickets` | `INTERNAL_EAI_SECRET` | Gate | Daftar tiket terbaru tanpa token QR bertanda tangan |
| `GET` | `/gate/api/v1/outbox` | `INTERNAL_EAI_SECRET` | Gate | Metadata outbox terbaru + pratinjau QR in-memory |
| `GET` | `/gate/api/v1/summary` | `INTERNAL_EAI_SECRET` | Gate | Ringkasan KPI Gate |
| `POST` | `/gate/api/v1/tickets/{ticket_public_id}/void` | `INTERNAL_EAI_SECRET` | Gate | Ubah status tiket `ISSUED` menjadi `VOIDED` |

> **Catatan keamanan Nginx:** Permintaan publik ke `/index.php/*` ditolak `404`, sedangkan alias controller/method mentah CI3 (`/core_internal/*`, `/syncpay/api_*`, `/gate/api_issue`, dll.) ditolak `403`.

---

## 5. Perintah CLI Opsional (`Cli.php`)

Controller [`application/controllers/Cli.php`](../application/controllers/Cli.php) menolak akses web (`is_cli()` check) dan dapat dijalankan manual maupun lewat crontab VPS:

```bash
# Proses hingga N pesan outbox yang jatuh tempo (default 10, rentang 1..50)
php index.php cli outbox_dispatch 10

# Reklamasi seluruh quota hold yang telah melewati hold_expires_at
php index.php cli reclaim_holds
```

Keluaran kedua perintah berupa satu baris JSON terstruktur, misalnya:

```json
{"ok":true,"task":"reclaim_holds","reclaimed_seats":3}
```
