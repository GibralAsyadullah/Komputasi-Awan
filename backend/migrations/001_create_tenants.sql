CREATE TABLE tenants (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(100) NOT NULL,
    slug        VARCHAR(32)  NOT NULL UNIQUE,
    cpu_percent SMALLINT UNSIGNED NOT NULL DEFAULT 150,
    mem_mb      INT UNSIGNED NOT NULL DEFAULT 2048,
    disk_mb     INT UNSIGNED NOT NULL DEFAULT 10240,
    status      ENUM('provisioning', 'active', 'suspended', 'failed') NOT NULL DEFAULT 'provisioning',
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
