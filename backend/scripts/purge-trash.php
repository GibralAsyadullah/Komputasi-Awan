<?php

declare(strict_types=1);

/*
 * Jadwal harian (cron, lihat install-panel.sh): hapus permanen isi tempat sampah file manager
 * yang lebih tua dari TRASH_RETENTION_DAYS (default 30 hari) di semua akun.
 * Pemakaian: php scripts/purge-trash.php
 */

use App\Database;
use App\Provisioners\ProvisionerFactory;
use App\Services\FileService;

require dirname(__DIR__) . '/src/bootstrap.php';

try {
    $days = FileService::retentionDays();
    $total = 0;
    foreach (Database::connection()->query("SELECT slug FROM tenants WHERE status IN ('active', 'suspended')")->fetchAll() as $row) {
        try {
            $total += ProvisionerFactory::files((string) $row['slug'])->purgeOlderThan($days);
        } catch (Throwable) {
            // akun tanpa folder / tempat sampah belum siap: lewati
        }
    }
    echo date('Y-m-d H:i:s') . " — tempat sampah: $total item (> $days hari) dihapus permanen\n";
} catch (Throwable $e) {
    fwrite(STDERR, date('Y-m-d H:i:s') . ' Gagal: ' . $e->getMessage() . "\n");
    exit(1);
}
