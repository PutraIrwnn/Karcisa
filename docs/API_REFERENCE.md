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
| `GET` | `/` | `Catalog::index` | Publik | Katalog event `PUBLISHED` dari penyelenggara aktif |
| `GET` | `/event/{slug}` | `Catalog::event` | Publik | Detail event & pilihan *ticket tier* |
| `POST` | `/checkout` | `Catalog::checkout` | CSRF + `RateLimiter` (`429`) | Buat order baru (1–4 tiket), tahan kuota, buat charge SyncPay |
| `GET\|POST` | `/tiket-saya` | `Orders::my_tickets` | Publik + `RateLimiter` (`429`) | Daftar pesanan di cookie perangkat & pencarian `kode pesanan + email` |
| `GET` | `/order/{order_code}` | `Orders::show` | Cookie `HttpOnly` / `?k=` HMAC | Halaman pass & e-tiket SVG QR (TTL cookie 30 hari) |
| `GET` | `/order/{order_code}/status` | `Orders::status` | Cookie `HttpOnly` / `?k=` HMAC | Polling status order (JSON, baca saja) |
| `POST` | `/order/{order_code}/reconcile` | `Orders::reconcile` | Cookie / `?k=` + CSRF | Rekonsiliasi status pembayaran/penerbitan tiket |
| `GET` | `/syncpay/pay/{charge_id}` | `Syncpay::pay` | Publik (capability 128-bit) | Halaman simulasi pembayaran SyncPay (QRIS / VA / E-Wallet) |
| `GET` | `/syncpay/pay/{charge_id}/status` | `Syncpay::pay_status` | Publik (read-only) | Polling status pembayaran & indikator `should_process` (nol DB write) |
| `POST` | `/syncpay/pay/{charge_id}/process` | `Syncpay::pay_process` | CSRF | Pemicu penyelesaian otomatis pembayaran setelah `SYNCPAY_AUTO_SETTLE_SECONDS` |
| `POST` | `/syncpay/pay/{charge_id}/confirm` | `Syncpay::confirm` | CSRF (terkunci untuk publik) | Pindah kanal (`switch_channel`), atau konfirmasi langsung bila `ADMIN` / `SYNCPAY_ALLOW_DIRECT_CONFIRM=1` |
| `GET` | `/panel` | `Auth::login` | Publik + `RateLimiter` (`429`) | Alias portal login staf (terpisah dari navigasi pembeli) |
| `GET` | `/xray` atau `/panel/xray` | `Xray::index` | Publik (read-only) | Halaman monitor arsitektur & *Live EAI X-Ray* |
| `GET` | `/api/xray/stream?after_id={id}` | `Xray::stream` | Publik (read-only, cache 2 dtk) | Stream JSON `eai_wire_logs` yang sudah disamarkan |

---

## 3. Rute Staf / Mission Control

Seluruh rute staf dilindungi `MY_Controller::requireStaff($allowedRoles)` (memverifikasi ulang `is_active` staf dan penyelenggara ke DB pada setiap request, redirect ke `/auth/login` untuk HTML, HTTP `401`/`403` JSON untuk API) serta proteksi CSRF CI3.

| Method | Path | Peran | Keterangan |
|---|---|---|---|
| `GET\|POST` | `/auth/login` atau `/panel` | Publik + `RateLimiter` (`429`) | Halaman dan submit login staf |
| `POST` | `/auth/logout` | Staf | Logout sesi staf (wajib `POST`) |
| `GET` | `/admin` | `ADMIN`, `ORGANIZER` | Dashboard KPI operasional, kalkulator potongan/pajak, alert konflik, daftar order & kontrol void (di-scope `organizer_id` untuk `ORGANIZER`) |
| `GET` | `/admin/events` | `ADMIN`, `ORGANIZER` | Konsol manajemen event & *ticket tier* |
| `POST` | `/admin/events/create` | `ADMIN`, `ORGANIZER` | Tambah event baru (`ORGANIZER` wajib `permit_ref` & otomatis `PENDING_REVIEW`) |
| `POST` | `/admin/events/{id}/status` | `ADMIN`, `ORGANIZER` | Ubah status event (`ADMIN`: semua status, `REJECTED` wajib `review_note`; `ORGANIZER`: hanya `DRAFT`↔`PENDING_REVIEW` & resubmit dari `REJECTED`) |
| `POST` | `/admin/tiers/create` | `ADMIN`, `ORGANIZER` | Tambah *ticket tier* (`ORGANIZER` hanya pada event `DRAFT` / `PENDING_REVIEW` miliknya) |
| `POST` | `/admin/tickets/{ticket_public_id}/void` | `ADMIN`, `ORGANIZER` | Cabut tiket `ISSUED` melalui panggilan REST ber-HMAC ke Gate (verifikasi kepemilikan via `?ticket_public_id=`) |
| `GET` | `/admin/organizers` | `ADMIN` | Manajemen profil penyelenggara & akun staf |
| `POST` | `/admin/organizers/create` | `ADMIN` | Tambah profil penyelenggara baru |
| `POST` | `/admin/organizers/{id}/status` | `ADMIN` | Aktif/nonaktifkan penyelenggara (kill-switch `is_active`) |
| `POST` | `/admin/staff/create` | `ADMIN` | Tambah akun `ADMIN`, `ORGANIZER`, atau `GATE` (password 8–72 byte) |
| `GET` | `/admin/mailbox` | `ADMIN` | Tampilan outbox `IN_APP_MAILBOX` dengan pratinjau QR SVG langsung |
| `GET` | `/syncpay/console` | `ADMIN` | Konsol riwayat tagihan & webhook SyncPay |
| `POST` | `/syncpay/console/resend/{charge_id}` | `ADMIN` | Kirim ulang webhook idempoten (`PAYMENT_PAID`) |
| `POST` | `/syncpay/console/tamper/{charge_id}` | `ADMIN` | Uji kirim webhook dengan tanda tangan palsu (harus ditolak `401`) |
| `GET` | `/gate/scanner` | `GATE`, `ORGANIZER`, `ADMIN` | Antarmuka pemindai kamera `html5-qrcode` + fallback input manual/USB (scoped per `organizer_id` jika terikat) |
| `POST` | `/gate/api/v1/checkin` | `GATE`, `ORGANIZER`, `ADMIN` | Check-in atomik QR `TS1` (`VALID` `200`, `DUPLICATE` `409`, `INVALID_SIGNATURE` `401`, `NOT_FOUND` `404`) |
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
| `GET` | `/gate/api/v1/tickets` | `INTERNAL_EAI_SECRET` | Gate | Daftar tiket terbaru tanpa token QR bertanda tangan (mendukung `limit`, `order_code`, `event_refs`, `ticket_public_id`) |
| `GET` | `/gate/api/v1/outbox` | `INTERNAL_EAI_SECRET` | Gate | Metadata outbox terbaru + pratinjau QR in-memory |
| `GET` | `/gate/api/v1/summary` | `INTERNAL_EAI_SECRET` | Gate | Ringkasan KPI Gate (mendukung filter `event_refs`) |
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
