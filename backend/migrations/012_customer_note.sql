-- Catatan internal admin per pelanggan (tidak terlihat oleh pelanggan).
ALTER TABLE users
    ADD COLUMN admin_note VARCHAR(500) NULL AFTER phone;
