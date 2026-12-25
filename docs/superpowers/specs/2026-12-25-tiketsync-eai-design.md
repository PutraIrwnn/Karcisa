# Desain Sistem TiketSync — Integrasi Aplikasi Perusahaan (EAI)

**Tanggal:** 25 Desember 2026  
**Status:** Disetujui (Approved — 25 Desember 2026) · `antislop: DURING (session override)`  
**Dokumen Terkait:** [GLOSSARY.md](../../../GLOSSARY.md) · [ADR 0001](../../adr/0001-federated-eai-services-on-ci3.md) · [ADR 0002](../../adr/0002-stateless-hmac-svg-qr-and-atomic-checkin.md) · [ADR 0003](../../adr/0003-pessimistic-innodb-quota-hold-with-inline-expiry.md) · [ADR 0004](../../adr/0004-cross-runtime-php74-php83-nginx-cloudflared.md)

---

## 1. Identitas Proyek & Kepatuhan 9 Aturan Dosen

- **Nama Proyek:** TiketSync
- **Judul Ekstraksi Resmi (Usulan untuk Didaftarkan):**  
  *TiketSync: Integrasi Layanan Pemesanan, Pembayaran Simulasi Otomatis, dan Validasi E-Tiket Kode QR Unik pada Event dan Konser*
- **Mata Kuliah:** Integrasi Aplikasi Perusahaan (EAI)
- **Target Presentasi:** Expo Prodi **20 Januari** (batas akhir pengumpulan BOC H-5: **15 Januari**)

| # | Ketentuan Dosen | Pemenuhan di TiketSync |
|---|---|---|
| 1 | Kelompok maksimal 3 orang | Struktur kerja dibagi per layanan (Core, SyncPay, Gate/X-Ray/Visual). *(Jumlah anggota final dikonfirmasi saat pendaftaran kelompok.)* |
| 2 | Tema tidak sama dengan kelompok lain | Fokus pada *event ticketing*, QR unik kriptografis, & integrasi multi-layanan *anti-overselling* + *anti-double check-in*. |
| 3 | Judul ekstraksi dari tema | Menggunakan judul resmi di atas yang langsung menonjolkan kata kunci integrasi, pembayaran simulasi otomatis, dan QR unik. |
| 4 | Wajib Framework **CI 3** | Murni **CodeIgniter `3.1.13`** + **MySQL 5.7+ (InnoDB)**; diverifikasi cocok dengan FlyEnv lokal (`PHP 7.4.33`, `Apache 2.4.72`, `MySQL 5.7.44`). |
| 5 | Kumpul Sourcecode, Database, PPT, & X-Banner | 1 paket rapi: folder CI3, `tiketsync.sql` (skema + seed siap pakai), slide PPT, serta desain X-Banner cetak 60×160 cm. |
| 6 | Wajib ikut Expo Prodi tahun ini | Expo **20 Januari** — di-host *live* di **VPS HTTPS milik sendiri** agar kamera scanner & HP penguji berjalan instan tanpa bergantung Wi-Fi stan. |
| 7 | Pengumpulan maksimal H-5 sebelum Expo | Hard deadline **15 Januari** (21 hari efektif dari 25 Desember). |
| 8 | X-Banner Cetak | X-Banner fisik **60×160 cm** menampilkan diagram 3 layanan EAI yang identik dengan layar monitor + QR permanen ke URL HTTPS VPS. |
| 9 | Sourcecode + DB + PPT di-ZIP & tautkan di BOC | Kode yang sama persis berjalan di VPS HTTPS dan `localhost` XAMPP/Laragon (auto-detect `base_url`, QR SVG tanpa `ext-gd`, tanpa Redis/Docker wajib). |

---

## 2. Intent, Goals, Non-Goals, & Anti-Goals

### Intent & Why
Pengelolaan tiket event sering terpecah antara pencatatan kuota, verifikasi bayar manual, pengiriman tiket, dan pengecekan pintu masuk. Kondisi ini memicu *overselling*, salah input, dan celah pemakaian ulang tiket. **TiketSync** dirancang bukan sebagai CRUD CI3 biasa, melainkan bukti nyata **Integrasi Aplikasi Perusahaan**: setiap perpindahan tahap berjalan otomatis melalui kontrak layanan yang tegas, dapat diaudit, dan tahan terhadap kondisi kegagalan nyata.

### Goals
1. **End-to-End Otomatis 30–60 Detik:** Penguji memindai QR di X-Banner lewat HP → memilih tiket (*Guest Express Checkout*, tanpa login) → membayar 1-tap di simulasi QRIS `SyncPay` → menerima **E-Ticket** multi-QR secara otomatis (<1 detik di layar HP + masuk ke *Outbox/Email*) → dipindai di *Gate Scanner*.
2. **Nol Overselling & Nol Double Check-In:** Menjamin stok tidak pernah minus pada permintaan paralel (`SELECT ... FOR UPDATE` + reklamasi *hold* inline) dan satu **Signed QR Code** hanya bisa di-check-in tepat sekali (`affected_rows() === 1`).
3. **Pembuktian Integrasi di Mata Praktisi:** Menyajikan layar **Live EAI Traffic & Event X-Ray** yang memvisualisasikan setiap **Integration Hop** (`REST`, `WEBHOOK`, `OUTBOX`), status verifikasi HMAC, status `Idempotency-Key`, dan latensi dalam milidetik.
4. **Dual-Environment Zero-Config:** 1 kode ZIP yang sama berjalan langsung di VPS HTTPS Expo dan di laptop dosen (`localhost`).

### Non-Goals
- Transaksi uang asli, rekonsiliasi perbankan nyata, atau integrasi pajak/e-faktur.
- Sistem login/registrasi wajib bagi **Buyer**, *seat map* bernomor kursi, *refund* finansial otomatis, atau aplikasi Android/iOS *native*.
- Ketergantungan wajib pada Docker, Redis, Kafka/RabbitMQ, atau `ext-gd` PHP.

### Anti-Goals (Akan Dianggap Gagal Meski Aplikasi Jalan)
- **CRUD Monolith Terselubung:** Melakukan `JOIN` langsung antar-tabel layanan (`core_*` dengan `syncpay_*` atau `gate_*`), karena ini meruntuhkan argumen EAI.
- **Tombol Reset/Cheat Artifisial:** Menambahkan tombol *"1-Click Reset Stok Demo Expo"* atau *"Fast-Expire Hold 10 Detik"* yang terasa tidak natural. *(Pengecualian eksplisit sesuai arahan pemilik proyek: di stan yang menguji hanya penguji; kuota dikelola wajar lewat CRUD Admin, sedangkan simulasi webhook resend/invalid-signature/expire berada secara alami di Konsol Sandbox `SyncPay`.)*
- **Kegagalan Kamera di Expo:** Menggunakan HTTP polos di domain publik yang memblokir API kamera browser HP.
- **Kegagalan ZIP BOC:** Error karena `base_url` di-hardcode ke domain VPS atau QR gagal ter-render akibat `ext-gd` mati.

---

## 3. Arsitektur EAI & Deep Modules

Mengikuti pendekatan *Federated Multi-Service CI3* ([ADR 0001](../../adr/0001-federated-eai-services-on-ci3.md)), seluruh komunikasi lintas batas layanan wajib melewati **REST API internal / HTTP Webhook** dengan header pelacakan **`X-Correlation-ID`**.

### 3.1 Diagram Arsitektur Layanan

