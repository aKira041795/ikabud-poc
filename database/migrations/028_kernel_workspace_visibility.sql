-- Kernel Workspaces visibility (tenant DB): per-account overrides for the /workspaces launcher.
--
-- Absent row   = the application is visible (every tenant-connected application shows by default).
-- is_visible 0 = the application's tile is hidden for that account.
-- is_visible 1 = explicit re-grant, so a later default change cannot silently change this account.
--
-- Account identity is (user_source, user_username): user_source is the module that issued the
-- session (daily-ledger, wms, attendance-wage, kernel) and user_username is the account's login
-- name as carried by that session's token. The kernel never reads a module's user tables.
--
-- Hiding a tile is NOT access control: each module keeps its own authentication and
-- authorization. "Hiding an app does not remove the person's account in that app."
CREATE TABLE IF NOT EXISTS kernel_workspace_visibility (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_source VARCHAR(64) NOT NULL,
    user_username VARCHAR(190) NOT NULL,
    module_id VARCHAR(100) NOT NULL,
    is_visible TINYINT(1) NOT NULL DEFAULT 1,
    updated_by_source VARCHAR(64) NOT NULL DEFAULT '',
    updated_by_username VARCHAR(190) NOT NULL DEFAULT '',
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_kernel_workspace_visibility_account_module (user_source, user_username, module_id),
    KEY idx_kernel_workspace_visibility_module (module_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
