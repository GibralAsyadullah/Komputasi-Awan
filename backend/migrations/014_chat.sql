-- Chat dukungan antara pelanggan dan admin (satu percakapan per pelanggan).
CREATE TABLE chat_messages (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    customer_id INT UNSIGNED NOT NULL,                 -- pemilik percakapan (user role customer)
    sender_id   INT UNSIGNED NOT NULL,
    sender_role ENUM('admin', 'customer') NOT NULL,
    body        VARCHAR(1000) NOT NULL,
    read_at     TIMESTAMP NULL,
    created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_chat_conv (customer_id, id),
    KEY idx_chat_unread (customer_id, sender_role, read_at),
    KEY idx_chat_sender (sender_id, created_at),
    CONSTRAINT fk_chat_customer FOREIGN KEY (customer_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