```mermaid
flowchart LR
    B["HP Penguji / Buyer<br/>(Stage Pass UI)"] -->|HTTPS| CORE["Layanan 1: Core & Inventory<br/>(tabel core_*)"]
    CORE -->|"REST POST /syncpay/api/v1/charges<br/>X-Correlation-ID"| PAY["Layanan 2: SyncPay Gateway<br/>(tabel syncpay_*)"]
    B -->|1-Tap QRIS Simulasi| PAY
    PAY -->|"HTTP POST /api/webhooks/syncpay<br/>HMAC-SHA256 + Idempotency-Key"| CORE
    CORE -->|"REST POST /gate/api/v1/issue<br/>X-Internal-Signature"| GATE["Layanan 3: Gate, Ticket & Notify Hub<br/>(tabel gate_*)"]
    GATE --> OUTBOX["Transactional Outbox<br/>(gate_outbox_messages)"]
    OUTBOX --> MBOX["In-App Mailbox + Live Pass<br/>(Selalu Aktif)"]
    OUTBOX --> SMTP["SMTP Email HTML<br/>(Opsional VPS)"]
    OUTBOX --> WA["WA Webhook Adapter<br/>(Opsional)"]
    S["Petugas Gate<br/>(Mission Control Scanner)"] -->|"POST /gate/api/v1/checkin"| GATE
    CORE -.-> LOG["EAI Wire Log<br/>(tabel eai_wire_logs)"]
    PAY -.-> LOG
    GATE -.-> LOG
    LOG --> XRAY["Layar Monitor Stan<br/>(Live EAI X-Ray)"]
```

### 3.2 Alur End-to-End (Sequence)

```mermaid
sequenceDiagram
    actor Buyer as Buyer (HP)
    participant Core as Core Service
    participant Pay as SyncPay Service
    participant Gate as Gate & Notify Hub
    participant Staff as Gate Scanner

    Buyer->>Core: POST Checkout (event, tier, qty 1-4)
    Note over Core: TX1 InnoDB (lock core_ticket_tiers -> core_orders): reklamasi expired + COMMIT HELD
    Core->>Pay: REST POST /syncpay/api/v1/charges (idempoten by order_code, return_url tanpa token)
    alt Charge berhasil dibuat
        Pay-->>Core: 201 Created (charge_id, checkout_url, expires_at)
        Core->>Core: TX2: simpan payment_charge_id + set HttpOnly cookie akses order
        Core-->>Buyer: Redirect ke halaman bayar SyncPay
    else Charge gagal / timeout
        Core->>Core: TX2 kompensasi: CANCELLED + kembalikan held_quota (guard >= qty)
        Core-->>Buyer: Tampilkan error ramah (kuota aman kembali)
    end
    Buyer->>Pay: 1-Tap Konfirmasi Bayar QRIS (atomic WHERE status='PENDING')
    Pay->>Core: POST Webhook (1x inline attempt, HMAC kanonik + Idempotency-Key)
    Note over Core: Cek timestamp replay, HMAC constant-time, TX1: PAID_PENDING_FULFILLMENT (skip bila sudah di state ini)
    Core->>Gate: REST POST /gate/api/v1/issue (idempoten by order_code)
    Note over Gate: Generate N Signed QR (TS1) + tulis Outbox metadata atomik
    Gate-->>Core: 201 Created (issued_ticket_count)
    Core->>Core: TX2: PAID + catat core_processed_webhooks (jika gagal, balas 503 untuk retry/reconcile)
    Core-->>Pay: 200 OK
    Gate->>Gate: In-App Mailbox SENT sinkron; SMTP/WA async via admin/cron/post-response (leased row)
    Buyer->>Core: Redirect ke /order/{order_code} (otorisasi cookie / ?k= HMAC dari email)
    Staff->>Gate: Scan QR (POST /gate/api/v1/checkin)
    Note over Gate: Cek HMAC + event_ref + Atomic UPDATE (affected_rows === 1)
    Gate-->>Staff: VALID (hijau) / DUPLICATE / INVALID_SIGNATURE (merah)
```

### 3.3 Deep Modules, Seams, & Adapters (`codebase-design`)

Setiap modul ditempatkan di `application/libraries/tiketsync/` sebagai *deep module* dengan **interface kecil**, perilaku kompleks tersembunyi di dalam, dan menerima dependensi lewat konstruktor agar dapat diuji tanpa `curl` atau SMTP nyata.

| Module | Interface (Ringkas) | Tanggung Jawab Tersembunyi | Seam & Adapter |
|---|---|---|---|
| **`InventoryHoldModule`** | `createHoldOrder($eventId, $tierId, $qty, $buyer, $corrId): HoldResult` | **Urutan lock global wajib:** `core_ticket_tiers` `FOR UPDATE` terlebih dahulu, lalu `core_orders` `FOR UPDATE` di dalam transaksi yang sama. Jumlahkan `qty` order `HELD` kadaluarsa yang terkunci → kurangi `held_quota` dengan guard `WHERE held_quota >= ?` → validasi 1–4 tiket → simpan `HELD` & `COMMIT`. Baru memanggil `PaymentGatewaySeam` **di luar** lock DB (menyertakan `order_code` sebagai idempotency key `charge`); bila gagal, jalankan TX2 kompensasi (`CANCELLED` + kembalikan `held_quota`). | Menerima `PaymentGatewaySeam` |
| **`PaymentGatewaySeam`** | `createCharge($orderPayload, $corrId): ChargeRef`<br/>`fetchChargeStatus($chargeId, $corrId): ChargeStatus` | Kontrak tunggal komunikasi ke layanan pembayaran (termasuk rekonsiliasi status jika webhook hilang). `createCharge` bersifat idempoten berdasarkan `external_order_code`; `return_url` hanya membawa `/order/{order_code}` tanpa token rahasia `?k=`. | **`SyncPayLocalAdapter`** (default, HTTP REST loopback ke `/syncpay/api/v1/*`) |
| **`WebhookReceiverModule`** | `handleSyncPayWebhook($rawBody, $headers): WebhookVerdict` | Validasi jendela waktu anti-replay (±300 detik), verifikasi `HMAC-SHA256` kanonik *constant-time* (`hash_equals()` menggunakan **`SYNCPAY_WEBHOOK_SECRET`**), cek `core_processed_webhooks`. Dalam TX1 (urutan lock: `core_ticket_tiers` → `core_orders`): jika `HELD`, pindahkan `held_quota → sold_quota` dan set `PAID_PENDING_FULFILLMENT`; jika **sudah `PAID_PENDING_FULFILLMENT`** (branch *retry/resume*), **lewati** mutasi kuota dan langsung lanjut ke `TicketFulfillmentSeam`; jika `EXPIRED`/`CANCELLED` (terlambat), coba re-alokasi stok atau tandai `PAID_LATE_CONFLICT`. Setelah `Gate /issue` sukses, TX2 set `PAID`, simpan `issued_ticket_count`, & catat `core_processed_webhooks`. Jika `Gate` gagal/timeout, kembalikan `503`. | Menerima `TicketFulfillmentSeam` |
| **`TicketSignerModule`** | `issueTicketsForOrder($orderPayload, $corrId): IssuedBatch`<br/>`verifyToken($rawToken): TokenClaims\|Error`<br/>`renderQrSvg($rawToken, $size): string` | Generator `ticket_public_id` acak 128-bit (`random_bytes(16)`), penandatangan `TS1.<public_id>.<hmac_sha256>`, verifikasi *constant-time*, dan generator matriks **QR SVG murni** (tanpa `ext-gd`). `APP_QR_SECRET` **hanya** dimiliki layanan `Gate`; token penuh tidak pernah disimpan plaintext di DB. | Tidak butuh adapter eksternal (fungsi deterministik/kriptografis) |
| **`OutboxDispatcherModule`** | `enqueueETicket($order, $tickets, $corrId)`<br/>`dispatchPending($limit = 1): DispatchReport` | Menyimpan **metadata** `Outbox Message` (tanpa token QR mentah/SVG) atomik bersama penerbitan tiket. `IN_APP_MAILBOX` langsung selesai (`SENT`) saat penerbitan. Kanal eksternal lambat (`SMTP_EMAIL`, `WA_WEBHOOK`) memakai **atomic row leasing** (`locked_until`, `claim_token`) dengan backoff `10s → 30s → 120s → FAILED` (maks 3x) dan **hanya** dipicu dari rute **Admin** (`/admin/mailbox`, `/gate/outbox/dispatch`), CLI cron opsional VPS, atau `fastcgi_finish_request()` pasca-respons — **tidak pernah** dari poller publik `/api/xray/stream` atau `/order/{code}/status`. | **`NotificationChannelSeam`** |
| **`NotificationChannelSeam`** | `send($message): DeliveryResult` | Kontrak seragam pengiriman e-tiket ke berbagai kanal tanpa mengubah logika bisnis. | 1. **`InAppMailboxAdapter`** (wajib, metadata → render SVG QR dinamis saat dilihat)<br/>2. **`SmtpEmailAdapter`** (aktif bila env SMTP VPS terisi, connect timeout 3s)<br/>3. **`WhatsAppWebhookAdapter`** (opsional generic JSON POST webhook: `WA_WEBHOOK_URL` + bearer opsional `{to, message, order_code, ticket_url, correlation_id}`, timeout 3s) |
| **`GateCheckInModule`** | `checkIn($rawToken, $selectedEventRef, $staffId, $corrId): CheckInVerdict` | Urutan wajib: verifikasi signature HMAC → cocokkan `event_ref` → jalankan SQL kondisional atomik (`UPDATE gate_tickets SET status='CHECKED_IN', checked_in_at=NOW(), checked_in_by_staff_id=? WHERE ticket_public_id=? AND event_ref=? AND status='ISSUED'`) → cek `affected_rows() === 1` → tulis `gate_scan_audits` (tanpa menyimpan token QR mentah!). | Tidak butuh adapter eksternal |
| **`EaiTelemetryModule`** | `recordHop($hopData): void`<br/>`getRecentStream($afterId, $limit): array`<br/>`getOrderTrace($correlationId): array` | Sanitasi field sensitif (masking secret/token QR mentah), penyimpanan *append-only* ke `eai_wire_logs`, penyediaan data polling JSON untuk layar Live EAI X-Ray. | Dipanggil melalui HTTP client internal `InternalHttpClient` |

