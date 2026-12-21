-- Template pesan chat otomatis (diedit admin). Bila baris belum ada, dipakai template bawaan di kode.
CREATE TABLE chat_templates (
    event      VARCHAR(40) NOT NULL PRIMARY KEY,
    enabled    TINYINT(1) NOT NULL DEFAULT 1,
    body       VARCHAR(1000) NOT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
