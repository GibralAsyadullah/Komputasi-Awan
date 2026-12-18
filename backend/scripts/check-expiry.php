<?php

declare(strict_types=1);

/*
 * Jadwal harian (cron, lihat install-panel.sh): tangguhkan layanan yang lewat masa aktif + masa tenggang.
 * Pemakaian: php scripts/check-expiry.php
 * Masa tenggang (hari) diatur BILLING_GRACE_DAYS di .env (default 3).
 */

use App\Database;
use App\Config;
use App\Provisioners\ProvisionerFactory;
use App\Services\TenantService;
use App\Support\ProvisioningLogger;

require dirname(__DIR__) . '/src/bootstrap.php';

try {
    $pdo = Database::connection();
    $tenants = new TenantService($pdo, ProvisionerFactory::tenants(), new ProvisioningLogger($pdo));
    $done = $tenants->suspendExpired(Config::int('BILLING_GRACE_DAYS', 3));
    echo date('Y-m-d H:i:s') . ' — ' . ($done === [] ? 'tidak ada layanan yang ditangguhkan' : 'ditangguhkan: ' . implode(', ', $done)) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, date('Y-m-d H:i:s') . ' Gagal: ' . $e->getMessage() . "\n");
    exit(1);
}