**Catatan Arsitektural Loopback & Worker Pool Aman (Keputusan Builder):**  
Karena ketiga layanan tinggal di satu host CI3, pemanggilan REST antar-layanan (`Core → SyncPay`, `SyncPay → Core`, `Core → Gate`) dijalankan melalui **`InternalHttpClient`** dengan mode `INTERNAL_TRANSPORT = 'auto'`:
- **Mode TCP `curl` nyata (default di Linux VPS `php8.3-fpm` & uji multi-port lokal `18081/18082/18083`):** Timeout ketat (**connect 1s, total 3s**) menuju `INTERNAL_BASE_URL` (pada VPS diarahkan ke blok server HTTP lokal `http://127.0.0.1:<port_nginx>` tanpa `301` redirect HTTPS, dengan header `Host` domain asli dan `X-Forwarded-Proto: https`). `deploy/nginx-tiketsync.conf` menyertakan rekomendasi **`pm.max_children >= 40`** (sesuai RAM VPS) dan `fastcgi_read_timeout 15s`.
- **Mode `LocalSignedHttpKernel` otomatis (Windows single-worker `php-cgi.exe` / `php -S` bila target `host:port` sama dengan `$_SERVER['HTTP_HOST']`):** Hasil pengecekan FlyEnv lokal (`127.0.0.1:9074`) menunjukkan `php-cgi.exe` Windows adalah *single-worker* sehingga `curl` loopback ke port yang sama akan *deadlock*. Pada kondisi tersebut, `InternalHttpClient` mengirim *signed HTTP envelope* yang identik (`method`, `path`, header `X-Service-Signature`, `X-Service-Timestamp`, `X-Idempotency-Key`, `X-Correlation-ID`, `raw_body`) melewati verifier HMAC, anti-replay, idempotensi, controller layanan, dan pencatatan `eai_wire_logs` yang sama persis tanpa risiko hang di laptop FlyEnv/Laragon Windows dosen.

---

## 4. State Machines & Edge-Case Matrix

### 4.1 Transisi Status

```text
Order (core_orders.status)
  HELD ──(webhook PAID tepat waktu)──► PAID_PENDING_FULFILLMENT ──(Gate /issue OK)──► PAID
  HELD ──(lewat hold_expires_at)─────► EXPIRED
  HELD ──(PAYMENT_FAILED / gagal createCharge)─► CANCELLED
  EXPIRED / CANCELLED ──(webhook PAID terlambat, stok habis)──► PAID_LATE_CONFLICT (alert review admin)
  EXPIRED / CANCELLED ──(webhook PAID terlambat, stok cukup)──► PAID_PENDING_FULFILLMENT ──► PAID

Payment Charge (syncpay_charges.status)
  PENDING ──(konfirmasi bayar)───────► PAID
  PENDING ──(melewati expires_at)────► EXPIRED
  PENDING ──(simulasi gagal bayar)───► FAILED

E-Ticket (gate_tickets.status)
  ISSUED ──(Gate Check-In pertama)───► CHECKED_IN
  ISSUED ──(dibatalkan admin)────────► VOIDED

Outbox Message (gate_outbox_messages.status)
  PENDING ──(semua kanal aktif OK)───► SENT
  PENDING ──(gagal sementara)────────► RETRYING ──(maks 3x gagal)──► FAILED
```

### 4.2 Matriks Penanganan Kasus Nyata (Edge Cases)

