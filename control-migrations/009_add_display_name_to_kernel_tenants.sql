-- Control plane migration: add the optional tenant display name.
-- This migration runs against the CONTROL DB.

SET @display_name_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'kernel_tenants'
      AND COLUMN_NAME = 'display_name'
);
SET @display_name_sql := IF(
    @display_name_exists = 0,
    'ALTER TABLE `kernel_tenants` ADD COLUMN `display_name` VARCHAR(120) DEFAULT NULL',
    'SELECT 1'
);
PREPARE display_name_stmt FROM @display_name_sql;
EXECUTE display_name_stmt;
DEALLOCATE PREPARE display_name_stmt;
