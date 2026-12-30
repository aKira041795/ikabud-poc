-- Durable, tenant-scoped Workspaces Needs Attention queue and immutable lifecycle history.
-- MySQL 5.7 safe: no CTEs, window functions, JSON_TABLE, CHECK constraints, or JSON columns.

CREATE TABLE IF NOT EXISTS kernel_workspace_attention_items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id INT UNSIGNED NOT NULL,
    module_id VARCHAR(80) NOT NULL,
    signal_key VARCHAR(100) NOT NULL,
    source_ref VARCHAR(191) NOT NULL,
    occurrence INT UNSIGNED NOT NULL DEFAULT 1,
    scope_type VARCHAR(40) NOT NULL,
    scope_ref VARCHAR(191) NOT NULL,
    scope_label VARCHAR(191) NOT NULL,
    severity VARCHAR(20) NOT NULL,
    title VARCHAR(255) NOT NULL,
    summary VARCHAR(500) NOT NULL,
    destination_key VARCHAR(100) NOT NULL,
    destination_ref VARCHAR(191) NOT NULL,
    first_seen_at DATETIME NOT NULL,
    last_seen_at DATETIME NOT NULL,
    source_as_of DATETIME NULL,
    source_state VARCHAR(20) NOT NULL DEFAULT 'open',
    acknowledged_by INT UNSIGNED NULL,
    acknowledged_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_workspace_attention_occurrence (tenant_id, module_id, signal_key, source_ref, occurrence),
    KEY idx_workspace_attention_open (tenant_id, source_state, severity, first_seen_at),
    KEY idx_workspace_attention_source (tenant_id, module_id, signal_key, source_ref)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS kernel_workspace_attention_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id INT UNSIGNED NOT NULL,
    attention_item_id BIGINT UNSIGNED NOT NULL,
    event_type ENUM('discovered','acknowledged','acknowledgement_cleared','resolved','reopened') NOT NULL,
    actor_id INT UNSIGNED NULL,
    occurred_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    metadata_json TEXT NULL,
    PRIMARY KEY (id),
    KEY idx_workspace_attention_events_item (tenant_id, attention_item_id, occurred_at, id),
    CONSTRAINT fk_workspace_attention_event_item FOREIGN KEY (attention_item_id)
        REFERENCES kernel_workspace_attention_items(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
