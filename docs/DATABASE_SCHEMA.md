# Skema Basis Data

Skema portabel Karcisa (platform web TiketSync) tersedia pada [`database/tiketsync.sql`](../database/tiketsync.sql). Untuk basis data lama yang sudah terisi data, jalankan migrasi berurutan:
1. [`database/migrations/2026_12_26_01_add_organizers.sql`](../database/migrations/2026_12_26_01_add_organizers.sql)
2. [`database/migrations/2026_12_26_02_add_event_review.sql`](../database/migrations/2026_12_26_02_add_event_review.sql)

## Prinsip Portabilitas & Isolasi

- **Engine & Collation:** seluruh tabel memakai `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci` agar kompatibel dengan **MySQL 5.7+**, **MySQL 8.x**, dan **MariaDB 10.11+**.
- **Tanpa `CREATE DATABASE` / `USE`:** berkas SQL dapat diimpor langsung ke basis data target mana pun (misalnya `tiketsync` atau `tiketsync_test`).
- **Payload JSON portabel:** kolom JSON disimpan sebagai `TEXT` / `LONGTEXT` (tidak memakai tipe biner `JSON` khusus MySQL 5.7+/8.x).
- **Zona waktu konsisten:** `SET time_zone = '+07:00';` disetel di SQL dan di inisialisasi koneksi `mysqli`.
- **Zero cross-service FK:** tidak ada `FOREIGN KEY` yang melintasi prefiks `core_*`, `syncpay_*`, `gate_*`, dan `eai_*`. Referensi antar-layanan dilakukan dengan identifier bisnis seperti `order_code`, `event_ref`, `payment_charge_id`, dan `correlation_id`.

## ERD Terisolasi per Layanan

```mermaid
erDiagram
    core_organizers ||--o{ core_staff_users : "fk_core_staff_organizer"
    core_organizers ||--o{ core_events : "fk_core_events_organizer"
    core_events ||--o{ core_ticket_tiers : "fk_core_tiers_event"
    core_events ||--o{ core_orders : "fk_core_orders_event"
    core_ticket_tiers ||--o{ core_orders : "fk_core_orders_tier"

    syncpay_charges ||--o{ syncpay_webhook_deliveries : "fk_syncpay_deliveries_charge"

    core_organizers {
        int id PK
        varchar slug UK
        varchar name
        tinyint is_active
    }

    core_staff_users {
        int id PK
        varchar username UK
        enum role "ADMIN | ORGANIZER | GATE"
        int organizer_id FK "nullable"
        tinyint is_active
    }

    core_events {
        int id PK
        varchar slug UK
        varchar title
        datetime event_date
        enum status "PENDING_REVIEW | DRAFT | PUBLISHED | REJECTED | CLOSED"
        int organizer_id FK "nullable"
        varchar permit_ref
        varchar review_note
        int reviewed_by
        datetime reviewed_at
    }

    core_ticket_tiers {
        int id PK
        int event_id FK
        varchar name
        int price_idr
        int total_quota
        int held_quota
        int sold_quota
    }

    core_orders {
        int id PK
        varchar order_code UK
        char access_salt
        varchar correlation_id
        int event_id FK
        int tier_id FK
        tinyint qty
        varchar payment_charge_id
        enum status
        datetime hold_expires_at
    }

    core_processed_webhooks {
        int id PK
        varchar idempotency_key UK
        varchar source_service
        varchar event_type
        varchar order_code
        varchar processing_result
    }

    syncpay_charges {
        int id PK
        char charge_id UK
        varchar external_order_code UK
        varchar correlation_id
        int amount_idr
        enum channel "QRIS | VA_BCA | VA_MANDIRI | EWALLET"
        enum status "PENDING | PAID | EXPIRED | FAILED"
        datetime expires_at
    }

    syncpay_webhook_deliveries {
        int id PK
        char charge_id FK
        enum event_type
        varchar idempotency_key
        smallint http_status
        tinyint is_tampered_test
        int latency_ms
    }

    gate_tickets {
        int id PK
        char ticket_public_id UK
        varchar order_code
        tinyint ticket_index
        varchar event_ref
        varchar correlation_id
        enum status "ISSUED | CHECKED_IN | VOIDED"
        datetime checked_in_at
    }

    gate_outbox_messages {
        int id PK
        varchar order_code
        enum channel "IN_APP_MAILBOX | SMTP_EMAIL | WA_WEBHOOK"
        varchar correlation_id
        enum status "PENDING | SENT | RETRYING | FAILED"
        datetime locked_until
        char claim_token
    }

    gate_scan_audits {
        int id PK
        char ticket_public_id
        varchar event_ref_selected
        varchar event_ref_actual
        enum verdict
        varchar correlation_id
        datetime scanned_at
    }

    eai_wire_logs {
        bigint id PK
        varchar correlation_id
        enum source_service
        varchar target_service
        enum protocol "REST | WEBHOOK | OUTBOX | SCAN"
        smallint http_status
        enum hmac_status "VALID | INVALID | NA"
        enum idempotency_status "NEW | DUPLICATE | NA"
        int latency_ms
    }
```

