-- Penanda pesan chat yang sudah memicu notifikasi WhatsApp (untuk jeda antar notifikasi).
ALTER TABLE chat_messages
    ADD COLUMN notified_at TIMESTAMP NULL AFTER read_at;
