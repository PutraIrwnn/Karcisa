# TiketSync

**Judul Resmi:** *TiketSync: Integrasi Layanan Pemesanan, Pembayaran Simulasi Otomatis, dan Validasi E-Tiket Kode QR Unik pada Event dan Konser*  
**Mata Kuliah:** Integrasi Aplikasi Perusahaan (EAI)  
**Jadwal Penting:** Batas pengumpulan BOC `.zip` **15 Januari 2027 (H-5)** &middot; Expo Prodi **20 Januari 2027**

TiketSync adalah aplikasi pemesanan tiket event dan konser berbasis **CodeIgniter `3.1.13`** dan **MySQL/MariaDB InnoDB** yang menerapkan arsitektur *Federated Multi-Service EAI*. Satu codebase dan satu basis data dipisah secara ketat menjadi tiga layanan logis (`core_*`, `syncpay_*`, `gate_*`) ditambah lapisan telemetri *append-only* (`eai_*`), tanpa `JOIN` atau `FOREIGN KEY` lintas prefiks.

## Fitur Utama

- **Core & Inventory (`core_*`):** Katalog publik, *guest express checkout*, penahanan kuota *pessimistic lock* (`core_ticket_tiers FOR UPDATE` &rarr; `core_orders FOR UPDATE`), reklamasi *hold* kadaluarsa secara inline, serta penerima webhook pembayaran.
- **SyncPay Sandbox (`syncpay_*`):** Tagihan simulasi QRIS/VA/E-Wallet 1-tap dengan `charge_id` acak 128-bit, konfirmasi atomik, pengiriman webhook `HMAC-SHA256` kanonik, serta konsol admin untuk uji *resend* idempotensi dan *tampered signature*.
- **Gate, Ticket & Outbox Hub (`gate_*`):** Penerbitan e-tiket `TS1.<public_id>.<hmac_sha256>` berbasis **pure-PHP SVG QR** (tanpa `ext-gd`), check-in atomik (`affected_rows === 1`), kamera `html5-qrcode` offline + fallback input manual/USB, serta *transactional outbox* dengan *atomic row leasing* (`InAppMailboxAdapter` selalu aktif, `SmtpEmailAdapter` dan `WhatsAppWebhookAdapter` opsional).
- **Live EAI X-Ray (`eai_*`):** Monitor baca saja (`/xray`) yang menampilkan aliran `REST`, `WEBHOOK`, `OUTBOX`, dan `SCAN` dengan penyamaran PII/token rahasia.

## Kredensial Staf Demo

Seed bawaan pada `database/tiketsync.sql`:

| Peran | Username | Password | Rute Utama |
|---|---|---|---|
| Administrator | `admin` | `AdminExpo2027!` | `/admin`, `/admin/events`, `/admin/mailbox`, `/syncpay/console`, `/gate/scanner` |
| Petugas Gate | `gate` | `GateExpo2027!` | `/gate/scanner`, `/xray` |

Pembeli (*buyer*) tidak memerlukan akun atau login.

## Quick-Start Lokal (BOC Windows XAMPP / Laragon / FlyEnv)

1. Pastikan Apache + MySQL/MariaDB aktif (`PHP 7.4` atau `PHP 8.x`, **tanpa** wajib `ext-gd`, Docker, Redis, atau cron).
2. Buat basis data baru bernama `tiketsync` (kolasi `utf8mb4_unicode_ci`), lalu impor `database/tiketsync.sql`.
3. Letakkan folder `TiketSync` di `htdocs` / `www` (Apache akan menggunakan `.htaccess` untuk URL bersih dan `detect_base_url()` menyesuaikan subfolder otomatis, misalnya `http://localhost/TiketSync/`).
4. **Opsional** bila password `root` MySQL lokal tidak kosong atau Anda ingin override secret: salin/buat `application/config/tiketsync.local.php`:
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
   *(Jangan sertakan `tiketsync.local.php` ke dalam arsip `.zip` pengumpulan BOC.)*
5. Buka aplikasi di browser: `/` (katalog), `/xray` (monitor EAI), `/auth/login` (staf).

