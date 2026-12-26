# Konfigurasi, Deployment & Pengujian

Panduan lengkap menjalankan Karcisa (platform web TiketSync) di lokal (Windows), VPS produksi (Linux + Nginx + PHP-FPM 8.3 + Cloudflare Tunnel), serta memverifikasi suite pengujian otomatis dan stress test 3-port.

## 1. Konfigurasi & Precedence (`tiketsync_config()`)

Seluruh pengaturan dibaca oleh fungsi `tiketsync_config($key)` pada [`application/config/tiketsync.php`](../application/config/tiketsync.php) dengan urutan prioritas dari tertinggi ke terendah:

1. `getenv($key)`
2. `$_ENV[$key]`
3. `$_SERVER[$key]` (kecuali prefiks `HTTP_*`)
4. Berkas opsional `application/config/tiketsync.local.php` *(gitignored)*
5. `tiketsync_defaults()` (default simulasi agar paket `.zip` BOC langsung jalan *zero-config*)
6. Parameter `$default` dari pemanggil

### Daftar 30 Environment Variables (`tiketsync_defaults()`)

| Kategori | Variabel | Default (`tiketsync_defaults()`) | Keterangan |
|---|---|---|---|
| **Database** | `DB_HOST` | `127.0.0.1` | Host MySQL / MariaDB |
| | `DB_PORT` | `3306` | Port MySQL / MariaDB |
| | `DB_USER` | `root` | Pengguna database |
| | `DB_PASSWORD` | `""` | Password database |
| | `DB_NAME` | `tiketsync` | Nama database |
| **Security Secrets** | `APP_QR_SECRET` | *(dev-boc placeholder)* | Rahasia penandatangan token QR `TS1` (khusus Gate). **Wajib unik di VPS** |
| | `INTERNAL_EAI_SECRET` | *(dev-boc placeholder)* | Rahasia HMAC REST antar-layanan. **Wajib unik di VPS** |
| | `SYNCPAY_WEBHOOK_SECRET` | *(dev-boc placeholder)* | Rahasia HMAC webhook SyncPay → Core. **Wajib unik di VPS** |
| | `ORDER_ACCESS_SECRET` | *(dev-boc placeholder)* | Rahasia token akses pesanan `?k=`. **Wajib unik di VPS** |
| **Transport & Security Guards** | `INTERNAL_BASE_URL` | `""` | URL loopback internal (di VPS: `http://127.0.0.1:8088`) |
| | `APP_BASE_URL` | `""` | Origin publik kanonik (opsional; dipakai oleh `detect_base_url()` dan guard SSRF SyncPay) |
| | `INTERNAL_TRANSPORT` | `auto` | `auto`, `curl`, atau `local` |
| | `ALLOW_DEV_SECRETS` | `0` | Set `1` hanya untuk pengujian lokal terisolasi; di VPS publik wajib `0` |
| | `TRUST_CF_HEADERS` | `0` | Set `1` di VPS di belakang Nginx/Cloudflare agar `RateLimiter` membaca `CF-Connecting-IP` |
| | `HOLD_TTL_MINUTES` | `10` | Lama *quota hold* sebelum kadaluarsa (menit) |
| **SyncPay & Rate Limit** | `SYNCPAY_AUTO_SETTLE_SECONDS` | `5` | Jeda simulasi sebelum sistem mengonfirmasi pembayaran otomatis |
| | `SYNCPAY_ALLOW_DIRECT_CONFIRM` | `0` | `0` mengunci konfirmasi manual publik; `1` membuka untuk demo/test tertentu |
| | `CHECKOUT_RATE_LIMIT_PER_MIN` | `20` | Batas `POST /checkout` per IP per menit (`0` = nonaktif; di Expo disarankan `60`) |
| **Finance Simulator** | `PLATFORM_FEE_PERCENT` | `5` | Persentase biaya admin/platform default pada kalkulator `/admin` |
| | `TAX_PERCENT` | `10` | Persentase pajak hiburan default pada kalkulator `/admin` |
| | `PAYMENT_FLAT_FEE_IDR` | `0` | Biaya tetap per pesanan lunas (IDR) |
| **SMTP (Opsional)** | `SMTP_HOST` | `""` | Kosongkan untuk menonaktifkan email SMTP |
| | `SMTP_PORT` | `587` | Port server SMTP |
| | `SMTP_USER` | `""` | Username SMTP |
| | `SMTP_PASS` | `""` | Password / app password SMTP |
| | `SMTP_CRYPTO` | `tls` | Enkripsi koneksi (`tls` / `ssl`) |
| | `SMTP_FROM_EMAIL` | `tiket@karcisa.local` | Alamat pengirim |
| | `SMTP_FROM_NAME` | `Karcisa` | Nama pengirim |
| **WhatsApp (Opsional)** | `WA_WEBHOOK_URL` | `""` | Kosongkan untuk menonaktifkan kanal WhatsApp |
| | `WA_WEBHOOK_BEARER_TOKEN` | `""` | Token Bearer gateway WhatsApp |

