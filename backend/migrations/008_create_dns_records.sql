CREATE TABLE dns_records (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id    INT UNSIGNED NOT NULL,
    domain_id    INT UNSIGNED NULL,
    cf_record_id VARCHAR(64) NOT NULL,
    type         VARCHAR(10) NOT NULL,
    name         VARCHAR(253) NOT NULL,
    content      VARCHAR(2048) NOT NULL,
    ttl          INT UNSIGNED NOT NULL DEFAULT 1,
    proxied      TINYINT(1) NOT NULL DEFAULT 0,
    priority     SMALLINT UNSIGNED NULL,
    source       ENUM('auto', 'manual') NOT NULL DEFAULT 'manual',
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_dns_tenant (tenant_id),
    CONSTRAINT fk_dns_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE,
    CONSTRAINT fk_dns_domain FOREIGN KEY (domain_id) REFERENCES domains (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
