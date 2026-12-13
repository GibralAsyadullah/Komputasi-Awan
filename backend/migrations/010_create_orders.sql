-- Pemesanan hosting dari Web Official (form publik). Admin menyetujui → akun hosting +
-- login CatPanel (role customer) dibuat otomatis, mirip alur pemesanan Hostinger tanpa pembayaran online.
CREATE TABLE orders (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(100) NOT NULL,
    email       VARCHAR(190) NOT NULL,
    phone       VARCHAR(20)  NOT NULL,
    plan        VARCHAR(20)  NOT NULL,
    slug        VARCHAR(21)  NOT NULL,
    note        VARCHAR(500) NULL,
    status      ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
    tenant_id   INT UNSIGNED NULL,
    handled_by  INT UNSIGNED NULL,
    ip          VARCHAR(45)  NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    handled_at  DATETIME NULL,
    KEY idx_orders_status (status),
    KEY idx_orders_ip (ip, created_at),
    CONSTRAINT fk_orders_tenant FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE SET NULL,
    CONSTRAINT fk_orders_user FOREIGN KEY (handled_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