| Skenario | Mekanisme Penanganan | Hasil Sistem |
|---|---|---|
| **War tiket / 20 request serentak rebut sisa 3 tiket** | `SELECT ... FOR UPDATE` pada baris `core_ticket_tiers` di dalam transaksi InnoDB. | Tepat 3 tiket ter-hold; request sisanya ditolak `409 Conflict` rapi; kuota tidak pernah minus. |
| **Order tidak dibayar melewati tenggat (default 10 menit)** | Reklamasi inline saat ada akses katalog atau checkout berikutnya (plus opsi CLI sweep). | `Order` → `EXPIRED`, `qty` kembali ke `available_qty`. |
| **Webhook bayar dikirim dua kali (duplikat)** | Tabel `core_processed_webhooks` dengan `UNIQUE(idempotency_key)`. | Permintaan ke-2 dibalas `200 OK (duplicate_ignored)`; tidak memanggil ulang `/gate/api/v1/issue`, tercatat sebagai `IDEMPOTENT_HIT` di X-Ray. |
| **Webhook palsu / body dimodifikasi** | Verifikasi `hash_equals(hmac_sha256(timestamp + '.' + rawBody, secret), headerSig)` dan cek selisih timestamp ≤ 300 detik. | Ditolak `401 Unauthorized`; dicatat `HMAC_INVALID` di X-Ray; status `Order` tidak berubah. |
| **Webhook hilang / tertahan** | Endpoint rekonsiliasi `Core` memanggil `GET /syncpay/api/v1/charges/{charge_id}` lalu menjalankan alur pelunasan idempoten yang sama. | Status `Order` tersinkronkan otomatis tanpa input manual admin. |
| **Webhook gagal/timeout saat `Core → Gate /issue`** | `Core` sudah menyimpan `PAID_PENDING_FULFILLMENT` (kuota sudah pindah dari `held` ke `sold`), belum menandai `core_processed_webhooks`, dan membalas `503`. Saat webhook dikirim ulang (*resend* dari `SyncPay` atau tombol rekonsiliasi pembeli/admin), `Core` mengenali `PAID_PENDING_FULFILLMENT`, **melewati** mutasi kuota, lalu memanggil ulang `Gate /issue` yang idempoten lewat `UNIQUE(order_code, ticket_index)`. | Tidak ada order lunas tanpa tiket, tidak ada pengurangan kuota ganda, dan tidak ada tiket duplikat. |
| **Webhook `PAID` datang terlambat setelah hold kadaluarsa / batal** | Transaksi (lock `core_ticket_tiers` → `core_orders`) mencoba re-lock kuota: bila stok masih cukup, otomatis alokasi ulang → `PAID_PENDING_FULFILLMENT` → terbitkan tiket; bila stok sudah habis, tandai `PAID_LATE_CONFLICT` (tampil sebagai badge peringatan di `/admin`, tanpa refund otomatis). | Tidak pernah memaksa stok minus; konflik terlihat transparan di dashboard admin. |
| **Webhook `PAYMENT_FAILED` atau `PAYMENT_EXPIRED`** | `Core` langsung mengunci (`core_ticket_tiers` → `core_orders`), mengubah `HELD → CANCELLED` (atau `EXPIRED`), dan mengembalikan `held_quota` dengan guard `WHERE held_quota >= ?` (menjaga rasio 1:1 `Order`–`Payment Charge`). | Kuota langsung kembali tersedia; pembeli cukup membuat order baru bila ingin mencoba ulang. |
| **1 Order berisi 3 tiket datang di waktu berbeda** | Setiap tiket memiliki `ticket_public_id` dan **Signed QR Code** terpisah (`1 Tiket = 1 QR`). | Check-in tiket #1 tidak mengunci tiket #2 dan #3. |
| **QR yang sama dipindai ke-2 kali (atau serentak di 2 HP)** | Atomic SQL `UPDATE gate_tickets SET status='CHECKED_IN', checked_in_at=NOW(), checked_in_by_staff_id=? WHERE ticket_public_id=? AND event_ref=? AND status='ISSUED'`. | Hanya 1 permintaan mendapat `affected_rows() === 1` (`VALID`). Sisanya langsung `DUPLICATE` + menampilkan jam *check-in* pertama. |
| **QR dipalsukan / diubah 1 karakter** | Validasi signature `HMAC-SHA256` *constant-time* sebelum menyentuh pembaruan status. | Ditolak `INVALID_SIGNATURE` + tercatat di `gate_scan_audits` (tanpa menyimpan token mentah). |
| **QR asli tapi dipakai di Event berbeda** | Klausa `AND event_ref = ?` di validasi gate. | Ditolak `WRONG_EVENT` + nama event yang benar ditampilkan ke petugas. |
| **Kamera tidak tersedia / rusak di laptop dosen** | Input teks cadangan / *paste* token / *USB QR barcode reader* di halaman yang sama. | Tetap bisa diuji penuh di `localhost` saat penilaian BOC tanpa webcam. |

---

## 5. Skema Data Terisolasi per Layanan

Seluruh tabel menggunakan engine **`InnoDB`** dan charset **`utf8mb4_unicode_ci`**. **Aturan keras:** Tidak ada `FOREIGN KEY` maupun `JOIN` lintas prefiks (`core_*`, `syncpay_*`, `gate_*`, `eai_*`). Referensi lintas layanan hanya berupa kode publik (`order_code`, `charge_id`, `event_ref`, `correlation_id`).

### 5.1 Layanan 1 — `Core & Inventory` (`core_*`)
- `core_staff_users`: `id`, `username` (UNIQUE), `full_name`, `password_hash` (bcrypt `password_hash()`), `role` (`ADMIN` | `GATE`), `is_active`, `created_at`.
- `core_events`: `id`, `slug` (UNIQUE), `title`, `venue`, `event_date`, `description`, `banner_theme`, `status` (`DRAFT` | `PUBLISHED` | `CLOSED`), `created_at`, `updated_at`.
- `core_ticket_tiers`: `id`, `event_id` (FK internal ke `core_events`), `name`, `price_idr`, `total_quota`, `held_quota`, `sold_quota`, `sort_order`. *(Invarian keras: `held_quota >= 0`, `sold_quota >= 0`, `held_quota + sold_quota <= total_quota`.)*
- `core_orders`: `id`, `order_code` (UNIQUE, mis. `ORD-20261225-XXXX`), `access_salt` (random hex per order untuk derivasi *stateless* token `?k=` via `HMAC-SHA256('order_access:' . order_code . ':' . access_salt, ORDER_ACCESS_SECRET)` — tidak menyimpan token mentah, tetapi dapat diregenerasi aman saat webhook/issue untuk tautan lintas perangkat di Email/WA), `correlation_id` (INDEX), `event_id`, `tier_id`, `qty` (1–4), `unit_price_idr`, `total_amount_idr`, `buyer_name`, `buyer_email`, `buyer_phone`, `payment_charge_id` (ref teks ke SyncPay), `issued_ticket_count` (default `0`), `status` (`HELD` | `PAID_PENDING_FULFILLMENT` | `PAID` | `EXPIRED` | `CANCELLED` | `PAID_LATE_CONFLICT`), `hold_expires_at` (INDEX), `paid_at`, `created_at`, `updated_at`.
- `core_processed_webhooks`: `id`, `idempotency_key` (UNIQUE), `source_service`, `event_type`, `charge_id`, `order_code`, `correlation_id`, `processing_result`, `received_at`.

### 5.2 Layanan 2 — `SyncPay Gateway` (`syncpay_*`)
- `syncpay_charges`: `id`, `charge_id` (UNIQUE, **32-hex acak 128-bit** agar tidak bisa ditebak untuk membatalkan pesanan orang lain), `external_order_code` (**UNIQUE** — menjamin `createCharge` idempoten bila request awal timeout), `correlation_id` (INDEX), `amount_idr`, `channel` (`QRIS` | `VA_BCA` | `VA_MANDIRI` | `EWALLET`), `qris_payload`, `va_number`, `callback_url`, `return_url` (tanpa token rahasia `?k=`), `status` (`PENDING` | `PAID` | `EXPIRED` | `FAILED` — transisi wajib atomik `WHERE charge_id = ? AND status = 'PENDING'`), `expires_at`, `paid_at`, `created_at`, `updated_at`.
- `syncpay_webhook_deliveries`: `id`, `charge_id` (FK internal), `event_type` (`PAYMENT_PAID` | `PAYMENT_EXPIRED` | `PAYMENT_FAILED`), `idempotency_key`, `target_url`, `http_status`, `signature_sent`, `is_tampered_test` (0/1), `attempt_number`, `response_snippet`, `latency_ms`, `sent_at`.

### 5.3 Layanan 3 — `Gate, Ticket & Notification Hub` (`gate_*`)
- `gate_tickets`: `id`, `ticket_public_id` (UNIQUE, 32-hex dari 128-bit random), `order_code`, `ticket_index` (`TINYINT`, 1..4), `UNIQUE(order_code, ticket_index)` *(menjamin idempotensi penerbitan)*, `event_ref` (INDEX — **`core_events.slug`** sebagai pengenal publik lintas layanan), `event_title_snapshot`, `tier_name_snapshot`, `holder_name`, `holder_email`, `holder_phone`, `correlation_id` (INDEX), `status` (`ISSUED` | `CHECKED_IN` | `VOIDED`), `checked_in_at`, `checked_in_by_staff_id`, `issued_at`. *(Token QR lengkap `TS1.<public_id>.<hmac>` tidak disimpan plaintext.)*
- `gate_outbox_messages`: `id`, `order_code`, `channel` (`IN_APP_MAILBOX` | `SMTP_EMAIL` | `WA_WEBHOOK`), `UNIQUE(order_code, channel)` *(menjamin idempotensi antrean)*, `correlation_id` (INDEX), `recipient`, `subject`, `payload_json` *(hanya metadata: `order_code`, `ticket_public_ids[]`, `event_title_snapshot`, `tier_name_snapshot`, `holder_name`, `ticket_view_url`; tanpa token QR/SVG mentah)*, `status` (`PENDING` | `SENT` | `RETRYING` | `FAILED`), `attempts`, `max_attempts` (default `3`), `locked_until` (nullable — *atomic row lease*), `claim_token` (nullable), `next_retry_at` (INDEX), `last_error`, `sent_at`, `created_at`.
- `gate_scan_audits`: `id`, `ticket_public_id` (nullable bila QR rusak), `event_ref_selected`, `event_ref_actual`, `verdict` (`VALID` | `DUPLICATE` | `INVALID_SIGNATURE` | `WRONG_EVENT` | `NOT_FOUND` | `VOIDED`), `staff_id`, `correlation_id`, `message`, `scanned_at` (INDEX).

