-- Per-provider synchronization health for the Workspaces Needs Attention queue.
-- One row per (tenant, module) records the latest collection attempt and the latest success,
-- so a provider that fails keeps its known concerns and is named as outdated on the queue.
-- MySQL 5.7 safe: no CTEs, window functions, JSON_TABLE or CHECK constraints.

CREATE TABLE IF NOT EXISTS kernel_workspace_attention_sources (
    tenant_id INT UNSIGNED NOT NULL,
    module_id VARCHAR(80) NOT NULL,
    last_attempt_at DATETIME NULL,
    last_success_at DATETIME NULL,
    last_status VARCHAR(20) NULL,
    last_error VARCHAR(255) NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (tenant_id, module_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
