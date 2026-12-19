<?php

declare(strict_types=1);

/*
 * Jadwal harian (cron, lihat install-panel.sh):
 *   1. buat tagihan perpanjangan bulanan otomatis untuk layanan yang hampir berakhir
 *      (BILLING_AUTO_INVOICE=1, BILLING_REMIND_DAYS hari sebelumnya, default 7);
 *   2. tangguhkan layanan yang lewat masa aktif + masa tenggang (BILLING_GRACE_DAYS, default 3).
 * Pemakaian: php scripts/check-expiry.php
 */

use App\Database;
use App\Config;
use App\Provisioners\ProvisionerFactory;
use App\Services\BillingService;
use App\Services\TenantService;
use App\Support\ProvisioningLogger;

require dirname(__DIR__) . '/src/bootstrap.php';

try {
    $pdo = Database::connection();
    $tenants = new TenantService($pdo, ProvisionerFactory::tenants(), new ProvisioningLogger($pdo));
    $logger = new ProvisioningLogger($pdo);
    if (Config::bool('BILLING_AUTO_INVOICE', true)) {
        $made = (new BillingService($pdo, $tenants, $logger))->generateRenewalInvoices(max(1, Config::int('BILLING_REMIND_DAYS', 7)));
        echo date('Y-m-d H:i:s') . ' — ' . ($made === [] ? 'tidak ada tagihan baru' : 'tagihan perpanjangan dibuat: ' . implode(', ', $made)) . "\n";
    }
    $done = $tenants->suspendExpired(Config::int('BILLING_GRACE_DAYS', 3));
    echo date('Y-m-d H:i:s') . ' — ' . ($done === [] ? 'tidak ada layanan yang ditangguhkan' : 'ditangguhkan: ' . implode(', ', $done)) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, date('Y-m-d H:i:s') . ' Gagal: ' . $e->getMessage() . "\n");
    exit(1);
}
