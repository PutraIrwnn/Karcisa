-- Incremental migration: Multi-Organizer (Penyelenggara) support in Core service (core_* only).
-- Safe for existing VPS/local databases with live orders. Zero changes to syncpay_*, gate_*, or eai_*.

SET NAMES utf8mb4;
SET time_zone = '+07:00';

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

ALTER TABLE `core_staff_users`
  MODIFY COLUMN `role` ENUM('ADMIN','ORGANIZER','GATE') NOT NULL,
  ADD COLUMN `organizer_id` INT UNSIGNED DEFAULT NULL AFTER `role`,
  ADD KEY `idx_core_staff_organizer` (`organizer_id`),
  ADD CONSTRAINT `fk_core_staff_organizer` FOREIGN KEY (`organizer_id`) REFERENCES `core_organizers` (`id`) ON DELETE SET NULL;

ALTER TABLE `core_events`
  ADD COLUMN `organizer_id` INT UNSIGNED DEFAULT NULL AFTER `status`,
  ADD KEY `idx_core_events_organizer` (`organizer_id`),
  ADD CONSTRAINT `fk_core_events_organizer` FOREIGN KEY (`organizer_id`) REFERENCES `core_organizers` (`id`) ON DELETE SET NULL;

INSERT IGNORE INTO `core_organizers` (`id`, `slug`, `name`, `contact_email`, `phone`, `description`, `is_active`) VALUES
  (1, 'bem-fakultas', 'BEM Fakultas', 'bem@kampus.local', '081200001101', 'Badan Eksekutif Mahasiswa penyelenggara konser musik dan festival kreatif kampus.', 1),
  (2, 'hmti-kampus', 'HMTI Kampus', 'hmti@kampus.local', '081200001102', 'Himpunan Mahasiswa Teknologi Informasi penyelenggara seminar dan lokakarya teknologi.', 1);

INSERT IGNORE INTO `core_staff_users` (`username`, `full_name`, `password_hash`, `role`, `organizer_id`, `is_active`) VALUES
  ('eo_bem',  'Panitia BEM Fakultas', '$2y$10$3tIfwfHQROCqbZaZTkZM6.e7KUa3uPnjvlgdAEFlg9XZ2VeJQLJb2', 'ORGANIZER', 1, 1),
  ('eo_hmti', 'Panitia HMTI Kampus',  '$2y$10$CXHarmbruy4LfS0PnyqrhOxIxf5KtYYm296.K0WHZLg.6IaR0w6lS', 'ORGANIZER', 2, 1);

UPDATE `core_events` SET `organizer_id` = 1 WHERE `slug` IN ('soundwave-campus-fest-2027', 'senja-indie-fair-2027') AND `organizer_id` IS NULL;
UPDATE `core_events` SET `organizer_id` = 2 WHERE `slug` IN ('tech-integration-summit-2027', 'workshop-api-qr-2027') AND `organizer_id` IS NULL;