### 5.4 Lapisan Observabilitas — `EAI Wire Log` (`eai_*`)
- `eai_wire_logs`: `id` (BIGINT AUTO_INCREMENT), `correlation_id` (INDEX), `source_service` (`CORE` | `SYNCPAY` | `GATE` | `OUTBOX` | `CLIENT`), `target_service`, `protocol` (`REST` | `WEBHOOK` | `OUTBOX` | `SCAN`), `http_method`, `endpoint`, `http_status`, `hmac_status` (`VALID` | `INVALID` | `NA`), `idempotency_status` (`NEW` | `DUPLICATE` | `NA`), `latency_ms`, `payload_summary_json` (tersanitasi), `created_at` (INDEX).

*(Catatan Builder: nama kolom referensi `order_code`, `event_ref`, dan `correlation_id` memakai tipe `VARCHAR(64)` seragam agar indeks cepat dan konsisten di MySQL 5.7+.)*

---

## 6. Kontrak REST API & Webhook Antar-Layanan

### 6.1 Header Standar Integrasi & Pemisahan Secret
- `X-Correlation-ID`: UUID/ID pendek unik per transaksi yang diteruskan ke semua layanan.
- `X-Service-Signature`: `HMAC-SHA256(timestamp + "\n" + strtoupper(method) + "\n" + normalized_path_and_query + "\n" + sha256(raw_body), SECRET)` dalam hex lowercase — **mengikat method & path** agar signature `GET` tidak dapat di-*replay* ke endpoint lain. Secret dipisah: **`INTERNAL_EAI_SECRET`** (panggilan internal `Core ↔ SyncPay ↔ Gate`), **`SYNCPAY_WEBHOOK_SECRET`** (webhook `SyncPay → Core`), dan **`ORDER_ACCESS_SECRET`** (token akses `?k=` lintas perangkat).
- `X-Service-Timestamp`: Unix epoch detik (ditolak bila selisih > 300 detik dari waktu server).
- `X-Idempotency-Key`: Unik per kejadian pembayaran (mis. `pay_paid_<charge_id>`), tetap sama saat webhook dikirim ulang (*resend/retry*).

### 6.2 Daftar Endpoint Utama

**A. Publik (Buyer / HP Penguji)**
- `GET /` — Katalog event aktif & sisa kuota *real-time*.
- `GET /event/{slug}` — Detail event, pilihan **Ticket Tier**, form Guest Express Checkout (qty 1–4, nama, email, no. WA opsional).
- `POST /checkout` — Membuat `Order` (`HELD`) + memanggil `SyncPay` + redirect ke halaman bayar.
- `GET /order/{order_code}` — Halaman **E-Ticket** multi-QR (otorisasi lewat cookie `HttpOnly; SameSite=Lax` yang diset saat `POST /checkout`, atau `?k={access_token}` HMAC dari link `In-App Mailbox`/Email saat dibuka di perangkat lain; diverifikasi *constant-time* `hash_equals()`). Polling status otomatis tiap 1,5 detik saat masih `HELD` / `PAID_PENDING_FULFILLMENT`.
- `GET /order/{order_code}/status` *(wajib cookie atau `?k=` valid)* — Endpoint ringan JSON status order & `issued_ticket_count` (murni baca `core_orders`, tanpa dispatch outbox).
- `POST /order/{order_code}/reconcile` *(wajib cookie atau `?k=` valid)* — Tombol rekonsiliasi manual jika webhook tertahan atau penerbitan tiket tertunda.

**B. SyncPay Gateway (`/syncpay/...`)**
- `POST /syncpay/api/v1/charges` *(signed internal, idempoten by `order_code`)* — Membuat `Payment Charge` baru.
- `GET /syncpay/api/v1/charges/{charge_id}` *(signed internal)* — Mengambil status terkini untuk rekonsiliasi.
- `GET /syncpay/pay/{charge_id}` — Halaman pembayaran simulasi QRIS 1-Tap untuk HP pembeli (`charge_id` 128-bit acak).
- `POST /syncpay/pay/{charge_id}/confirm` — Transisi atomik `WHERE charge_id = ? AND status = 'PENDING'`, menembak **1x webhook inline** ke `Core` (connect 1s, total 3s), lalu langsung mengarahkan browser ke `return_url` (`/order/{order_code}`) tanpa menahan *worker* dengan retry panjang.
- `GET /syncpay/console` *(login Admin)* — Konsol Gateway Sandbox alami: daftar transaksi `syncpay_charges`, riwayat pengiriman webhook, tombol **Resend Webhook (Idempotency Test)**, dan tombol **Send Tampered Signature (Security Test)**.

**C. Core Internal Read & Webhook Receiver**
- `POST /api/webhooks/syncpay` *(signed SyncPay)* — Menerima notifikasi pembayaran.
- `GET /api/internal/events` *(signed internal)* — Daftar event terpublikasi (`slug`, `title`, `status`) untuk dropdown `Gate Scanner`.
- `GET /api/internal/summary` *(signed internal)* — Ringkasan KPI `core_*` (`held_total`, `sold_total`, `late_conflicts_count`) untuk layar `/xray` & `/admin`.

Contoh payload webhook `SyncPay → Core`:
```json
{
  "event": "PAYMENT_PAID",
  "charge_id": "PAY-9F3K2L",
  "order_code": "ORD-20261225-A7B2",
  "amount_idr": 150000,
  "channel": "QRIS",
  "paid_at": "2026-12-25T15:10:05+07:00"
}
```
Respons `Core`: `200 OK` (`{"status":"processed"}` atau `{"status":"duplicate_ignored"}`), `401 Unauthorized` (`{"error":"invalid_signature"}` atau `timestamp_expired`), `422 Unprocessable Entity` (nominal tidak cocok), `503 Service Unavailable` (jika `Gate /issue` gagal/timeout agar `SyncPay` melakukan retry aman).

**D. Gate, Ticket & Notification Hub (`/gate/...`)**
- `POST /gate/api/v1/issue` *(signed internal, idempoten by `order_code`)* — Menerbitkan `qty` buah `E-Ticket` + metadata **Outbox Message** atomik (`IN_APP_MAILBOX` langsung `SENT`).
- `GET /gate/api/v1/orders/{order_code}/tickets` *(signed internal)* — Mengembalikan status tiket terkini (`ISSUED`/`CHECKED_IN`/`VOIDED`, `checked_in_at`) beserta `qr_token` yang ditandatangani *on-the-fly* oleh `Gate`.
- `GET /gate/api/v1/summary` *(signed internal)* — Ringkasan check-in & kesehatan outbox untuk `/admin` & `/xray`.
- `POST /gate/api/v1/tickets/{ticket_public_id}/void` *(signed internal)* — Dipanggil aksi **Void Tiket** di panel Admin.
- `GET /gate/scanner` *(login `GATE` / `ADMIN`)* — Antarmuka kamera pemindai QR (`html5-qrcode`) + fallback input manual/USB.
- `POST /gate/api/v1/checkin` *(login `GATE` / `ADMIN`)* — Memvalidasi token QR dan mengunci check-in atomik.
- `POST /gate/outbox/dispatch` *(login `ADMIN`)* — Memicu pengiriman ulang manual **Outbox Message** yang berstatus `RETRYING`/`FAILED`.

