# Karcisa (platform web TiketSync)

[![PHP](https://img.shields.io/badge/PHP-7.4%20%7C%208.3-777BB4?logo=php&logoColor=white)](#kompatibilitas-runtime)
[![CodeIgniter](https://img.shields.io/badge/CodeIgniter-3.1.13-EF4223?logo=codeigniter&logoColor=white)](docs/ARCHITECTURE.md)
[![Database](https://img.shields.io/badge/MySQL%20%7C%20MariaDB-InnoDB%20utf8mb4-4479A1?logo=mysql&logoColor=white)](docs/DATABASE_SCHEMA.md)
[![QR Engine](https://img.shields.io/badge/QR-Pure--PHP%20SVG%20(No%20ext--gd)-0F766E)](docs/ARCHITECTURE.md)
[![Tests](https://img.shields.io/badge/Tests-8%2F8%20Suites%20Passing-16A34A)](docs/DEPLOYMENT_AND_TESTING.md)

**Judul Resmi UAS:** *TiketSync: Integrasi Layanan Pemesanan, Pembayaran Simulasi Otomatis, dan Validasi E-Tiket Kode QR Unik pada Event dan Konser*  
**Brand Aplikasi:** **Karcisa** (nama internal repo/DB/CSRF/token `TS1.` tetap `tiketsync` demi kompatibilitas)  
**Mata Kuliah:** Integrasi Aplikasi Perusahaan (EAI)  
**Jadwal Penting:** Batas pengumpulan BOC `.zip` **15 Januari 2027 (H-5)** &middot; Expo Prodi **20 Januari 2027**

Karcisa (platform web TiketSync) adalah aplikasi pemesanan tiket event dan konser berbasis **CodeIgniter `3.1.13`** dan **MySQL/MariaDB InnoDB** yang menerapkan arsitektur *Federated Multi-Service EAI*. Satu basis kode dan satu basis data dipisah secara ketat menjadi tiga layanan logis (`core_*`, `syncpay_*`, `gate_*`) ditambah lapisan telemetri *append-only* (`eai_*`), **tanpa** `JOIN` atau `FOREIGN KEY` lintas prefiks.

## Dokumentasi Lengkap

| Dokumen | Isi |
|---|---|
| [Arsitektur EAI](docs/ARCHITECTURE.md) | Topologi 3 layanan, pola *seam & adapter*, *global lock order*, dual transport, patch PHP 8.3, dan daftar ADR |
| [Referensi API & CLI](docs/API_REFERENCE.md) | Seluruh endpoint publik/staf/internal, format tanda tangan kanonik `HMAC-SHA256`, token QR `TS1`, dan perintah CLI |
| [Skema Basis Data](docs/DATABASE_SCHEMA.md) | ERD terisolasi per layanan, rincian 12 tabel InnoDB, unique constraints, indeks, dan seed default |
| [Deployment & Pengujian](docs/DEPLOYMENT_AND_TESTING.md) | Tabel seluruh environment variable, setup lokal & VPS Nginx/PHP-FPM/`cloudflared`, test suite, dan hasil stress test |
| [Glosarium Bisnis](GLOSSARY.md) | Istilah domain resmi lintas layanan (`Event`, `Quota Hold`, `Payment Charge`, `Signed QR Code`, dll.) |
| [Architecture Decision Records](docs/adr/) | ADR `0001`–`0004` tentang keputusan desain inti TiketSync |

## Fitur Utama

- **Core & Inventory (`core_*`):** Katalog publik modern dengan pencarian & filter kategori, info penyelenggara (*organizer*) per acara, *guest express checkout* (1–4 tiket tanpa akun), penahanan kuota *pessimistic lock* (`core_ticket_tiers FOR UPDATE` → `core_orders FOR UPDATE`), reklamasi *hold* kadaluarsa secara inline, **Tiket Saya (`/tiket-saya`)** berbasis cookie `HttpOnly` HMAC + pencarian `kode pesanan + email`, **Multi-Penyelenggara (`/admin/organizers`)** dengan isolasi data per `organizer_id` untuk role `ORGANIZER` (dan `GATE` terikat penyelenggara), serta **Dasbor Keuangan & Simulasi Potongan Admin/Pajak** per acara di `/admin`.
- **SyncPay Gateway (`syncpay_*`):** Tagihan QRIS / VA BCA / VA Mandiri / E-Wallet dengan `charge_id` acak 128-bit, verifikasi otomatis sistem (`GET /status` baca saja + `POST /process` ber-CSRF dengan `SYNCPAY_AUTO_SETTLE_SECONDS`), penguncian `POST /confirm` publik (`SYNCPAY_ALLOW_DIRECT_CONFIRM=0`), webhook `HMAC-SHA256` kanonik, serta konsol admin untuk uji *resend* idempotensi dan *tampered signature*.
- **Gate, Ticket & Outbox Hub (`gate_*`):** Penerbitan e-tiket `TS1.<public_id>.<hmac_sha256>` berbasis **pure-PHP SVG QR** (ISO/IEC 18004, tanpa `ext-gd`), check-in atomik satu kali pakai (`affected_rows === 1`), kamera `html5-qrcode` offline dengan auto-cermin webcam laptop + toggle manual, serta *transactional outbox* dengan *atomic row leasing*.
- **Live EAI X-Ray (`eai_*`):** Monitor baca saja (`/panel/xray` atau `/xray`) yang menampilkan aliran `REST`, `WEBHOOK`, `OUTBOX`, dan `SCAN` secara real-time dengan penyamaran otomatis PII dan token rahasia.
- **Keamanan Tambahan:** *Fail-closed guard* yang menolak menjalankan secret default `dev-boc-*` di domain publik pada `CI_ENV=production`, serta `RateLimiter` berbasis file (HTTP `429`) untuk `/auth/login`, `/panel`, `/checkout`, dan `/tiket-saya`.
- **Anti-Acara Bodong & Kurasi:** Pengajuan acara baru dari `ORGANIZER` wajib mencantumkan nomor surat izin / referensi proposal (`permit_ref`) dan otomatis masuk status `PENDING_REVIEW` (tidak bisa langsung tayang sendiri). Hanya `ADMIN` yang dapat menyetujui (`PUBLISHED`) atau menolak (`REJECTED`, wajib disertai `review_note`). Penonaktifan penyelenggara (`is_active = 0`) otomatis memblokir login akun terkait, menyembunyikan acara dari katalog publik, dan menahan checkout baru tanpa menghilangkan akses e-tiket bagi pembeli yang sudah lunas.

## Arsitektur Singkat

```mermaid
flowchart LR
    Buyer["Buyer (Browser / HP)"] --> Core["Core and Inventory (core_*)"]
    Staff["Admin / Petugas Gate"] --> Core
    Staff --> Gate["Gate, Ticket and Outbox Hub (gate_*)"]
    Buyer --> SyncPay["SyncPay Gateway (syncpay_*)"]

    Core -->|"REST + HMAC-SHA256"| SyncPay
    SyncPay -->|"Webhook PAYMENT_PAID + Idempotency-Key"| Core
    Core -->|"REST /gate/api/v1/issue + HMAC"| Gate
    Gate -->|"Transactional Outbox"| Notify["Mailbox / SMTP / WA"]

    Core -.->|"Hop log (masked)"| XRay["EAI Wire Logs (eai_*)"]
    SyncPay -.->|"Hop log (masked)"| XRay
    Gate -.->|"Hop log (masked)"| XRay
```

### Alur Transaksi End-to-End

```mermaid
sequenceDiagram
    actor B as Buyer
    participant C as Core (core_*)
    participant S as SyncPay (syncpay_*)
    participant G as Gate Hub (gate_*)
    participant O as Outbox
    actor P as Petugas Gate

    B->>C: POST /checkout (1-4 tiket)
    Note over C: Lock tier FOR UPDATE, reclaim expired hold, hold kuota
    C->>S: POST /syncpay/api/v1/charges (HMAC)
    S-->>C: 201 charge_id + pay_url
    C-->>B: Redirect ke /syncpay/pay/{charge_id}

    B->>S: POST /syncpay/pay/{charge_id}/confirm (1-tap bayar)
    S->>C: POST /api/webhooks/syncpay (HMAC + Idempotency-Key)
    Note over C: Verifikasi HMAC, dedup ledger, konversi hold ke sold
    C->>G: POST /gate/api/v1/issue (di luar DB lock)
    G->>O: Antre notifikasi metadata-only
    O-->>B: E-Tiket (In-App Mailbox / SMTP / WA)

    B-->>P: Tunjukkan Signed QR Code (TS1)
    P->>G: POST /gate/api/v1/checkin (Sesi Staf + CSRF)
    Note over G: Verifikasi HMAC constant-time & UPDATE atomik
    G-->>P: 200 VALID / 409 DUPLICATE / 401 INVALID_SIGNATURE
```

## Kredensial Staf Demo

Seed bawaan pada [`database/tiketsync.sql`](database/tiketsync.sql):

| Peran | Username | Password | Rute Utama |
|---|---|---|---|
| Administrator | `admin` | `AdminExpo2027!` | `/admin`, `/admin/events`, `/admin/organizers`, `/admin/mailbox`, `/syncpay/console`, `/gate/scanner` |
| Penyelenggara (BEM Fakultas) | `eo_bem` | `EoBem2027!` | `/admin`, `/admin/events`, `/gate/scanner` (terbatas acara BEM) |
| Penyelenggara (HMTI Kampus) | `eo_hmti` | `EoHmti2027!` | `/admin`, `/admin/events`, `/gate/scanner` (terbatas acara HMTI) |
| Petugas Gate (Global) | `gate` | `GateExpo2027!` | `/gate/scanner`, `/xray` |

> Untuk basis data lama yang sudah terisi pesanan, jalankan migrasi inkremental berurutan [`database/migrations/2026_12_26_01_add_organizers.sql`](database/migrations/2026_12_26_01_add_organizers.sql) lalu [`database/migrations/2026_12_26_02_add_event_review.sql`](database/migrations/2026_12_26_02_add_event_review.sql) alih-alih impor ulang `tiketsync.sql`.

Pembeli (*buyer*) tidak memerlukan akun atau login.

## Quick-Start Lokal (Windows XAMPP / Laragon / FlyEnv)

1. Pastikan Apache + MySQL/MariaDB aktif (`PHP 7.4` atau `PHP 8.x`, **tanpa** wajib `ext-gd`, Docker, Redis, atau cron).
2. Buat basis data baru bernama `tiketsync` (kolasi `utf8mb4_unicode_ci`), lalu impor [`database/tiketsync.sql`](database/tiketsync.sql).
3. Letakkan folder `TiketSync` di `htdocs` / `www` (Apache akan menggunakan `.htaccess` untuk URL bersih dan `detect_base_url()` menyesuaikan subfolder otomatis, misalnya `http://localhost/TiketSync/`).
4. **Opsional** bila password `root` MySQL lokal tidak kosong atau ingin override secret, buat `application/config/tiketsync.local.php` (sudah di-gitignore):
   ```php
   <?php
   return array(
       'DB_HOST' => '127.0.0.1',
       'DB_PORT' => '3306',
       'DB_USER' => 'root',
       'DB_PASSWORD' => 'root',
       'DB_NAME' => 'tiketsync',
       'APP_QR_SECRET' => 'ganti-secret-qr-lokal',
       'INTERNAL_EAI_SECRET' => 'ganti-secret-internal-lokal',
       'SYNCPAY_WEBHOOK_SECRET' => 'ganti-secret-webhook-lokal',
       'ORDER_ACCESS_SECRET' => 'ganti-secret-order-access-lokal',
   );
   ```
5. Buka aplikasi di browser: `/` (katalog pembeli), `/tiket-saya` (daftar e-tiket pembeli), `/panel` (portal login staf), `/panel/xray` (monitor EAI).

> **Catatan Zero-Config & Produksi:** Pada `localhost` / `127.0.0.1` (paket `.zip` BOC), aplikasi berjalan *zero-config* memakai nilai simulasi bawaan di [`application/config/tiketsync.php`](application/config/tiketsync.php). Pada VPS produksi (`CI_ENV=production` di domain publik), aplikasi **menolak berjalan** jika salah satu secret masih menggunakan nilai default `dev-boc-*` — wajib timpa seluruh secret serta parameter opsional (`PLATFORM_FEE_PERCENT`, `TAX_PERCENT`, `PAYMENT_FLAT_FEE_IDR`, `SYNCPAY_AUTO_SETTLE_SECONDS`) melalui environment variable pool PHP-FPM.

## Kompatibilitas Runtime

Satu basis kode yang sama teruji lintas tiga lingkungan tanpa *branch* terpisah:
- **Lokal Dev:** PHP `7.4.33` + MySQL `5.7.44` + Apache `2.4.72`
- **Evaluasi BOC:** XAMPP / Laragon / FlyEnv (`PHP 7.4` – `8.x`, MySQL/MariaDB)
- **VPS Live Expo:** PHP `8.3.6` NTS + MariaDB `10.11.14` + Nginx + Cloudflare Tunnel (`cloudflared`)

Rincian penuh deployment VPS (Nginx dua server block `:80` publik & `127.0.0.1:8088` loopback, PHP-FPM `pm.max_children = 40`, bitmask `error_reporting = 6135`, dan regenerasi QR materi expo) tersedia di [docs/DEPLOYMENT_AND_TESTING.md](docs/DEPLOYMENT_AND_TESTING.md).

## Pengujian & Hasil Verifikasi

Semua pengujian dijalankan terhadap basis data terpisah `tiketsync_test` (dibangun ulang otomatis dari `database/tiketsync.sql`).

```bash
# 8 suite unit & integrasi (env/compat, HMAC/transport, QR signer, inventory, SyncPay, E2E webhook/gate, UI)
php tests/run_all.php

# Stress test real TCP curl di 3 server PHP terpisah (18081 Core, 18082 SyncPay, 18083 Gate)
php tests/concurrency/stress_3port_demo.php
```

Ringkasan hasil terukur terakhir (PHP `7.4.33`, MySQL `5.7.44`):
- `tests/run_all.php`: **8/8 suite lulus (832 assertions, 0 gagal)**.
- `tests/concurrency/stress_3port_demo.php`: **35 assertions, 0 gagal**:
  - *War tiket* (20 checkout serentak berebut sisa 3 kursi): **3/20 OK (`201`), 17 ditolak (`409`), `held_quota = 3`, `sold_quota = 0`, wall `2155 ms`**.
  - *Webhook attack* (5 duplikat `PAYMENT_PAID` + 1 tampered HMAC): **1 `processed` (`200`), 4 `duplicate_ignored` (`200`), 1 tampered ditolak (`401`), tiket `2/2`, wall `878 ms`**.
  - *Double-scan gate race* (10 check-in QR sama): **1/10 `VALID` (`200`), 9 `DUPLICATE` (`409`), audit `1 VALID / 9 DUPLICATE`, wall `1562 ms`**.
  - *Transport & privasi QR*: **5 outbound real TCP `curl` hop (avg `113.4 ms`, min/max `88/176 ms`)**, **21 total `eai_wire_logs` (avg `56.5 ms`, min/max `0/202 ms`)**, **`0` `local_kernel`**, **nol kebocoran plaintext `TS1.`** di 4 tabel audit.

> *Catatan runtime Windows:* `php -S` di Windows memproses request per port secara berurutan, sementara panggilan antarlayanan tetap melewati soket TCP `curl` nyata di 3 port berbeda (`18081`, `18082`, `18083`). Pada multi-worker Linux `php8.3-fpm`, invarian atomik InnoDB (`SELECT ... FOR UPDATE`, `UNIQUE(idempotency_key)`, dan `UPDATE ... affected_rows === 1`) menjaga hasil yang sama.

## Struktur Direktori

```text
TiketSync/
├── application/
│   ├── config/                # routes.php, config.php, database.php, tiketsync.php
│   ├── controllers/           # Catalog, Orders, Syncpay, Core_internal, Gate, Admin, Auth, Xray, Cli
│   ├── core/MY_Controller.php # Helper JSON, requireStaff(), readRawBody(), TZ Asia/Jakarta
│   ├── libraries/tiketsync/   # 21 modul domain EAI, seam/adapter, HMAC, PureSvgQr, RateLimiter, transport
│   ├── models/                # 4 model terisolasi: Core_model, Syncpay_model, Gate_model, Eai_model
│   └── views/                 # Layout stage_pass & mission_control, buyer, syncpay, gate, admin, xray
├── assets/                    # CSS tokens/app, JS checkout/scanner/order-pass/xray, html5-qrcode offline
├── database/tiketsync.sql     # Skema portabel 12 tabel InnoDB + seed demo Jan 2027
├── deploy/                    # Konfigurasi Nginx, PHP-FPM, X-Banner 60x160 cm, PPT UAS 11 slide
├── docs/                      # ARCHITECTURE, API_REFERENCE, DATABASE_SCHEMA, DEPLOYMENT_AND_TESTING, ADR
├── system/                    # CodeIgniter 3.1.13 (patched #[AllowDynamicProperties] untuk PHP 8.2+)
├── tests/                     # run_all.php (8 suite unit & integrasi) + stress_3port_demo.php
├── GLOSSARY.md                # Istilah domain resmi lintas layanan
└── index.php / .htaccess      # Front controller & clean URL Apache
```
