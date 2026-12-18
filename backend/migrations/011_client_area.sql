-- Area Klien: pelanggan mendaftar sendiri, memiliki banyak layanan hosting, dan membayar tagihan.
ALTER TABLE users
    ADD COLUMN full_name  VARCHAR(100) NULL AFTER username,
    ADD COLUMN phone      VARCHAR(20)  NULL AFTER email,
    ADD COLUMN created_ip VARCHAR(45)  NULL;

ALTER TABLE tenants
    ADD COLUMN owner_id   INT UNSIGNED NULL AFTER slug,
    ADD COLUMN expires_at DATE NULL AFTER status,
    ADD KEY idx_tenants_owner (owner_id),
    ADD CONSTRAINT fk_tenants_owner FOREIGN KEY (owner_id) REFERENCES users (id) ON DELETE SET NULL;

-- Akun pelanggan lama (1 login = 1 akun hosting) ditautkan sebagai pemilik.
UPDATE tenants t JOIN users u ON u.tenant_id = t.id
   SET t.owner_id = u.id
 WHERE u.role = 'customer' AND t.owner_id IS NULL;

ALTER TABLE orders
    ADD COLUMN user_id       INT UNSIGNED NULL AFTER id,
    ADD COLUMN period_months TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER plan,
    MODIFY COLUMN status ENUM('pending', 'approved', 'rejected', 'cancelled') NOT NULL DEFAULT 'pending',
    ADD CONSTRAINT fk_orders_customer FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL;

CREATE TABLE invoices (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    number         VARCHAR(30)  NULL UNIQUE,
    user_id        INT UNSIGNED NOT NULL,
    order_id       INT UNSIGNED NULL,
    tenant_id      INT UNSIGNED NULL,
    kind           ENUM('new', 'renewal') NOT NULL,
    description    VARCHAR(200) NOT NULL,
    plan           VARCHAR(20)  NOT NULL,
    period_months  TINYINT UNSIGNED NOT NULL,
    amount         INT UNSIGNED NOT NULL,
    status         ENUM('unpaid', 'verifying', 'paid', 'cancelled') NOT NULL DEFAULT 'unpaid',
    due_date       DATE NOT NULL,
    payer_name     VARCHAR(100) NULL,
    payment_method VARCHAR(50)  NULL,
    payment_note   VARCHAR(300) NULL,
    proof_file     VARCHAR(80)  NULL,
    admin_note     VARCHAR(300) NULL,
    paid_at        DATETIME NULL,
    handled_by     INT UNSIGNED NULL,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_invoices_user (user_id),
    KEY idx_invoices_status (status),
    CONSTRAINT fk_invoices_user   FOREIGN KEY (user_id)    REFERENCES users (id)   ON DELETE CASCADE,
    CONSTRAINT fk_invoices_order  FOREIGN KEY (order_id)   REFERENCES orders (id)  ON DELETE SET NULL,
    CONSTRAINT fk_invoices_tenant FOREIGN KEY (tenant_id)  REFERENCES tenants (id) ON DELETE SET NULL,
    CONSTRAINT fk_invoices_admin  FOREIGN KEY (handled_by) REFERENCES users (id)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pembatas percobaan login gagal (anti tebak password).
CREATE TABLE login_attempts (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ip         VARCHAR(45) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_login_attempts (ip, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