## Ringkasan 12 Tabel

### 1. Core & Inventory (`core_*`)

| Tabel | Unique Key | Foreign Key (Intra-Service) | Peran |
|---|---|---|---|
| `core_organizers` | `slug` | — | Profil penyelenggara acara resmi dengan kill-switch `is_active` |
| `core_staff_users` | `username` | `organizer_id` → `core_organizers(id)` (nullable) | Akun staf (`ADMIN`, `ORGANIZER`, `GATE`) dengan hash `password_hash()` bcrypt |
| `core_events` | `slug` | `organizer_id` → `core_organizers(id)` (nullable) | Master event/konser (`PENDING_REVIEW`, `DRAFT`, `PUBLISHED`, `REJECTED`, `CLOSED`) plus kolom kurasi (`permit_ref`, `review_note`, `reviewed_by`, `reviewed_at`) |
| `core_ticket_tiers` | — | `event_id` → `core_events(id)` (`ON DELETE CASCADE`) | Harga & kuota (`total_quota`, `held_quota`, `sold_quota`) |
| `core_orders` | `order_code` | `event_id` → `core_events(id)`, `tier_id` → `core_ticket_tiers(id)` | Transaksi tamu, `access_salt`, `payment_charge_id`, status & `hold_expires_at` |
| `core_processed_webhooks` | `idempotency_key` | — | Ledger deduplikasi webhook agar pengiriman ulang tidak menggandakan e-tiket |

### 2. SyncPay Gateway (`syncpay_*`)

| Tabel | Unique Key | Foreign Key (Intra-Service) | Peran |
|---|---|---|---|
| `syncpay_charges` | `charge_id`, `external_order_code` | — | Tagihan pembayaran simulasi (QRIS, VA BCA, VA Mandiri, E-Wallet) |
| `syncpay_webhook_deliveries` | — | `charge_id` → `syncpay_charges(charge_id)` (`ON DELETE CASCADE`) | Riwayat percobaan webhook keluar, kode HTTP, latensi, dan flag `is_tampered_test` |

### 3. Gate, Ticket & Outbox Hub (`gate_*`)

| Tabel | Unique Key | Foreign Key | Peran |
|---|---|---|---|
| `gate_tickets` | `ticket_public_id`, `(order_code, ticket_index)` | — | Registri e-tiket (`ISSUED`, `CHECKED_IN`, `VOIDED`). **Tidak menyimpan** token `TS1` mentah |
| `gate_outbox_messages` | `(order_code, channel)` | — | Antrean *transactional outbox* metadata-only dengan *row leasing* (`locked_until`, `claim_token`) |
| `gate_scan_audits` | — | — | Log permanen setiap scan (`VALID`, `DUPLICATE`, `INVALID_SIGNATURE`, `WRONG_EVENT`, `NOT_FOUND`, `VOIDED`) |

### 4. EAI Observability (`eai_*`)

| Tabel | Index Utama | Peran |
|---|---|---|
| `eai_wire_logs` | `correlation_id`, `created_at` | Log *append-only* setiap hop `REST`, `WEBHOOK`, `OUTBOX`, `SCAN` dengan `payload_summary_json` ter-redaksi |

## Data Seed Bawaan

### Akun Staf Demo

| Username | Role | Penyelenggara | Nama Lengkap | Password Demo |
|---|---|---|---|---|
| `admin` | `ADMIN` | Platform (Global) | Administrator Karcisa | `AdminExpo2027!` |
| `eo_bem` | `ORGANIZER` | BEM Fakultas | Panitia BEM Fakultas | `EoBem2027!` |
| `eo_hmti` | `ORGANIZER` | HMTI Kampus | Panitia HMTI Kampus | `EoHmti2027!` |
| `gate` | `GATE` | Global | Petugas Gate Expo | `GateExpo2027!` |

### Event & Tier Contoh (Expo Jan 2027)

| Event | Slug | Penyelenggara | Tanggal | Tier | Harga (IDR) | Kuota |
|---|---|---|---|---|---:|---:|
| Soundwave Campus Fest 2027 | `soundwave-campus-fest-2027` | BEM Fakultas | 2027-01-20 18:30 | Regular / Festival / VIP Stage | 75.000 / 125.000 / 200.000 | 120 / 60 / 25 |
| Tech Integration Summit 2027 | `tech-integration-summit-2027` | HMTI Kampus | 2027-01-27 09:00 | Mahasiswa / Umum / Workshop Pass | 50.000 / 150.000 / 250.000 | 100 / 50 / 20 |
| Senja Indie & Art Fair 2027 | `senja-indie-art-fair-2027` | BEM Fakultas | 2027-02-06 15:00 | General Pass / Early Entry | 85.000 / 110.000 | 80 / 40 |
| Workshop API & QR Security 2027 | `workshop-api-qr-security-2027` | HMTI Kampus | 2027-02-14 10:00 | Peserta Kampus / Praktisi | 40.000 / 95.000 | 60 / 30 |