**E. Admin, Mailbox & Live EAI X-Ray**
- `GET /auth/login`, `POST /auth/login`, `GET /auth/logout` — Autentikasi staf (`ADMIN` / `GATE`).
- `GET /admin` *(login `ADMIN`)* — Ringkasan KPI (mengagregasi endpoint internal `Core` + `Gate`), peringatan `PAID_LATE_CONFLICT`, & aksi **Void Tiket** pada daftar tiket.
- `GET /admin/events` (+ create/edit/toggle tier) — CRUD Event & **Ticket Tier** secara wajar.
- `GET /admin/mailbox` *(login `ADMIN`)* — **Built-in Outbox & Mailbox Viewer** (merender HTML e-tiket & SVG QR secara dinamis dari metadata `payload_json` agar tidak pernah menyimpan token QR mentah di database).
- `GET /xray` *(publik read-only tanpa PII)* — **Live EAI Traffic & Event X-Ray Console**.
- `GET /api/xray/stream?after_id={id}` — Endpoint JSON polling tiap 2 detik untuk animasi pipa aliran data antar-layanan (murni read-only, **tidak** memicu dispatch outbox).

---

## 7. Desain Pengalaman Pengguna & Identitas Visual (*"Stage Pass & Mission Control"*)

### 7.1 Arah Desain (`unslop`), Surface Modes (`impeccable`), & Tokens (`ui-ux-pro-max` / `design-system`)

**5-Line Direction (`unslop`):**
- **Product:** Sistem pemesanan tiket event dan konser lintas tiga layanan otomatis dengan kode QR bertanda tangan kriptografis untuk penguji expo, petugas gate, dan panitia.
- **Character:** Presisi, cepat, dan tegas — mudah dipindai di bawah lampu aula maupun dari jarak 2 meter di depan stan.
- **World:** Dua ruang nyata yang saling terhubung: **fisik tiket konser cetak** (*paper & perforation*) untuk pengunjung, dan **panel kendali panggung/jaringan malam** (*instrument console*) untuk petugas & layar monitor expo.
- **Moments:** (1) Kartu **E-Ticket Stage Pass** dengan perforasi putus-putus dan QR SVG berkontras maksimal, serta (2) **Diagram Pipa 3 Layanan Live EAI X-Ray** yang menyala sesuai protokol setiap ada pesan masuk.
- **Signature:** Garis perforasi tiket (`dashed` tear-line) pada permukaan *Stage Pass* dan titik status koneksi hidup (*live status dot*) di konsol *Mission Control*.

**Surface Modes (`impeccable`):**
- **`Persuade`:** Katalog / landing event (`GET /`) — judul, jadwal, harga, dan tombol pesan jelas dalam 3 detik pertama.
- **`Operate`:** Express Checkout, halaman bayar `SyncPay`, **E-Ticket Pass**, **Gate Scanner**, Admin, Mailbox Viewer, dan **Live EAI X-Ray** — mengutamakan kecepatan baca, kontras, dan kejelasan tindakan dibanding dekorasi.

**3-Layer Design Tokens (`Primitive → Semantic → Component`):**

| Layer | Token | *Stage Pass* (Light) | *Mission Control* (Dark) | Kegunaan |
|---|---|---|---|---|
| Primitive / Semantic | `--color-bg` | `#F8F7F4` | `#0B0F19` | Latar kanvas utama |
| Primitive / Semantic | `--color-surface` | `#FFFFFF` | `#111827` | Kartu tiket / panel konsol |
| Primitive / Semantic | `--color-border` | `#E4E2DC` | `#1F2937` | Hairline tenang (tanpa glow neon) |
| Primitive / Semantic | `--color-text` | `#111318` | `#F8FAFC` | Teks utama (kontras > 12:1) |
| Primitive / Semantic | `--color-text-muted` | `#525866` | `#94A3B8` | Teks sekunder (kontras ≥ 4.5:1) |
| Semantic Accent | `--color-primary` | `#2563EB` (Cobalt) | `#06B6D4` (Cyan `REST`) | Aksi utama & jejak `REST` |
| Semantic Flow | `--color-webhook` / `--color-outbox` | `#D97706` (Amber) | `#F59E0B` / `#8B5CF6` | Penanda `WEBHOOK` & `OUTBOX` |
| Semantic Verdict | `--color-valid` / `--color-invalid` | `#16A34A` / `#DC2626` | `#10B981` / `#EF4444` | Hasil *check-in* (`VALID` vs `DUPLICATE`/`INVALID`) |
| Component | `--qr-canvas-bg` | `#FFFFFF` | `#FFFFFF` | Kanvas wajib putih murni + *quiet zone* lebar untuk **QR SVG** |

**Standar Craft, Responsif, & Copywriting (`ui-ux-pro-max`, `design-taste-frontend`, `taste-copywriting`):**
- **Tipografi:** `Inter` untuk UI dan `JetBrains Mono` untuk kode order, ID tiket, trace log, dan nominal; wajib menyertakan *system fallback stack* (`system-ui, sans-serif` / `ui-monospace, monospace`) agar tetap rapi saat dibuka offline di `.zip` BOC.
- **Grid & Ikon:** Grid spasi kelipatan **4px**; ikon garis **SVG** konsisten **16/18px (`stroke-width: 1.5`)** — dilarang memakai emoji sebagai ikon UI. Tanpa teks gradien, blob dekoratif, *badge* hype, atau klaim sosial palsu.
- **Aksesibilitas & Mobile:** Target sentuh minimal **44×44px**, *focus ring* terlihat jelas untuk navigasi keyboard, hormati `prefers-reduced-motion`, tanpa scroll horizontal di **375px / 768px / 1024px / 1440px**.
- **Copywriting Bahasa Indonesia:** *Sentence case*, label tombol 2–4 kata kerja + objek (mis. *"Pesan dan tahan kuota"*, *"Konfirmasi bayar"*, *"Kirim ulang webhook"*), tanpa tanda seru berlebih, dan batasan diletakkan langsung di samping kontrol (mis. *"Maks. 4 tiket per pesanan"*). Pesan error menjelaskan apa yang berubah dan langkah perbaikan terkecil.

### 7.2 Sketsa Layout Utama

**1. HP Buyer — Express Checkout (Target 30–60 detik):**
```text
┌──────────────────────────────────┐
│ TIKETSYNC    [Event aktif: Live] │
├──────────────────────────────────┤
│ Soundwave Campus Fest 2027       │
│ 20 Jan 2027 • Aula Utama Kampus  │
├──────────────────────────────────┤
│ Pilih tier tiket:                │
│ (●) Regular  Rp 75.000  [Sisa 18]│
│ ( ) VIP      Rp 150.000 [Sisa  5]│
│ Jumlah: [ - ]  2  [ + ]  Maks. 4 │
├──────────────────────────────────┤
│ Nama   [ _____________________ ] │
│ Email  [ _____________________ ] │
│ No. WA [ (opsional) __________ ] │
│ [ [Icon: Spark] Isi data contoh ]│
├──────────────────────────────────┤
│ Total Rp 150.000                 │
│ [ Pesan & tahan kuota (10:00)  ] │
└──────────────────────────────────┘
```
*(Catatan: tombol "Isi data contoh" hanya pengisi form klien ringan agar penguji tidak perlu mengetik panjang di HP, bukan manipulasi stok/database.)*

**2. Halaman Simulasi Bayar `SyncPay` (1-Tap QRIS):**
```text
┌──────────────────────────────────┐
│ SYNCPAY SANDBOX     ORD-XXXX     │
├──────────────────────────────────┤
│ Total tagihan: Rp 150.000        │
│ Sisa waktu hold: 09:47           │
│ [ QRIS ] [ VA BCA ] [ E-Wallet ] │
│ ┌──────────────────────────────┐ │
│ │   [ SVG QRIS Simulasi ]      │ │
│ └──────────────────────────────┘ │
│ [  [Icon: Check] Konfirmasi bayar]│
│ (Tautan kecil: Simulasi gagal)   │
└──────────────────────────────────┘
```

