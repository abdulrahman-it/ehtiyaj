-- Idempotent migration: add last_login_at and last_activity_at to `users`
-- Compatible with MySQL 5.7/8.0+ and MariaDB 10.x/11.x.
-- IMPORTANT: Take a database backup before running this migration manually.
-- Does NOT modify existing rows or backfill synthetic timestamps.

-- 1) Add `last_login_at` if it does not exist
SET @col_login_exists := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'users'
      AND COLUMN_NAME = 'last_login_at'
);
SET @sql_add_login := IF(
    @col_login_exists = 0,
    'ALTER TABLE `users` ADD COLUMN `last_login_at` DATETIME NULL DEFAULT NULL AFTER `deactivated_at`',
    'SELECT ''Column last_login_at already exists'' AS info'
);
PREPARE stmt_add_login FROM @sql_add_login;
EXECUTE stmt_add_login;
DEALLOCATE PREPARE stmt_add_login;

-- 2) Add `last_activity_at` if it does not exist
SET @col_activity_exists := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'users'
      AND COLUMN_NAME = 'last_activity_at'
);
SET @sql_add_activity := IF(
    @col_activity_exists = 0,
    'ALTER TABLE `users` ADD COLUMN `last_activity_at` DATETIME NULL DEFAULT NULL AFTER `last_login_at`',
    'SELECT ''Column last_activity_at already exists'' AS info'
);
PREPARE stmt_add_activity FROM @sql_add_activity;
EXECUTE stmt_add_activity;
DEALLOCATE PREPARE stmt_add_activity;

-- 3) Add composite index `(role, status, last_activity_at)` if it does not exist
SET @idx_activity_exists := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'users'
      AND INDEX_NAME = 'idx_users_role_status_activity'
);
SET @sql_add_idx := IF(
    @idx_activity_exists = 0,
    'ALTER TABLE `users` ADD INDEX `idx_users_role_status_activity` (`role`, `status`, `last_activity_at`)',
    'SELECT ''Index idx_users_role_status_activity already exists'' AS info'
);
PREPARE stmt_add_idx FROM @sql_add_idx;
EXECUTE stmt_add_idx;
DEALLOCATE PREPARE stmt_add_idx;
