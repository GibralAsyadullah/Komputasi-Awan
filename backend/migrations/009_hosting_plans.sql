-- Arsitektur acuan Pak Iman (LXD + OpenLiteSpeed): batas per akun berupa PAKET hosting
-- (kuota disk, jumlah domain/database/FTP), bukan CPU/RAM per tenant.
ALTER TABLE tenants
    ADD COLUMN plan VARCHAR(20) NOT NULL DEFAULT 'starter' AFTER slug,
    ADD COLUMN max_domains INT UNSIGNED NOT NULL DEFAULT 1 AFTER disk_mb,
    ADD COLUMN max_databases INT UNSIGNED NOT NULL DEFAULT 2 AFTER max_domains,
    ADD COLUMN max_ftp INT UNSIGNED NOT NULL DEFAULT 1 AFTER max_databases,
    MODIFY COLUMN disk_mb INT UNSIGNED NOT NULL DEFAULT 1024,
    DROP COLUMN cpu_percent,
    DROP COLUMN mem_mb;