**3. E-Ticket Pass (1 Order = Multi-QR Pass):**
```text
┌──────────────────────────────────┐
│ [Icon: Check] Lunas • 2 e-tiket  │
│ Order: ORD-XXXX  Trace: corr-8a  │
├──────────────────────────────────┤
│ Tiket 1 dari 2     [Belum scan]  │
│ ┌──────────────────────────────┐ │
│ │   [ SVG SIGNED QR #1 ]       │ │
│ └──────────────────────────────┘ │
│ ID: 8F3A...19C2 • Regular        │
├ - - - - - perforasi - - - - - - ┤
│ Tiket 2 dari 2     [Sudah masuk] │
│ ┌──────────────────────────────┐ │
│ │   [ SVG SIGNED QR #2 ]       │ │
│ └──────────────────────────────┘ │
│ ID: 2C9E...77A1 • Check-in 10:14 │
└──────────────────────────────────┘
```

**4. Layar Monitor Stan (`Live EAI X-Ray` — Dark Telemetry Console):**
```text
┌──────────────────────────────────────────────────────────────────────┐
│ TiketSync EAI X-Ray       [●] Live   Hold: 2 | Terjual: 14 | In: 9   │
├──────────────────────────────────────────────────────────────────────┤
│  [ CORE & INVENTORY ] ══(REST/HOLD)══► [ SYNCPAY GATEWAY ]           │
│          ▲                                     │                     │
│          └────────(HMAC WEBHOOK PAID)──────────┘                     │
│          │                                                           │
│     (ISSUE QR) ──► [ GATE & OUTBOX HUB ] ──► [MAILBOX / SMTP / WA]   │
├──────────────────────────────────────────────────────────────────────┤
│ Trace stream (real-time, PII masked)                                 │
│ 10:12:03  CORE → SYNCPAY   REST    201  18ms  corr-8a  charge created│
│ 10:12:09  SYNCPAY → CORE   WEBHOOK 200  24ms  HMAC:OK  IDEMP:NEW     │
│ 10:12:09  CORE → GATE      REST    201  11ms  corr-8a  2 QR issued   │
│ 10:12:09  GATE → OUTBOX    OUTBOX  200   6ms  corr-8a  SENT (mail)   │
│ 10:12:14  SYNCPAY → CORE   WEBHOOK 200   4ms  HMAC:OK  IDEMP:DUP     │
│ 10:12:41  SCAN → GATE      SCAN    200   7ms  VALID    tiket #1      │
│ 10:12:49  SCAN → GATE      SCAN    409   5ms  DUPLICATE tiket #1     │
└──────────────────────────────────────────────────────────────────────┘
```

---

## 8. Strategi Dual-Deployment, X-Banner Cetak, & Struktur PPT UAS

### 8.1 Dual-Deployment & Kontrak Kompatibilitas Lintas Runtime ([ADR 0004](../../adr/0004-cross-runtime-php74-php83-nginx-cloudflared.md))

Satu kode `.zip` yang sama wajib berjalan mulus di tiga lingkungan berikut:

| Lingkungan | PHP | Database | Web Server & Proxy | Catatan Khusus |
|---|---|---|---|---|
| **Lokal Dev (FlyEnv)** | `7.4.33` | `MySQL 5.7.44` | `Apache 2.4.72` (`.htaccess`) | `ext-gd` mati; QR wajib SVG murni. |
| **Laptop Dosen (BOC `.zip`)** | `7.4–8.x` | `MySQL / MariaDB` | `Apache` XAMPP/Laragon (`.htaccess`) | Tanpa edit `.env`, Redis, Docker, atau cron. |
| **VPS Live Expo** | **`8.3.6 (NTS)`** | **`MariaDB 10.11.14`** | **`Nginx` + `php8.3-fpm` + `cloudflared`** | `apache2` mati; TLS terminasi di Cloudflare. |

**4 Pengaman Wajib Lintas Runtime:**
1. **Patch CI `3.1.13` untuk PHP `8.3.6` + CSRF & Timezone:** Tambahkan atribut satu baris `#[AllowDynamicProperties]` pada kelas inti CI3 (`CI_Controller`, `CI_Model`, `CI_URI`, `CI_Router`, `CI_Loader`, `CI_Config`, `CI_Input`, `CI_Output`, `CI_Security`, `CI_Lang`, `CI_Benchmark`, `CI_Hooks`, `CI_Utf8`, `CI_Exceptions`, `CI_Log`, `CI_DB_driver`, `CI_DB_query_builder`, `CI_DB_result`, `CI_Session`, `CI_Form_validation`, dan **`CI_Email`**). Jalankan VPS dengan `ENVIRONMENT='production'` (`display_errors = 0`, log ke file) dan tekan `E_DEPRECATED`/`E_USER_DEPRECATED` agar tidak merusak output JSON, cookie, atau HMAC. *(Diverifikasi di CLI PHP `7.4.33`: `#[AllowDynamicProperties]` dibaca sebagai komentar `#` yang sah.)* Atur `csrf_exclude_uris` untuk rute API/webhook bertanda tangan dan set `csrf_regenerate = FALSE` (token per sesi). Kunci zona waktu **PHP (`date_default_timezone_set('Asia/Jakarta')`) dan sesi DB (`SET time_zone = '+07:00'`)** agar tidak terjadi selisih 7 jam antara VPS UTC dan aplikasi WIB.
2. **Konfigurasi Nginx (`deploy/nginx-tiketsync.conf`):** Nginx mengabaikan `.htaccess`, sehingga vhost wajib menyertakan:
   ```nginx
   location / {
       try_files $uri $uri/ /index.php?$query_string;
   }
   ```
   plus penerusan ke `php8.3-fpm.sock` (`pm.max_children >= 40` sesuai RAM VPS, `fastcgi_read_timeout 15s`), blokir folder `application/`, `system/`, `database/`, `deploy/`, serta **kunci rute internal-only** (`/api/internal/*`, `/syncpay/api/v1/*`, `/gate/api/v1/issue`, `/gate/api/v1/orders/*`, `/gate/api/v1/tickets/*/void`) dengan `allow 127.0.0.1; deny all;`.
3. **Sadar `cloudflared` & Bypass Loopback Lokal:**
   - Auto-detect `base_url` dan flag cookie `Secure` wajib membaca `HTTP_X_FORWARDED_PROTO === 'https'` serta `HTTP_CF_VISITOR` (`"scheme":"https"`) agar kamera `getUserMedia` di HP selalu berjalan di HTTPS.
   - Pada VPS, set `INTERNAL_BASE_URL=http://127.0.0.1:<port_nginx>` (menuju blok HTTP lokal yang **tidak** me-redirect `301` ke HTTPS, dengan header `Host` domain asli dan `X-Forwarded-Proto: https`) agar panggilan internal `Core ↔ SyncPay ↔ Gate` tetap di loopback lokal (~2ms) dan kebal dari *Bot Fight Mode* / *Managed Challenge* Cloudflare.
4. **Baseline SQL Portabel (`database/tiketsync.sql`):**
   Gunakan `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci` (hindari kolasi MySQL 8 `utf8mb4_0900_ai_ci`), simpan payload JSON sebagai `TEXT`/`LONGTEXT`, dan sertakan guard `WHERE held_quota >= ?` pada pengurangan kuota agar aman di *strict SQL mode* MariaDB 10.11 maupun MySQL 5.7.

