-- TiketSync Portable Schema & Realistic Jan 2027 Seed
-- Engine: InnoDB | Charset: utf8mb4_unicode_ci (MySQL 5.7+ & MariaDB 10.11+ safe)
-- Note: CREATE DATABASE / USE omitted intentionally so this imports cleanly into any target DB.
-- Strict EAI Isolation: ZERO FOREIGN KEY constraints cross service prefixes (core_*, syncpay_*, gate_*, eai_*).

SET NAMES utf8mb4;
SET time_zone = '+07:00';

-- =====================================================================
-- 1. Core & Inventory Service (core_*)
-- =====================================================================

CREATE TABLE IF NOT EXISTS `core_organizers` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `slug` VARCHAR(64) NOT NULL,
  `name` VARCHAR(120) NOT NULL,
  `contact_email` VARCHAR(160) DEFAULT NULL,
  `phone` VARCHAR(32) DEFAULT NULL,
  `description` TEXT,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_core_organizers_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `core_staff_users` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `username` VARCHAR(64) NOT NULL,
  `full_name` VARCHAR(120) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `role` ENUM('ADMIN','ORGANIZER','GATE') NOT NULL,
  `organizer_id` INT UNSIGNED DEFAULT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_core_staff_username` (`username`),
  KEY `idx_core_staff_organizer` (`organizer_id`),
  CONSTRAINT `fk_core_staff_organizer` FOREIGN KEY (`organizer_id`) REFERENCES `core_organizers` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `core_events` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `slug` VARCHAR(64) NOT NULL,
  `title` VARCHAR(160) NOT NULL,
  `venue` VARCHAR(160) NOT NULL,
  `event_date` DATETIME NOT NULL,
  `description` TEXT NOT NULL,
  `banner_theme` VARCHAR(32) NOT NULL DEFAULT 'cobalt',
  `status` ENUM('PENDING_REVIEW','DRAFT','PUBLISHED','REJECTED','CLOSED') NOT NULL DEFAULT 'PUBLISHED',
  `organizer_id` INT UNSIGNED DEFAULT NULL,
  `permit_ref` VARCHAR(120) DEFAULT NULL,
  `review_note` VARCHAR(500) DEFAULT NULL,
  `reviewed_by` INT UNSIGNED DEFAULT NULL,
  `reviewed_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_core_events_slug` (`slug`),
  KEY `idx_core_events_status_date` (`status`, `event_date`),
  KEY `idx_core_events_organizer` (`organizer_id`),
  CONSTRAINT `fk_core_events_organizer` FOREIGN KEY (`organizer_id`) REFERENCES `core_organizers` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `core_ticket_tiers` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_id` INT UNSIGNED NOT NULL,
  `name` VARCHAR(80) NOT NULL,
  `price_idr` INT UNSIGNED NOT NULL DEFAULT 0,
  `total_quota` INT UNSIGNED NOT NULL DEFAULT 0,
  `held_quota` INT UNSIGNED NOT NULL DEFAULT 0,
  `sold_quota` INT UNSIGNED NOT NULL DEFAULT 0,
  `sort_order` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_core_tiers_event_sort` (`event_id`, `sort_order`),
  CONSTRAINT `fk_core_tiers_event` FOREIGN KEY (`event_id`) REFERENCES `core_events` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `core_orders` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_code` VARCHAR(64) NOT NULL,
  `access_salt` CHAR(32) NOT NULL,
  `correlation_id` VARCHAR(64) NOT NULL,
  `event_id` INT UNSIGNED NOT NULL,
  `tier_id` INT UNSIGNED NOT NULL,
  `qty` TINYINT UNSIGNED NOT NULL,
  `unit_price_idr` INT UNSIGNED NOT NULL,
  `total_amount_idr` INT UNSIGNED NOT NULL,
  `buyer_name` VARCHAR(120) NOT NULL,
  `buyer_email` VARCHAR(160) NOT NULL,
  `buyer_phone` VARCHAR(32) DEFAULT NULL,
  `delivery_channel` ENUM('EMAIL','WHATSAPP') NOT NULL DEFAULT 'EMAIL',
  `payment_charge_id` VARCHAR(64) DEFAULT NULL,
  `issued_ticket_count` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `status` ENUM('HELD','PAID_PENDING_FULFILLMENT','PAID','EXPIRED','CANCELLED','PAID_LATE_CONFLICT') NOT NULL DEFAULT 'HELD',
  `hold_expires_at` DATETIME NOT NULL,
  `paid_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_core_orders_code` (`order_code`),
  KEY `idx_core_orders_correlation` (`correlation_id`),
  KEY `idx_core_orders_status_expiry` (`status`, `hold_expires_at`),
  KEY `idx_core_orders_tier_status` (`tier_id`, `status`, `hold_expires_at`),
  KEY `idx_core_orders_event` (`event_id`),
  CONSTRAINT `fk_core_orders_event` FOREIGN KEY (`event_id`) REFERENCES `core_events` (`id`),
  CONSTRAINT `fk_core_orders_tier` FOREIGN KEY (`tier_id`) REFERENCES `core_ticket_tiers` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `core_processed_webhooks` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `idempotency_key` VARCHAR(128) NOT NULL,
  `source_service` VARCHAR(32) NOT NULL,
  `event_type` VARCHAR(48) NOT NULL,
  `charge_id` VARCHAR(64) DEFAULT NULL,
  `order_code` VARCHAR(64) DEFAULT NULL,
  `correlation_id` VARCHAR(64) DEFAULT NULL,
  `processing_result` VARCHAR(48) NOT NULL,
  `received_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_core_webhooks_idempotency` (`idempotency_key`),
  KEY `idx_core_webhooks_order` (`order_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- 2. SyncPay Gateway Service (syncpay_*)
-- =====================================================================

CREATE TABLE IF NOT EXISTS `syncpay_charges` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `charge_id` CHAR(32) NOT NULL,
  `external_order_code` VARCHAR(64) NOT NULL,
  `correlation_id` VARCHAR(64) NOT NULL,
  `amount_idr` INT UNSIGNED NOT NULL,
  `channel` ENUM('QRIS','VA_BCA','VA_MANDIRI','EWALLET') NOT NULL DEFAULT 'QRIS',
  `qris_payload` TEXT,
  `va_number` VARCHAR(64) DEFAULT NULL,
  `callback_url` VARCHAR(255) NOT NULL,
  `return_url` VARCHAR(255) NOT NULL,
  `status` ENUM('PENDING','PAID','EXPIRED','FAILED') NOT NULL DEFAULT 'PENDING',
  `expires_at` DATETIME NOT NULL,
  `paid_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_syncpay_charge_id` (`charge_id`),
  UNIQUE KEY `uq_syncpay_external_order` (`external_order_code`),
  KEY `idx_syncpay_correlation` (`correlation_id`),
  KEY `idx_syncpay_status_expires` (`status`, `expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `syncpay_webhook_deliveries` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `charge_id` CHAR(32) NOT NULL,
  `event_type` ENUM('PAYMENT_PAID','PAYMENT_EXPIRED','PAYMENT_FAILED') NOT NULL,
  `idempotency_key` VARCHAR(128) NOT NULL,
  `target_url` VARCHAR(255) NOT NULL,
  `http_status` SMALLINT UNSIGNED DEFAULT NULL,
  `signature_sent` VARCHAR(128) NOT NULL,
  `is_tampered_test` TINYINT(1) NOT NULL DEFAULT 0,
  `attempt_number` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `response_snippet` TEXT,
  `latency_ms` INT UNSIGNED NOT NULL DEFAULT 0,
  `sent_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_syncpay_deliveries_charge` (`charge_id`),
  KEY `idx_syncpay_deliveries_idemp` (`idempotency_key`),
  CONSTRAINT `fk_syncpay_deliveries_charge` FOREIGN KEY (`charge_id`) REFERENCES `syncpay_charges` (`charge_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- 3. Gate, Ticket & Notification Hub (gate_*)
-- =====================================================================

CREATE TABLE IF NOT EXISTS `gate_tickets` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `ticket_public_id` CHAR(32) NOT NULL,
  `order_code` VARCHAR(64) NOT NULL,
  `ticket_index` TINYINT UNSIGNED NOT NULL,
  `event_ref` VARCHAR(64) NOT NULL,
  `event_title_snapshot` VARCHAR(160) NOT NULL,
  `tier_name_snapshot` VARCHAR(80) NOT NULL,
  `holder_name` VARCHAR(120) NOT NULL,
  `holder_email` VARCHAR(160) NOT NULL,
  `holder_phone` VARCHAR(32) DEFAULT NULL,
  `correlation_id` VARCHAR(64) NOT NULL,
  `status` ENUM('ISSUED','CHECKED_IN','VOIDED') NOT NULL DEFAULT 'ISSUED',
  `checked_in_at` DATETIME DEFAULT NULL,
  `checked_in_by_staff_id` INT UNSIGNED DEFAULT NULL,
  `issued_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_gate_ticket_public_id` (`ticket_public_id`),
  UNIQUE KEY `uq_gate_order_ticket_index` (`order_code`, `ticket_index`),
  KEY `idx_gate_tickets_event_ref` (`event_ref`),
  KEY `idx_gate_tickets_correlation` (`correlation_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `gate_outbox_messages` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_code` VARCHAR(64) NOT NULL,
  `channel` ENUM('IN_APP_MAILBOX','SMTP_EMAIL','WA_WEBHOOK') NOT NULL,
  `correlation_id` VARCHAR(64) NOT NULL,
  `recipient` VARCHAR(160) NOT NULL,
  `subject` VARCHAR(200) NOT NULL,
  `payload_json` LONGTEXT NOT NULL,
  `status` ENUM('PENDING','SENT','RETRYING','FAILED') NOT NULL DEFAULT 'PENDING',
  `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `max_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 3,
  `locked_until` DATETIME DEFAULT NULL,
  `claim_token` CHAR(32) DEFAULT NULL,
  `next_retry_at` DATETIME DEFAULT NULL,
  `last_error` TEXT,
  `sent_at` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_gate_outbox_order_channel` (`order_code`, `channel`),
  KEY `idx_gate_outbox_correlation` (`correlation_id`),
  KEY `idx_gate_outbox_retry` (`status`, `next_retry_at`, `locked_until`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `gate_scan_audits` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `ticket_public_id` CHAR(32) DEFAULT NULL,
  `event_ref_selected` VARCHAR(64) NOT NULL,
  `event_ref_actual` VARCHAR(64) DEFAULT NULL,
  `verdict` ENUM('VALID','DUPLICATE','INVALID_SIGNATURE','WRONG_EVENT','NOT_FOUND','VOIDED') NOT NULL,
  `staff_id` INT UNSIGNED DEFAULT NULL,
  `correlation_id` VARCHAR(64) DEFAULT NULL,
  `message` VARCHAR(255) NOT NULL,
  `scanned_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_gate_audits_scanned_at` (`scanned_at`),
  KEY `idx_gate_audits_ticket` (`ticket_public_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- 4. Observability Layer — Append-only EAI Wire Log (eai_*)
-- =====================================================================

CREATE TABLE IF NOT EXISTS `eai_wire_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `correlation_id` VARCHAR(64) NOT NULL,
  `source_service` ENUM('CORE','SYNCPAY','GATE','OUTBOX','CLIENT') NOT NULL,
  `target_service` VARCHAR(32) NOT NULL,
  `protocol` ENUM('REST','WEBHOOK','OUTBOX','SCAN') NOT NULL,
  `http_method` VARCHAR(10) NOT NULL,
  `endpoint` VARCHAR(255) NOT NULL,
  `http_status` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `hmac_status` ENUM('VALID','INVALID','NA') NOT NULL DEFAULT 'NA',
  `idempotency_status` ENUM('NEW','DUPLICATE','NA') NOT NULL DEFAULT 'NA',
  `latency_ms` INT UNSIGNED NOT NULL DEFAULT 0,
  `payload_summary_json` LONGTEXT,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_eai_wire_correlation` (`correlation_id`),
  KEY `idx_eai_wire_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- Seed Data (Jan 2027 Expo Demo)
-- Demo logins (documented in README.md):
--   admin   / AdminExpo2027! (ADMIN, akses platform)
--   gate    / GateExpo2027!  (GATE, akses semua pintu)
--   eo_bem  / EoBem2027!     (ORGANIZER, BEM Fakultas)
--   eo_hmti / EoHmti2027!    (ORGANIZER, HMTI Kampus)
-- =====================================================================

INSERT INTO `core_organizers` (`id`, `slug`, `name`, `contact_email`, `phone`, `description`, `is_active`) VALUES
  (1, 'bem-fakultas', 'BEM Fakultas', 'bem@kampus.local', '081200001101', 'Badan Eksekutif Mahasiswa penyelenggara konser musik dan festival kreatif kampus.', 1),
  (2, 'hmti-kampus', 'HMTI Kampus', 'hmti@kampus.local', '081200001102', 'Himpunan Mahasiswa Teknologi Informasi penyelenggara seminar dan lokakarya teknologi.', 1);

INSERT INTO `core_staff_users` (`id`, `username`, `full_name`, `password_hash`, `role`, `organizer_id`, `is_active`) VALUES
  (1, 'admin',   'Administrator TiketSync', '$2y$10$G/M/f1IPA/cUsZo6vOPpY.sv9J2XebLqlOYrWPCjob1e11/TibUri', 'ADMIN',     NULL, 1),
  (2, 'gate',    'Petugas Gate Expo',       '$2y$10$horcqDzR8Gp/J6yLezP6I.4prC9EtgRm3Ljcyl0EfLhFhwmKF3VCC', 'GATE',      NULL, 1),
  (3, 'eo_bem',  'Panitia BEM Fakultas',    '$2y$10$3tIfwfHQROCqbZaZTkZM6.e7KUa3uPnjvlgdAEFlg9XZ2VeJQLJb2', 'ORGANIZER', 1,    1),
  (4, 'eo_hmti', 'Panitia HMTI Kampus',     '$2y$10$CXHarmbruy4LfS0PnyqrhOxIxf5KtYYm296.K0WHZLg.6IaR0w6lS', 'ORGANIZER', 2,    1);

INSERT INTO `core_events` (`id`, `slug`, `title`, `venue`, `event_date`, `description`, `banner_theme`, `status`, `organizer_id`, `permit_ref`, `review_note`, `reviewed_by`, `reviewed_at`) VALUES
  (1, 'soundwave-campus-fest-2027', 'Soundwave Campus Fest 2027', 'Aula Utama Kampus', '2027-01-20 18:30:00',
   'Konser musik tahunan lintas fakultas dengan tata suara panggung penuh, penampil utama mahasiswa, dan check-in QR bertanda tangan tunggal.',
   'cobalt', 'PUBLISHED', 1, 'SK-BEM/001/I/2027', 'Izin aula dan proposal terverifikasi.', 1, '2026-12-26 10:00:00'),
  (2, 'tech-integration-summit-2027', 'Tech Integration Summit 2027', 'Auditorium Gedung B', '2027-01-27 09:00:00',
   'Seminar dan lokakarya arsitektur sistem terdistribusi, webhook idempoten, dan keamanan API modern bersama praktisi industri.',
   'slate', 'PUBLISHED', 2, 'SK-HMTI/004/I/2027', 'Jadwal auditorium dan narasumber terverifikasi.', 1, '2026-12-26 10:00:00'),
  (3, 'senja-indie-fair-2027', 'Senja Indie & Art Fair 2027', 'Plaza Tengah Kampus', '2027-02-05 17:00:00',
   'Pasar kreatif mahasiswa, pameran karya visual, dan panggung musik akustik malam hari dengan sistem tiket terintegrasi.',
   'amber', 'PUBLISHED', 1, 'SK-BEM/008/II/2027', 'Izin plaza kampus terverifikasi.', 1, '2026-12-26 10:00:00'),
  (4, 'workshop-api-qr-2027', 'Workshop API & QR Security 2027', 'Lab Rekayasa Perangkat Lunak Lt. 3', '2027-02-12 13:00:00',
   'Sesi praktik membangun endpoint webhook idempoten, tanda tangan HMAC-SHA256, dan penerbitan e-tiket QR bebas duplikasi.',
   'emerald', 'PUBLISHED', 2, 'SK-HMTI/011/II/2027', 'Izin lab RPL dan kuota kursi sesuai.', 1, '2026-12-26 10:00:00');

INSERT INTO `core_ticket_tiers` (`id`, `event_id`, `name`, `price_idr`, `total_quota`, `held_quota`, `sold_quota`, `sort_order`) VALUES
  (1, 1, 'Regular',             75000,  120, 0, 0, 1),
  (2, 1, 'Festival',            125000,  60, 0, 0, 2),
  (3, 1, 'VIP Stage',           200000,  25, 0, 0, 3),
  (4, 2, 'Mahasiswa',           50000,  100, 0, 0, 1),
  (5, 2, 'Umum',                150000,  50, 0, 0, 2),
  (6, 2, 'Workshop Pass',       250000,  20, 0, 0, 3),
  (7, 3, 'Tiket Masuk',         35000,  150, 0, 0, 1),
  (8, 3, 'Bundling Karya',      85000,   40, 0, 0, 2),
  (9, 4, 'Peserta Mahasiswa',   40000,   45, 0, 0, 1),
  (10, 4, 'Umum + Sertifikat',  95000,   25, 0, 0, 2);
