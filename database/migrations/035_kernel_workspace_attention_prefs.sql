-- Personal watch-list overrides for the Workspaces Needs Attention signal catalogue.
-- One row per (tenant, actor, module, signal). Absent row = inherit the module's declared default.
-- Store overrides only; never used to resolve or dismiss a durable concern.
-- MySQL 5.7 safe: no CTEs, window functions, JSON_TABLE or CHECK constraints.

CREATE TABLE IF NOT EXISTS kernel_workspace_attention_prefs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id INT UNSIGNED NOT NULL,
    kernel_user_id BIGINT UNSIGNED NOT NULL,
    kernel_user_source VARCHAR(64) NOT NULL DEFAULT '',
    module_id VARCHAR(80) NOT NULL,
    signal_key VARCHAR(100) NOT NULL,
    is_watched TINYINT(1) NOT NULL DEFAULT 1,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_workspace_attention_pref (tenant_id, kernel_user_id, kernel_user_source, module_id, signal_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