> **Catatan `tiketsync_config()` & `tiketsync.local.php`:** Pada kode saat ini (`application/config/tiketsync.php`), `tiketsync_config($key, $default)` mengembalikan `$default` selama `$default !== null`, sementara beberapa pemanggil secret (`Core_internal`, `Gate`, `Syncpay`, `InternalHttpClient`, `InventoryHoldModule`, `LocalSignedHttpKernel`, `SyncPayEngine`, `TicketSignerModule`, `WebhookReceiverModule`) mengirim `''` sebagai `$default`. Karena itu, selama belum di-patch sebelum pengemasan `.zip` BOC (dijadwalkan pada *Final Review Fix Wave*), menjalankan aplikasi tanpa environment variable dan tanpa `application/config/tiketsync.local.php` akan membuat keempat secret bernilai `''` dan **tidak** otomatis jatuh ke `tiketsync_defaults()`. Untuk saat ini, isi `APP_QR_SECRET`, `INTERNAL_EAI_SECRET`, `SYNCPAY_WEBHOOK_SECRET`, `ORDER_ACCESS_SECRET` (serta `DB_PASSWORD` bila MySQL lokal memakai password non-kosong seperti `root` di FlyEnv) lewat `tiketsync.local.php` atau env var. Untuk produksi VPS, selalu gunakan nilai acak unik melalui environment variable pool PHP-FPM.

## Deployment VPS Live Expo (`PHP 8.3.6` + `MariaDB 10.11.14` + `Nginx` + `cloudflared`)

1. Siapkan direktori `/var/www/tiketsync`, impor `database/tiketsync.sql` ke basis data `tiketsync` (InnoDB, `utf8mb4_unicode_ci`).
2. Salin konfigurasi referensi yang sudah disediakan:
   - Pool PHP-FPM: `deploy/php-fpm-tiketsync.conf` &rarr; `/etc/php/8.3/fpm/pool.d/tiketsync.conf` (default `pm.max_children = 40`, estimasi ~30&ndash;45 MB/worker; sesuaikan bila RAM VPS &le; 1 GB). Isi seluruh placeholder `env[...]`, khususnya keempat secret unik, kredensial DB, serta opsional `SMTP_*` dan `WA_WEBHOOK_*`.
   - Virtual host Nginx: `deploy/nginx-tiketsync.conf` &rarr; `/etc/nginx/sites-available/tiketsync.conf` (ganti `tiket.example.com` dengan domain Anda, lalu aktifkan symlink ke `sites-enabled/`).
3. Pastikan environment utama VPS memakai:
   - `CI_ENV=production`
   - `INTERNAL_TRANSPORT=curl`
   - `INTERNAL_BASE_URL=http://127.0.0.1:8088` (blok loopback lokal **tanpa** redirect `301` HTTPS agar body `POST` tetap utuh dan tidak melewati *Bot Fight Mode* Cloudflare).
4. Verifikasi dan reload layanan:
   ```bash
   php-fpm8.3 -t && systemctl reload php8.3-fpm
   nginx -t && systemctl reload nginx
   ```
5. Arahkan `cloudflared` ke `http://127.0.0.1:80`. `detect_base_url()` dan flag cookie `Secure` membaca `HTTP_X_FORWARDED_PROTO` dan `HTTP_CF_VISITOR` secara otomatis agar kamera pemindai `getUserMedia` di HP selalu berjalan lewat HTTPS.
6. Perbarui kode QR permanen pada `deploy/x-banner-60x160.html` dan Slide 11 `deploy/ppt-uas-tiketsync.html` menggunakan domain HTTPS VPS final:
   ```bash
   php -r "require 'application/libraries/tiketsync/PureSvgQr.php'; echo PureSvgQr::render('https://DOMAIN-VPS-ANDA/', 520, 4);"
   ```

Rute internal yang diblokir (`403`) sepenuhnya pada server publik `:80` (dengan `set_real_ip_from` + `CF-Connecting-IP` dan `deny all;`, plus penolakan `404` untuk `/index.php/*`) dan hanya dapat diakses lewat server loopback lokal `127.0.0.1:8088`: `/api/internal/`, `/syncpay/api/v1/`, `/gate/api/v1/issue`, `/gate/api/v1/orders/`, `/gate/api/v1/summary`, `/gate/api/v1/tickets`, `/gate/api/v1/outbox`, dan `/gate/api/v1/tickets/{id}/void`. Endpoint `/api/webhooks/syncpay` tetap dilindungi HMAC-SHA256, dan `/gate/api/v1/checkin` dilindungi sesi staf `GATE`/`ADMIN` + CSRF.