> `CI_ENV` dibaca terpisah pada [`index.php`](../index.php) (`development` secara default, wajib `production` di VPS). Pada `CI_ENV=production` di luar koneksi loopback langsung tanpa header proxy (dan `ALLOW_DEV_SECRETS=0`), `MY_Controller::enforceProductionSecrets()` menolak request dengan **HTTP `500`** jika salah satu secret masih menggunakan nilai default `dev-boc-*`.

## 2. Setup Lokal (Windows XAMPP / Laragon / FlyEnv)

1. Nyalakan Apache dan MySQL/MariaDB (`PHP 7.4` atau `PHP 8.x`, **tanpa** wajib `ext-gd`).
2. Buat basis data `tiketsync` (`utf8mb4_unicode_ci`) lalu impor `database/tiketsync.sql`.
3. Simpan proyek di `htdocs/TiketSync` atau `www/TiketSync`. `.htaccess` dan `detect_base_url()` otomatis menangani URL subfolder.
4. Jika password MySQL lokal tidak kosong (misalnya `root` pada FlyEnv), buat `application/config/tiketsync.local.php`:
   ```php
   <?php
   return array(
       'DB_HOST' => '127.0.0.1',
       'DB_PORT' => '3306',
       'DB_USER' => 'root',
       'DB_PASSWORD' => 'root',
       'DB_NAME' => 'tiketsync',
   );
   ```
5. Akses `/` (katalog), `/xray` (monitor EAI), dan `/auth/login` (staf).

## 3. Deployment VPS Live Expo

Target produksi: **Ubuntu/Debian + `PHP 8.3.6` FPM + `MariaDB 10.11.14` + `Nginx` + `cloudflared`**.

1. Letakkan source code di `/var/www/tiketsync` dan impor `database/tiketsync.sql` ke database `tiketsync`. *(Jika melakukan upgrade dari skema lama, jalankan migrasi berurutan `database/migrations/2026_12_26_01_add_organizers.sql` lalu `database/migrations/2026_12_26_02_add_event_review.sql`.)*
2. Salin konfigurasi referensi:
   - [`deploy/php-fpm-tiketsync.conf`](../deploy/php-fpm-tiketsync.conf) → `/etc/php/8.3/fpm/pool.d/tiketsync.conf`
     - Default `pm.max_children = 40` (estimasi ~30–45 MB RSS/worker; sesuaikan proporsional menjadi `16`–`20` jika RAM VPS ≤ 1 GB). Karena loopback EAI memakai 2 worker sekaligus (caller + callee), pool 40 worker nyaman menampung ~20 checkout paralel.
     - `error_reporting = 6135` (bitmask numerik karena PHP-FPM tidak mem-parse konstanta PHP).
     - Wajib isi `env[CI_ENV] = production`, `env[INTERNAL_TRANSPORT] = curl`, `env[INTERNAL_BASE_URL] = http://127.0.0.1:8088`, kredensial DB, dan keempat secret acak unik.
   - [`deploy/nginx-tiketsync.conf`](../deploy/nginx-tiketsync.conf) → `/etc/nginx/sites-available/tiketsync.conf`
     - Ganti `tiket.example.com` dengan domain final dan buat symlink ke `/etc/nginx/sites-enabled/`.
     - Blok server `:80` (publik via `cloudflared`): mengembalikan IP asli pengunjung (`CF-Connecting-IP`), menolak `/index.php/*` (`404`), menolak folder sensitif & alias controller mentah CI3 (`403`), serta memblokir rute internal EAI (`403`).
     - Blok server `127.0.0.1:8088` (loopback internal): **tanpa** redirect `301` HTTPS agar body `POST` tetap utuh dan tidak melewati *Bot Fight Mode* Cloudflare.
3. Uji konfigurasi dan reload layanan:
   ```bash
   php-fpm8.3 -t && systemctl reload php8.3-fpm
   nginx -t && systemctl reload nginx
   ```
4. Arahkan `cloudflared` ke `http://127.0.0.1:80`. Deteksi `HTTP_X_FORWARDED_PROTO` dan `HTTP_CF_VISITOR` otomatis menghasilkan URL `https://` dan cookie `Secure` agar kamera `getUserMedia` di HP pembeli/petugas berfungsi normal.
5. Regenerasi kode QR permanen pada `deploy/x-banner-60x160.html` dan Slide 11 `deploy/ppt-uas-tiketsync.html` dengan domain final:
   ```bash
   php -r "require 'application/libraries/tiketsync/PureSvgQr.php'; echo PureSvgQr::render('https://DOMAIN-VPS-ANDA/', 520, 4);"
   ```
6. **Cron Linux (`outbox_dispatch` wajib bila SMTP/WA aktif):** tanpa cron (atau pemicu manual admin di `/gate/outbox/dispatch`), pesan `SMTP_EMAIL` dan `WA_WEBHOOK` tetap berstatus `PENDING` di `gate_outbox_messages`:
   ```cron
   * * * * * cd /var/www/tiketsync && php index.php cli reclaim_holds >/dev/null 2>&1
   * * * * * cd /var/www/tiketsync && php index.php cli outbox_dispatch 20 >/dev/null 2>&1
   ```

