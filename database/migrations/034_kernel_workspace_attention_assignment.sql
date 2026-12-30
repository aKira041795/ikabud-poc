-- Assignment is kernel coordination state on the Workspaces Needs Attention queue.
-- The owning application names who may receive its work; the kernel only stores the chosen
-- (kernel_user_id, source) pair and records the change in the item's append-only history.
-- MySQL 5.7 safe: INFORMATION_SCHEMA-guarded DDL, no CTE, no window function, no JSON_TABLE.

SET @col_exists := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = 'kernel_workspace_attention_items'
       AND COLUMN_NAME = 'assigned_kernel_user_id'
);
SET @sql := IF(@col_exists = 0,
    'ALTER TABLE kernel_workspace_attention_items ADD COLUMN assigned_kernel_user_id INT UNSIGNED NULL AFTER acknowledged_at',
    'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col_exists := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = 'kernel_workspace_attention_items'
       AND COLUMN_NAME = 'assigned_kernel_user_source'
);
SET @sql := IF(@col_exists = 0,
    'ALTER TABLE kernel_workspace_attention_items ADD COLUMN assigned_kernel_user_source VARCHAR(64) NOT NULL DEFAULT '''' AFTER assigned_kernel_user_id',
    'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col_exists := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = 'kernel_workspace_attention_items'
       AND COLUMN_NAME = 'assigned_at'
);
SET @sql := IF(@col_exists = 0,
    'ALTER TABLE kernel_workspace_attention_items ADD COLUMN assigned_at DATETIME NULL AFTER assigned_kernel_user_source',
    'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @enum_has := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = 'kernel_workspace_attention_events'
       AND COLUMN_NAME = 'event_type'
       AND COLUMN_TYPE LIKE '%''assigned''%'
);
SET @sql := IF(@enum_has = 0,
    'ALTER TABLE kernel_workspace_attention_events MODIFY COLUMN event_type ENUM(''discovered'',''acknowledged'',''acknowledgement_cleared'',''assigned'',''unassigned'',''resolved'',''reopened'') NOT NULL',
    'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
