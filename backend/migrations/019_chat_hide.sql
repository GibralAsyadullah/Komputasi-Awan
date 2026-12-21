-- "Hapus riwayat" oleh pelanggan hanya menyembunyikan pesan dari tampilannya; salinan admin tetap ada untuk catatan layanan.
ALTER TABLE chat_messages
    ADD COLUMN hidden_customer TINYINT(1) NOT NULL DEFAULT 0 AFTER notified_at;
