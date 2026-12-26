# Arsitektur Karcisa (TiketSync)

Dokumen ini menjelaskan arsitektur **Federated Multi-Service EAI** (*modular monolith* dengan batas layanan logis terisolasi) yang diterapkan Karcisa (judul resmi UAS: *TiketSync*) di atas **CodeIgniter `3.1.13`** dan **MySQL/MariaDB InnoDB**. Seluruh keputusan arsitektural utama juga terdokumentasi sebagai ADR di [`docs/adr/`](adr/).

> **Catatan *trade-off* arsitektur:** Satu basis kode dan satu instance MySQL/MariaDB dipilih secara sadar agar paket `.zip` BOC dapat dijalankan *offline zero-config* di XAMPP/Laragon tanpa Docker, Redis, atau orkestrator container, sambil tetap membuktikan pemisahan domain (`core_*`, `syncpay_*`, `gate_*`, `eai_*`), tanda tangan `HMAC-SHA256`, idempotensi webhook, dan *transactional outbox*.

## 1. Gambaran Umum Layanan

Alih-alih membangun monolith CRUD tunggal atau microservices polyglot yang sulit dijalankan secara offline, TiketSync membagi satu basis kode dan satu basis data menjadi **tiga layanan logis terisolasi** ditambah **satu lapisan observabilitas *append-only*** (lihat [ADR 0001](adr/0001-federated-eai-services-on-ci3.md)):

| Layanan | Prefiks Tabel | Model | Controller Utama | Tanggung Jawab |
|---|---|---|---|---|
| **Core & Inventory** | `core_*` | `Core_model` | `Catalog`, `Orders`, `Core_internal`, `Admin`, `Auth` | Katalog event, checkout tamu, *quota hold* InnoDB, penerima webhook pembayaran, CRUD admin, dan autentikasi staf |
| **SyncPay Gateway** | `syncpay_*` | `Syncpay_model` | `Syncpay` | Pembuatan `charge_id`, halaman bayar simulasi 1-tap, transisi status atomik, pengiriman webhook `HMAC-SHA256`, konsol resend & tamper |
| **Gate, Ticket & Outbox Hub** | `gate_*` | `Gate_model` | `Gate` | Penerbitan e-tiket `TS1`, QR SVG murni, check-in atomik satu kali pakai, void tiket, dan *transactional outbox* notifikasi |
| **EAI Observability** | `eai_*` | `Eai_model` | `Xray` | Pencatatan *wire log* lintas layanan *append-only* dengan redaksi PII/token rahasia untuk monitor `/xray` |

**Aturan isolasi ketat:**
- Tidak ada `JOIN` atau `FOREIGN KEY` yang melintasi prefiks tabel (`core_*`, `syncpay_*`, `gate_*`, `eai_*`).
- Setiap komunikasi lintas layanan harus melewati `InternalHttpClient` (REST / Webhook bertanda tangan `HMAC-SHA256`) atau antarmuka *seam/adapter*.
- `APP_QR_SECRET` hanya dibaca di dalam modul Gate (`TicketSignerModule`); layanan Core dan SyncPay tidak pernah menyimpannya atau menandatangani QR sendiri.
- Token QR mentah (`TS1.<32hex>.<64hex>`) tidak pernah disimpan sebagai plaintext di basis data (`gate_tickets`, `gate_outbox_messages`, `gate_scan_audits`, maupun `eai_wire_logs`).

## 2. Pola Seam & Adapter

Seluruh dependensi lintas layanan maupun kanal eksternal dibungkus antarmuka di [`application/libraries/tiketsync/`](../application/libraries/tiketsync/):

| Seam (Interface) | Adapter Implementasi | Fungsi |
|---|---|---|
| `PaymentGatewaySeam` | `SyncPayLocalAdapter` | Pembuatan dan pembacaan *charge* ke layanan SyncPay melalui `InternalHttpClient` |
| `TicketFulfillmentSeam` | `GateHttpFulfillmentAdapter` | Penerbitan e-tiket idempoten (`/gate/api/v1/issue`) dan pengambilan tiket untuk halaman pass |
| `NotificationChannelSeam` | `InAppMailboxAdapter`, `SmtpEmailAdapter`, `WhatsAppWebhookAdapter` | Pengiriman e-tiket dari *transactional outbox* (`IN_APP_MAILBOX` selalu aktif; SMTP & WA opsional via env) |

