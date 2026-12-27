-- Migration 03: Add mandatory buyer delivery_channel preference (EMAIL | WHATSAPP) to core_orders.
-- Web storage (IN_APP_MAILBOX + /tiket-saya) remains automatic for every order.
-- Safe to run on MySQL 5.7+ and MariaDB 10.11+.

SET @col_exists := (
  SELECT COUNT(*)
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'core_orders'
    AND COLUMN_NAME = 'delivery_channel'
);

SET @ddl := IF(
  @col_exists = 0,
  "ALTER TABLE `core_orders` ADD COLUMN `delivery_channel` ENUM('EMAIL','WHATSAPP') NOT NULL DEFAULT 'EMAIL' AFTER `buyer_phone`",
  'SELECT 1'
);
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