## Pengujian & Hasil Verifikasi

Semua pengujian dijalankan terhadap basis data terpisah `tiketsync_test` (dibangun ulang otomatis dari `database/tiketsync.sql`).

```bash
# 8 suite unit & integrasi (env/compat, HMAC/transport, QR signer, inventory, SyncPay, E2E webhook/gate, UI)
php tests/run_all.php

# Stress test real TCP curl di 3 server PHP terpisah (18081 Core, 18082 SyncPay, 18083 Gate)
php tests/concurrency/stress_3port_demo.php
```

Ringkasan hasil terukur terakhir (PHP `7.4.33`, MySQL `5.7.44`):
- `tests/run_all.php`: **8/8 suite lulus (684 assertions, 0 gagal)**.
- `tests/concurrency/stress_3port_demo.php`: **35 assertions, 0 gagal**:
  - *War tiket* (20 checkout serentak berebut sisa 3 kursi): **3/20 OK (`201`), 17 ditolak (`409`), `held_quota = 3`, `sold_quota = 0`, wall `995 ms`**.
  - *Webhook attack* (5 duplikat `PAYMENT_PAID` + 1 tampered HMAC): **1 `processed` (`200`), 4 `duplicate_ignored` (`200`), 1 tampered ditolak (`401`), tiket `2/2`, wall `363 ms`**.
  - *Double-scan gate race* (10 check-in QR sama): **1/10 `VALID` (`200`), 9 `DUPLICATE` (`409`), audit `1 VALID / 9 DUPLICATE`, wall `533 ms`**.
  - *Transport & privasi QR*: **5 outbound real TCP `curl` hop (avg `68 ms`, min/max `56/85 ms`)**, **21 total `eai_wire_logs` (avg `24.1 ms`, min/max `0/96 ms`)**, **`0` `local_kernel`**, **nol kebocoran plaintext `TS1.`** di 4 tabel audit.

> *Catatan runtime Windows:* `php -S` di Windows memproses request per port secara berurutan, sementara semua panggilan antarlayanan tetap melewati soket TCP `curl` nyata di 3 port berbeda (`18081`, `18082`, `18083`). Pada multi-worker Linux `php8.3-fpm`, invarian atomik InnoDB (`SELECT ... FOR UPDATE`, `UNIQUE(idempotency_key)`, dan `UPDATE ... affected_rows === 1`) menjaga hasil yang sama.

## Materi Expo & Presentasi

- `deploy/x-banner-60x160.html`: Master cetak X-Banner **60 &times; 160 cm** (cetak ke PDF lewat browser dengan ukuran halaman `@page { size: 600mm 1600mm; margin: 0; }`, QR &ge; 15 &times; 15 cm).
- `deploy/ppt-uas-tiketsync.html`: Deck presentasi UAS **11 slide** (`ArrowLeft`/`ArrowRight` untuk navigasi, tombol **Cetak PDF** untuk ekspor 16:9).

## Checklist Arsip `.zip` BOC (Batas 15 Januari 2027)

**Wajib disertakan:**
- `application/` (tanpa `tiketsync.local.php`)
- `assets/` (CSS, JS, `vendor/html5-qrcode.min.js`)
- `system/` (CodeIgniter `3.1.13` patched `#[AllowDynamicProperties]`)
- `database/tiketsync.sql`
- `deploy/` (`nginx-tiketsync.conf`, `php-fpm-tiketsync.conf`, `x-banner-60x160.html`, `ppt-uas-tiketsync.html`)
- `index.php`, `.htaccess`, `README.md`
- Berkas PPT (`.html` atau hasil cetak `.pdf`/`.pptx`)

**Wajib dikecualikan:**
- `_refs/`
- `.superpowers/`
- `.git/`
- `application/config/tiketsync.local.php`
- `*.zip`
- Log runtime di `application/logs/log-*.php`