### Daftar Modul Inti (`application/libraries/tiketsync/`)

- `HmacSigner.php` — Penandatanganan dan verifikasi kanonik `HMAC-SHA256` request (`hash_equals()`), validasi *replay window* (`300` detik), serta derivasi token akses pesanan stateless (`?k=`).
- `InternalHttpClient.php` — Klien HTTP antar-layanan ber-HMAC dengan dukungan *dual transport* (`curl` TCP nyata vs `LocalSignedHttpKernel`).
- `LocalSignedHttpKernel.php` & `LocalServiceRouter.php` — Router HTTP in-process bertanda tangan untuk mencegah deadlock self-call pada PHP single-worker Windows (`php-cgi.exe` / `php -S`).
- `InventoryHoldModule.php` — Pengelolaan kuota dengan *pessimistic lock* InnoDB, batas maksimal `4` tiket per order, dan reklamasi *hold* kadaluarsa secara inline.
- `SyncPayEngine.php` — Mesin tagihan simulasi (kanal `QRIS`, `VA_BCA`, `VA_MANDIRI`, `EWALLET`), konfirmasi atomik, dan pengirim webhook beserta mode *tampered test*.
- `WebhookReceiverModule.php` — Penerima webhook `PAYMENT_PAID` / `PAYMENT_FAILED` / `PAYMENT_EXPIRED` dengan deduplikasi `core_processed_webhooks`, pemulihan `PAID_PENDING_FULFILLMENT`, dan penanganan konflik bayar terlambat (`PAID_LATE_CONFLICT`).
- `TicketSignerModule.php` — Generator `ticket_public_id` 128-bit, penandatangan/verifikator token `TS1`, penerbit tiket idempoten, dan penulis pesan outbox metadata-only.
- `PureSvgQr.php` — Encoder QR ISO/IEC 18004 berbasis SVG murni dalam PHP (tanpa `ext-gd` maupun `imagick`).
- `GateCheckInModule.php` — Verifikasi token `TS1`, pembatasan `event_ref`, penguncian atomik `UPDATE ... WHERE status='ISSUED'`, pencatatan `gate_scan_audits`, serta proses `void`.
- `OutboxDispatcherModule.php` — Dispatcher antrean outbox dengan *atomic row leasing* (`locked_until` + `claim_token`, default lease `30` detik) dan backoff retry `10s → 30s → 120s` (maksimal `3` percobaan).
- `EaiTelemetryModule.php` — Pencatat *integration hop* ke `eai_wire_logs` dengan redaksi kunci sensitif (`qr_token`, `secret`, `password`, `signature`, `authorization`, `charge_id`, `k`) serta masking email, nomor telepon, dan nama pembeli.
- `RateLimiter.php` — Pembatas laju *sliding window* berbasis file (`application/cache/ratelimit_*.json`) dengan `flock()`, GC probabilistik, dan trust header proxy Cloudflare opsional (`TRUST_CF_HEADERS=1`).

## 3. Konsistensi Konkurensi & Global Lock Order

Untuk mencegah *overselling*, *double-reclaim*, dan *AB-BA deadlock* (MySQL Error `1213`) tanpa Redis atau cron wajib (lihat [ADR 0003](adr/0003-pessimistic-innodb-quota-hold-with-inline-expiry.md)), setiap transaksi tulis pada layanan Core mematuhi urutan penguncian global yang seragam:

1. Kunci baris `core_ticket_tiers` dengan `SELECT ... FOR UPDATE`.
2. Kunci baris `core_orders` terkait dengan `SELECT ... FOR UPDATE`.
3. Lakukan reklamasi *hold* kadaluarsa secara inline menggunakan guard `WHERE held_quota >= ?` agar aman pada *strict mode*.
4. **Selalu** lakukan panggilan HTTP eksternal (ke SyncPay atau Gate) **di luar** transaksi/row lock basis data.

### Status Siklus Hidup

```mermaid
stateDiagram-v2
    [*] --> HELD: POST /checkout (hold kuota)
    HELD --> EXPIRED: Hold lewat batas / PAYMENT_EXPIRED
    HELD --> CANCELLED: PAYMENT_FAILED
    HELD --> PAID_PENDING_FULFILLMENT: PAYMENT_PAID diterima (Gate /issue belum selesai)
    PAID_PENDING_FULFILLMENT --> PAID: Gate /issue sukses
    EXPIRED --> PAID_LATE_CONFLICT: PAYMENT_PAID terlambat (kuota tidak mencukupi / konflik)
    PAID --> [*]
    CANCELLED --> [*]
    PAID_LATE_CONFLICT --> [*]
```

