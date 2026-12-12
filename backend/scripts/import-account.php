<?php

declare(strict_types=1);

/*
 * Mendaftarkan akun hosting yang dibuat MANUAL (Tahap 1.1 Langkah 2.3, mis. sanutama, u234421)
 * ke database panel, supaya bisa dikelola dari panel.
 * Pemakaian: php scripts/import-account.php <username> [starter|bisnis|utama]
 * Catatan: install-panel.sh menjalankan ini otomatis untuk semua anggota grup hostingusers.
 */

use App\Support\Plans;
use App\Support\Validator;

require dirname(__DIR__) . '/src/bootstrap.php';

[, $slug, $planKey] = $argv + [null, null, 'bisnis'];
try {
    if ($slug === null) {
        throw new RuntimeException('pemakaian: php scripts/import-account.php <username> [paket]');
    }
    Validator::slug($slug);
    $plan = Plans::get($planKey);
    $pdo = App\Database::connection();
    $exists = $pdo->prepare('SELECT 1 FROM tenants WHERE slug = ?');
    $exists->execute([$slug]);
    if ($exists->fetchColumn() !== false) {
        echo "Akun $slug sudah terdaftar.\n";
        exit(0);
    }
    $pdo->prepare(
        "INSERT INTO tenants (name, slug, plan, disk_mb, max_domains, max_databases, max_ftp, status)
         VALUES (?, ?, ?, ?, ?, ?, ?, 'active')"
    )->execute([$slug, $slug, $planKey, $plan['disk_mb'], $plan['max_domains'], $plan['max_databases'], $plan['max_ftp']]);
    echo "Akun $slug didaftarkan dengan paket $planKey.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Gagal: ' . $e->getMessage() . "\n");
    exit(1);
}
