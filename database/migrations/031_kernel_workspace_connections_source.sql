-- The pointer is keyed by the ACCOUNT that signed into Workspaces, not by a number alone.
--
-- `kernel_user_id` is the id from whichever table authenticated the Workspaces session: for a
-- Daily Ledger-sourced login it is dl_users.id, for a WMS-sourced one wms_users.id. Measured
-- 2026-12-28 on tenant 207: the owner's pointer carried kernel_user_id = 20, which is
-- dl_users.id 20 (shiela_baina) while the kernel `users` table holds ids 1 and 9. Two different
-- people from two different module tables can share that number, and the old unique key
-- (kernel_user_id, module_id) then let one overwrite the other's pointer through the
-- ON DUPLICATE KEY UPDATE in kernelWorkspaceConnectionRecord().
--
-- Add the source to the row, backfill it from the module's own grant (which has always stored
-- kernel_user_source), and re-key on (kernel_user_id, kernel_user_source, module_id).
-- MySQL 5.7 safe: INFORMATION_SCHEMA-guarded DDL, no CTE, no window function.

SET @col_exists := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = 'kernel_workspace_connections'
       AND COLUMN_NAME = 'kernel_user_source'
);
SET @sql := IF(@col_exists = 0,
    'ALTER TABLE kernel_workspace_connections ADD COLUMN kernel_user_source VARCHAR(64) NOT NULL DEFAULT '''' AFTER kernel_user_id',
    'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Backfill per module from the authoritative grant side.
SET @t_exists := (
    SELECT COUNT(*) FROM information_schema.TABLES
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dl_workspace_connections'
);
SET @sql := IF(@t_exists > 0,
    'UPDATE kernel_workspace_connections k INNER JOIN dl_workspace_connections d ON d.connection_id = k.connection_id SET k.kernel_user_source = d.kernel_user_source WHERE k.module_id = ''daily-ledger'' AND k.kernel_user_source = '''' AND d.kernel_user_source <> ''''',
    'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @t_exists := (
    SELECT COUNT(*) FROM information_schema.TABLES
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wms_workspace_connections'
);
SET @sql := IF(@t_exists > 0,
    'UPDATE kernel_workspace_connections k INNER JOIN wms_workspace_connections d ON d.connection_id = k.connection_id SET k.kernel_user_source = d.kernel_user_source WHERE k.module_id = ''wms'' AND k.kernel_user_source = '''' AND d.kernel_user_source <> ''''',
    'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @t_exists := (
    SELECT COUNT(*) FROM information_schema.TABLES
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance_wage_workspace_connections'
);
SET @sql := IF(@t_exists > 0,
    'UPDATE kernel_workspace_connections k INNER JOIN attendance_wage_workspace_connections d ON d.connection_id = k.connection_id SET k.kernel_user_source = d.kernel_user_source WHERE k.module_id = ''attendance-wage'' AND k.kernel_user_source = '''' AND d.kernel_user_source <> ''''',
    'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Re-key: drop the old unique first (it is stricter, so no row can violate the new one), then add
-- the source-aware key.
SET @old_key := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = 'kernel_workspace_connections'
       AND INDEX_NAME = 'uq_kernel_workspace_connections_user_module'
);
SET @sql := IF(@old_key > 0,
    'ALTER TABLE kernel_workspace_connections DROP INDEX uq_kernel_workspace_connections_user_module',
    'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @new_key := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = 'kernel_workspace_connections'
       AND INDEX_NAME = 'uq_kernel_workspace_connections_actor_module'
);
SET @sql := IF(@new_key = 0,
    'ALTER TABLE kernel_workspace_connections ADD UNIQUE KEY uq_kernel_workspace_connections_actor_module (kernel_user_id, kernel_user_source, module_id)',
    'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
