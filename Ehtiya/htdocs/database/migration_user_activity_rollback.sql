-- Idempotent rollback for migration_user_activity.sql
-- Drops the activity index and columns safely if they exist.

SET @idx_activity_exists := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'users'
      AND INDEX_NAME = 'idx_users_role_status_activity'
);
SET @sql_drop_idx := IF(
    @idx_activity_exists > 0,
    'ALTER TABLE `users` DROP INDEX `idx_users_role_status_activity`',
    'SELECT ''Index idx_users_role_status_activity does not exist'' AS info'
);
PREPARE stmt_drop_idx FROM @sql_drop_idx;
EXECUTE stmt_drop_idx;
DEALLOCATE PREPARE stmt_drop_idx;

SET @col_activity_exists := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'users'
      AND COLUMN_NAME = 'last_activity_at'
);
SET @sql_drop_activity := IF(
    @col_activity_exists > 0,
    'ALTER TABLE `users` DROP COLUMN `last_activity_at`',
    'SELECT ''Column last_activity_at does not exist'' AS info'
);
PREPARE stmt_drop_activity FROM @sql_drop_activity;
EXECUTE stmt_drop_activity;
DEALLOCATE PREPARE stmt_drop_activity;

SET @col_login_exists := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'users'
      AND COLUMN_NAME = 'last_login_at'
);
SET @sql_drop_login := IF(
    @col_login_exists > 0,
    'ALTER TABLE `users` DROP COLUMN `last_login_at`',
    'SELECT ''Column last_login_at does not exist'' AS info'
);
PREPARE stmt_drop_login FROM @sql_drop_login;
EXECUTE stmt_drop_login;
DEALLOCATE PREPARE stmt_drop_login;
