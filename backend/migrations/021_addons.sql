-- Topping (add-on) berbayar: database tambahan per layanan. Batas total = batas paket + topping.
ALTER TABLE tenants
    ADD COLUMN addon_databases SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER max_ftp;

ALTER TABLE invoices
    MODIFY COLUMN kind ENUM('new', 'renewal', 'upgrade', 'addon') NOT NULL,
    ADD COLUMN addon_kind VARCHAR(20) NULL AFTER period_months,
    ADD COLUMN addon_qty SMALLINT UNSIGNED NULL AFTER addon_kind;