**Konfigurasi Lingkungan Terpusat (`application/config/tiketsync.php`):**
- Membaca variabel environment (`getenv()`) atau fallback aman dari `application/config/tiketsync.local.php` (opsional, tidak wajib ada di ZIP BOC).
- Di **ZIP BOC**: nilai secret simulasi default disertakan di config agar dosen dapat langsung menjalankan tanpa edit file.
- Di **VPS Expo**: override lewat environment VPS (`APP_QR_SECRET`, `INTERNAL_EAI_SECRET`, `INTERNAL_BASE_URL`, `DB_*`, `SMTP_*`, opsional `WA_WEBHOOK_*`).
- **Seed Data Awal (`database/tiketsync.sql`):** Berisi 2–3 event konser/seminar realistis dengan tanggal aktif sekitar Januari 2027, 2–3 **Ticket Tier** per event, akun staf demo (`admin` & `gate` menggunakan `password_hash()` bcrypt yang dicantumkan jelas di `README.md`), serta beberapa data contoh agar dashboard langsung hidup.

### 8.2 Konsep X-Banner Cetak (60×160 cm — Aturan #5 & #8)
- **Atas (Header):** Logo `TiketSync` + Judul Resmi + Tagline *"Nol Overselling. Nol Tiket Ganda. Otomatis End-to-End."* + Mata Kuliah Integrasi Aplikasi Perusahaan & identitas tim.
- **Tengah (Hero Visual):** Diagram arsitektur 3 layanan (`Core ↔ SyncPay ↔ Gate/Outbox`) dengan palet *Mission Control* yang identik dengan layar monitor stan — langsung menjelaskan ke praktisi *mengapa* ini proyek EAI.
- **Bawah-Tengah (Interactive Demo CTA):** **QR Code Besar (≥15×15 cm)** mengarah ke URL permanen VPS HTTPS (`https://<domain-vps>/`) dengan teks langkah 1–2–3: *"1. Scan QR → 2. Pesan & Bayar Simulasi (30 dtk) → 3. Check-in di Layar Stan!"*
- **Footer:** 3 badge pembuktian teknis: `HMAC-SHA256 Webhook` · `InnoDB Row Lock` · `Atomic Single-Use QR` + logo CI3/MySQL.

### 8.3 Outline PPT UAS (Maks. 10–12 Slide Ringkas)
1. Judul, Anggota Kelompok, & Identitas Expo
2. Latar Belakang & 3 Masalah Lapangan (Overselling, Manual, Celah Gate)
3. Mengapa Bukan CRUD Biasa? (Konsep EAI & 3 Layanan Terisolasi)
4. Arsitektur *Federated Multi-Service CI3* & Diagram Sequence
5. Pencegahan Overselling (`SELECT ... FOR UPDATE` + Reklamasi Hold Inline)
6. Keamanan Pembayaran (`SyncPay` HMAC-SHA256, Anti-Replay, Idempotency Key)
7. Keamanan Tiket & Gate (`TS1` Signed SVG QR + Atomic `affected_rows === 1`)
8. Transactional Outbox & Multi-Channel Adapter (`Mailbox / SMTP / WA`)
9. Tampilan Antarmuka (*Stage Pass* & *Mission Control* + Hasil Uji Konkurensi)
10. Kesiapan Dual-Deployment & Demo Live Expo

---

## 9. Timeline Mundur (25 Des – 15 Jan BOC – 20 Jan Expo)

| Rentang Tanggal | Fokus Deliverable |
|---|---|
| **25 – 27 Des** | Finalisasi desain, copy core CI3 (`3.1.13`), setup DB `tiketsync.sql`, `InternalHttpClient`, & `EaiTelemetryModule`. |
| **28 Des – 2 Jan** | Implementasi `Core & Inventory` (`InventoryHoldModule` + `WebhookReceiverModule`) & `SyncPay Gateway` (page 1-tap QRIS + Sandbox Console). |
| **3 – 6 Jan** | Implementasi `Gate, Ticket & Notification Hub` (`TicketSignerModule` SVG QR + `OutboxDispatcherModule` + `InAppMailbox` + `SmtpEmailAdapter` + `GateCheckInModule` + kamera `html5-qrcode`). |
| **7 – 10 Jan** | UI polish *Stage Pass* & *Mission Control*, `Live EAI X-Ray`, skrip uji otomatis (konkurensi stok, duplicate/forged webhook, double scan), & deploy ke **VPS HTTPS**. |
| **11 – 14 Jan** | Desain & cetak **X-Banner 60×160 cm**, penyusunan **PPT UAS**, uji coba *dry-run* di laptop bersih ala dosen (tanpa `ext-gd` & tanpa VPS). |
| **15 Jan (H-5)** | **HARD DEADLINE:** Pack `.zip` (`Sourcecode + tiketsync.sql + PPT`) & unggah tautan ke **BOC** (Aturan #7 & #9). |
| **16 – 19 Jan** | Gladi bersih demo 30–60 detik dengan HP asli, uji pencahayaan QR pada banner cetak, & *feature freeze*. |
| **20 Jan** | **HARI-H EXPO PRODI** |

---

## 10. Keputusan Teknis yang Diserahkan ke Builder (*Left to the Builder*)

Hal-hal berikut boleh dipilih secara pragmatis oleh pelaksana saat menyusun rencana teknis dan kode tanpa mengubah desain arsitektur:
- Pemilihan library pure-PHP/JS pembuat matriks **QR SVG** (yang ringan, berlisensi permissive, dan teruji tanpa `ext-gd` di PHP 7.4 — misalnya port PHP murni atau `qrcode-generator` inline).
- Penataan folder internal CSS/JS statis (Tailwind build lokal ter-commit / CSS utility ringan / bundling lokal agar berjalan offline di ZIP BOC tanpa CDN wajib).
- Penentuan durasi default `hold_expires_at` (rekomendasi: **10 menit** — cukup bagi penguji, masuk akal sebagai sistem nyata).
- Struktur skrip uji otomatis untuk membuktikan skenario paralel (CLI PHP/Node multi-curl concurrency test terhadap endpoint checkout, webhook duplikat/palsu, dan double check-in).
- Pilihan provider SMTP VPS (mis. Gmail App Password / Brevo / Mailtrap / SMTP hosting) selama berada di balik `SmtpEmailAdapter`.
- Cara menyajikan efek suara *beep* valid/error di Gate Scanner (Web Audio API murni agar tidak perlu file MP3 eksternal).

---

## 11. Matriks Keterlibatan Skills

| Tahap | Skills yang Dilibatkan | Peran Nyata pada TiketSync |
|---|---|---|
| **Ideasi, Stress-Test, & Scope** | `brainstorming`, `grilling`, `ponytail` | Menyaring aturan dosen, mengunci Opsi A, memangkas fitur artifisial (*reset/fast-expire*), & mencegah *over-engineering* menuju deadline 15 Jan. |
| **Domain & Arsitektur** | `domain-modeling`, `codebase-design`, `egm-design` (audit subagent), `research` (builder-check) | Menghasilkan `GLOSSARY.md`, `ADR 0001–0004`, *deep modules* dengan seam/adapter bersih, serta audit risiko EAI & deployment PHP 8.3/Nginx/`cloudflared`. |
| **UI/UX, Visual, & Copywriting** | `impeccable`, `ui-ux-pro-max`, `design-system`, `unslop`, `design-taste-frontend`, `taste-copywriting`, `antislop` *(mode dipilih user sebelum coding UI)* | Menentukan *Surface Modes* (`Persuade`/`Operate`), 5-line Direction, token 3-layer `Stage Pass & Mission Control`, aksesibilitas 44px/4.5:1, grid 4px, ikon SVG garis, & copy Indonesia ringkas tanpa slop. |
| **Materi Expo & Presentasi** | `banner-design`, `slides` | Mengatur tata letak X-Banner cetak 60×160 cm (diagram identik layar stan + QR permanen VPS) dan deck PPT UAS 10–12 slide. |
| **Implementasi & Verifikasi (tahap berikutnya)** | `writing-plans`, `tdd` / `test-driven-development`, `verification-before-completion` | Memecah rencana teknis, menguji konkurensi *war tiket*, duplicate/forged webhook, *double check-in*, & *dry-run* dual-runtime (PHP 7.4 lokal + PHP 8.3 VPS). |
