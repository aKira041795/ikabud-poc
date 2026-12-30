-- Kernel-owned launcher-wide presentation settings; absent row = default; never access control.
CREATE TABLE IF NOT EXISTS kernel_workspace_settings (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    setting_key VARCHAR(80) NOT NULL,
    setting_value TEXT NULL,
    updated_by_source VARCHAR(64) NOT NULL DEFAULT '',
    updated_by_username VARCHAR(190) NOT NULL DEFAULT '',
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_kernel_workspace_settings_key (setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
