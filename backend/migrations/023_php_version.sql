-- Versi PHP per akun hosting (kode = nama paket lsphpNN: 7.4, 8.1, 8.3). Bawaan 8.3.
ALTER TABLE tenants ADD COLUMN php_version VARCHAR(4) NOT NULL DEFAULT '8.3' AFTER plan;