## 4. Dual Transport Antar-Layanan (`InternalHttpClient`)

Pemilihan transport ditentukan oleh `INTERNAL_TRANSPORT` (`auto` | `curl` | `local`):
- **Linux / VPS produksi (`PHP_OS_FAMILY !== 'Windows'`):** mode `auto` **selalu** memakai TCP `curl` nyata. Pada VPS, `INTERNAL_BASE_URL=http://127.0.0.1:8088` mengarahkan hop ke server block loopback lokal Nginx agar tidak terkena redirect `301` HTTPS atau *Bot Fight Mode* Cloudflare, sembari mempertahankan header `Host` dan `X-Forwarded-Proto: https`.
- **Windows multi-port (misalnya stress test 3 port `18081`/`18082`/`18083`):** ketika host:port target berbeda dari host:port server pemanggil, mode `auto` tetap memakai TCP `curl` nyata.
- **Windows single-worker (Apache `php-cgi` / `php -S` 1 port):** saat target menunjuk ke host:port yang sama dengan dirinya sendiri, mode `auto` otomatis beralih ke `LocalSignedHttpKernel` agar tidak deadlock, dengan verifikasi HMAC dan pencatatan telemetri yang tetap aktif penuh.

## 5. Kompatibilitas Lintas Runtime (PHP 7.4 / 8.3 & Timezone WIB)

Rincian lengkap ada di [ADR 0004](adr/0004-cross-runtime-php74-php83-nginx-cloudflared.md):

1. **Patch `#[AllowDynamicProperties]` pada 21 berkas `system/` CodeIgniter `3.1.13`:**
   - `system/core/`: `Benchmark`, `Config`, `Controller`, `Exceptions`, `Hooks`, `Input`, `Lang`, `Loader`, `Log`, `Model`, `Output`, `Router`, `Security`, `URI`, `Utf8`
   - `system/database/`: `DB_driver`, `DB_query_builder`, `DB_result`
   - `system/libraries/`: `Email`, `Form_validation`, `Session/Session`
2. **Penekanan `E_DEPRECATED` / `E_USER_DEPRECATED`:** diterapkan di [`index.php`](../index.php) dan pool PHP-FPM (`error_reporting = 6135`) agar notice PHP 8.x tidak merusak output JSON, webhook, maupun header cookie.
3. **Satu sumber waktu WIB (`+07:00`):** `date_default_timezone_set('Asia/Jakarta')` di front controller/CLI/controller dan `SET SESSION time_zone = "+07:00"` via `MYSQLI_INIT_COMMAND` pada driver `mysqli`.
4. **Deteksi HTTPS proxy-aware:** `is_https_request()` dan `detect_base_url()` di [`application/config/tiketsync.php`](../application/config/tiketsync.php) memeriksa `HTTPS`, `SERVER_PORT`, `HTTP_X_FORWARDED_PROTO`, `HTTP_X_FORWARDED_SSL`, `HTTP_FRONT_END_HTTPS`, dan `HTTP_CF_VISITOR`.
5. **Keamanan CSRF & cookie:** `cookie_httponly = TRUE`, `cookie_samesite = 'Lax'`, `cookie_secure = is_https_request($_SERVER)`, `csrf_regenerate = FALSE` (token per sesi untuk kenyamanan multi-tab & pemindaian cepat), serta `csrf_exclude_uris` khusus endpoint internal/webhook bertanda tangan HMAC.

## 6. Architecture Decision Records (ADR)

- [0001 — Federated Multi-Service di Atas Satu CodeIgniter 3](adr/0001-federated-eai-services-on-ci3.md)
- [0002 — QR SVG Murni Bertanda Tangan HMAC dan Atomic Single-Use Check-In](adr/0002-stateless-hmac-svg-qr-and-atomic-checkin.md)
- [0003 — Pessimistic Lock InnoDB dengan Reklamasi Hold Inline](adr/0003-pessimistic-innodb-quota-hold-with-inline-expiry.md)
- [0004 — Kompatibilitas Lintas Runtime PHP 7.4 / 8.3, Nginx, Cloudflare Tunnel, dan MariaDB 10.11](adr/0004-cross-runtime-php74-php83-nginx-cloudflared.md)
