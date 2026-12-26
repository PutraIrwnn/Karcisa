-- Incremental migration: Event curation / anti-fraud review workflow (core_events only).
-- Safe for existing VPS/local databases with live orders.

SET NAMES utf8mb4;
SET time_zone = '+07:00';

ALTER TABLE `core_events`
  MODIFY COLUMN `status` ENUM('PENDING_REVIEW','DRAFT','PUBLISHED','REJECTED','CLOSED') NOT NULL DEFAULT 'PUBLISHED',
  ADD COLUMN `permit_ref` VARCHAR(120) DEFAULT NULL AFTER `organizer_id`,
  ADD COLUMN `review_note` VARCHAR(500) DEFAULT NULL AFTER `permit_ref`,
  ADD COLUMN `reviewed_by` INT UNSIGNED DEFAULT NULL AFTER `review_note`,
  ADD COLUMN `reviewed_at` DATETIME DEFAULT NULL AFTER `reviewed_by`;

UPDATE `core_events` SET `permit_ref` = 'SK-BEM/001/I/2027', `review_note` = 'Izin aula dan proposal terverifikasi.', `reviewed_by` = 1, `reviewed_at` = NOW() WHERE `slug` = 'soundwave-campus-fest-2027' AND `permit_ref` IS NULL;
UPDATE `core_events` SET `permit_ref` = 'SK-HMTI/004/I/2027', `review_note` = 'Jadwal auditorium dan narasumber terverifikasi.', `reviewed_by` = 1, `reviewed_at` = NOW() WHERE `slug` = 'tech-integration-summit-2027' AND `permit_ref` IS NULL;
UPDATE `core_events` SET `permit_ref` = 'SK-BEM/008/II/2027', `review_note` = 'Izin plaza kampus terverifikasi.', `reviewed_by` = 1, `reviewed_at` = NOW() WHERE `slug` = 'senja-indie-fair-2027' AND `permit_ref` IS NULL;
UPDATE `core_events` SET `permit_ref` = 'SK-HMTI/011/II/2027', `review_note` = 'Izin lab RPL dan kuota kursi sesuai.', `reviewed_by` = 1, `reviewed_at` = NOW() WHERE `slug` = 'workshop-api-qr-2027' AND `permit_ref` IS NULL;
