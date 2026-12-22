-- Topping tambahan: domain dan disk (per 1 GB). Batas total = batas paket + topping × langkah.
ALTER TABLE tenants
    ADD COLUMN addon_domains SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER addon_databases,
    ADD COLUMN addon_disk_gb SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER addon_domains;
