-- Upgrade paket oleh pelanggan (jenis tagihan baru) dan fitur admin "masuk sebagai pelanggan".
ALTER TABLE invoices
    MODIFY COLUMN kind ENUM('new', 'renewal', 'upgrade') NOT NULL;

ALTER TABLE api_tokens
    ADD COLUMN impersonated_by INT UNSIGNED NULL;

-- Permintaan "lupa password" dari pelanggan; admin menghubungi pelanggan lewat WhatsApp lalu mereset password.
CREATE TABLE password_resets (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id    INT UNSIGNED NULL,
    ip         VARCHAR(45) NULL,
    status     ENUM('pending', 'done') NOT NULL DEFAULT 'pending',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    handled_at TIMESTAMP NULL,
    KEY idx_resets_status (status),
    KEY idx_resets_ip (ip, created_at),
    CONSTRAINT fk_resets_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