## 4. Suite Pengujian & Verifikasi

Semua tes dijalankan pada database terpisah **`tiketsync_test`** (dibangun ulang otomatis dari `database/tiketsync.sql`).

### Unit & Integration Suites (`tests/run_all.php`)

```bash
php tests/run_all.php
```

| Berkas | Cakupan |
|---|---|
| `tests/unit/test_env_compat.php` | Precedence config, deteksi `base_url`/HTTPS, kompatibilitas sintaks PHP 7.4/8.3 file CI3 patched, dan impor skema InnoDB |
| `tests/unit/test_hmac_transport.php` | `HmacSigner`, `Eai_model`, `EaiTelemetryModule`, `LocalSignedHttpKernel`, dan `InternalHttpClient` |
| `tests/unit/test_qr_signer.php` | `PureSvgQr` (ISO/IEC 18004 tanpa `ext-gd`) dan penandatanganan/verifikasi token `TS1` |
| `tests/integration/test_inventory_hold.php` | `InventoryHoldModule`, *global lock order*, `SyncPayLocalAdapter`, dan guard akses order |
| `tests/integration/test_syncpay_gateway.php` | `Syncpay_model`, `SyncPayEngine` idempotensi, transisi atomik, webhook & mode tamper, serta endpoint HTTP SyncPay |
| `tests/integration/test_e2e_webhook_gate.php` | Alur E2E webhook → penerbitan tiket Gate → outbox leasing → check-in atomik, resume `PAID_PENDING_FULFILLMENT`, konflik bayar terlambat, dan nol kebocoran token QR |
| `tests/integration/test_ui_stage_pass.php` | Sistem desain *Stage Pass* (buyer & SyncPay): offline zero-CDN, aksesibilitas, pure-SVG QRIS & e-tiket, validasi `return_url` |
| `tests/integration/test_ui_mission_control.php` | *Mission Control* (auth, scanner, X-Ray, admin CRUD, mailbox, SyncPay console): vendor offline, redaksi PII/TS1, redirect `?next=` aman, isolasi EAI admin |

### Stress Test Real TCP 3-Port (`tests/concurrency/stress_3port_demo.php`)

Menjalankan 3 instance `php -S` independen (`127.0.0.1:18081` Core, `18082` SyncPay, `18083` Gate) sehingga seluruh hop melewati soket TCP `curl` nyata:

```bash
php tests/concurrency/stress_3port_demo.php
```

### Hasil Terukur Terakhir (PHP `7.4.33`, MySQL `5.7.44`)

- **`tests/run_all.php`**: **8/8 suite lulus (832 assertions, 0 gagal)**.
- **`tests/concurrency/stress_3port_demo.php`**: **35 assertions, 0 gagal**:
  - *War tiket* (20 checkout serentak berebut 3 kursi): **3/20 OK (`201`), 17 ditolak (`409`), `held_quota = 3`, `sold_quota = 0`, wall `2155 ms`**.
  - *Webhook attack* (5 duplikat `PAYMENT_PAID` + 1 tampered HMAC): **1 `processed` (`200`), 4 `duplicate_ignored` (`200`), 1 tampered ditolak (`401`), tiket `2/2`, wall `878 ms`**.
  - *Double-scan gate race* (10 check-in QR sama): **1/10 `VALID` (`200`), 9 `DUPLICATE` (`409`), audit `1 VALID / 9 DUPLICATE`, wall `1562 ms`**.
  - *Transport & privasi QR*: **5 outbound real TCP `curl` hop (avg `113.4 ms`, min/max `88/176 ms`)**, **21 total `eai_wire_logs` (avg `56.5 ms`, min/max `0/202 ms`)**, **`0` `local_kernel`**, **nol kebocoran plaintext `TS1.`** di 4 tabel audit.

> *Catatan runtime:* `php -S` di Windows memproses request per port secara berurutan, namun semua panggilan antarlayanan melewati TCP `curl` nyata di 3 port berbeda. Pada VPS Linux dengan multi-worker `php8.3-fpm`, invarian atomik InnoDB (`SELECT ... FOR UPDATE`, `UNIQUE(idempotency_key)`, dan `UPDATE ... affected_rows === 1`) menjaga konsistensi yang sama.

## 5. Checklist Keamanan Sebelum Push ke GitHub

- Pastikan `application/config/tiketsync.local.php` tidak ter-track di Git (sudah ada di `.gitignore`).
- Pastikan `_refs/`, `.superpowers/`, `application/logs/log-*.php`, dan file `*.zip` tidak ter-commit.
- Nilai secret di `tiketsync_defaults()` sengaja merupakan placeholder simulasi BOC (`dev-boc-*`) — jangan pernah memakai nilai tersebut di VPS produksi.
