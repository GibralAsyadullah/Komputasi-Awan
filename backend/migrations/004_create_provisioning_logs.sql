CREATE TABLE provisioning_logs (
    id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id    INT UNSIGNED NULL,
    tenant_id  INT UNSIGNED NULL,
    action     VARCHAR(50)  NOT NULL,
    target     VARCHAR(255) NOT NULL,
    status     ENUM('pending', 'success', 'failed') NOT NULL DEFAULT 'pending',
    message    TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL,
    INDEX idx_logs_tenant (tenant_id, id),
    INDEX idx_logs_action (action),
    INDEX idx_logs_status (status),
    CONSTRAINT fk_logs_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_logs_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
