-- Masuk/daftar dengan Google (OAuth 2.0 authorization code + PKCE).
ALTER TABLE users
    ADD COLUMN google_sub VARCHAR(40) NULL AFTER email,
    ADD COLUMN password_set TINYINT(1) NOT NULL DEFAULT 1 AFTER password_hash,
    ADD UNIQUE KEY uq_users_google_sub (google_sub);

-- Status alur OAuth (state + PKCE, berlaku 10 menit) dan kode masuk sekali pakai (berlaku 2 menit).
CREATE TABLE oauth_flows (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    kind       ENUM('state', 'code') NOT NULL,
    token_hash CHAR(64) NOT NULL,
    verifier   VARCHAR(128) NULL,
    nonce      VARCHAR(64) NULL,
    mode       ENUM('login', 'link') NULL,
    user_id    INT UNSIGNED NULL,
    expires_at TIMESTAMP NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_oauth_token (kind, token_hash),
    KEY idx_oauth_expires (expires_at),
    CONSTRAINT fk_oauth_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
