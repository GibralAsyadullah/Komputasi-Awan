-- Akun internal/demo (mis. website utama dan akun contoh sidang) tidak dihitung sebagai pendapatan/langganan pelanggan.
ALTER TABLE tenants
    ADD COLUMN internal TINYINT(1) NOT NULL DEFAULT 0 AFTER status;

UPDATE tenants SET internal = 1 WHERE plan = 'utama' OR slug IN ('user1', 'user2');
