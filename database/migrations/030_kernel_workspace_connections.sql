-- DISPOSABLE kernel pointer only: the module owns the authoritative grant; a stale or forged row must never grant access.
CREATE TABLE IF NOT EXISTS kernel_workspace_connections (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    module_id VARCHAR(100) NOT NULL,
    kernel_user_id BIGINT UNSIGNED NOT NULL,
    connection_id VARCHAR(64) NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'active',
    linked_at DATETIME NULL,
    last_verified_at DATETIME NULL,
    revoked_at DATETIME NULL,
    updated_by_source VARCHAR(64) NOT NULL DEFAULT '',
    updated_by_username VARCHAR(190) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_kernel_workspace_connections_user_module (kernel_user_id, module_id),
    KEY idx_kernel_workspace_connections_module (module_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
