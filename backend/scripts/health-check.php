<?php

declare(strict_types=1);

/*
 * Pemeriksa kesehatan (cron tiap 5 menit, lihat install-panel.sh):
 *   - 4 service stack (lshttpd, mariadb, pure-ftpd, catpanel-terminal)
 *   - database panel bisa dihubungi
 *   - pemakaian disk /home (HEALTH_DISK_PCT, bawaan 85%) dan memori (HEALTH_MEM_PCT, bawaan 92%)
 * Mengirim WhatsApp ke admin HANYA saat ada perubahan status (dan pengingat tiap HEALTH_REPEAT_HOURS, bawaan 6 jam).
 * Nonaktifkan dengan HEALTH_ALERT=0 di .env. Keluaran hanya saat ada peringatan atau galat.
 */

use App\Config;
use App\Database;
use App\Provisioners\ProvisionerFactory;
use App\Support\AdminNotifier;
use App\Support\HealthCheck;

require dirname(__DIR__) . '/src/bootstrap.php';

if (!Config::bool('HEALTH_ALERT', true)) {
    exit(0);
}

$pct = static fn (float $used, float $total): int => $total > 0 ? (int) round($used / $total * 100) : 0;
$diskLimit = Config::int('HEALTH_DISK_PCT', 85);
$memLimit = Config::int('HEALTH_MEM_PCT', 92);

$probes = [
    'layanan' => static function (): array {
        $bad = [];
        foreach (ProvisionerFactory::services()->status() as $name => $state) {
            if ($state !== 'active') {
                $bad[] = "$name=$state";
            }
        }
        return [$bad === [], $bad === [] ? 'semua service aktif' : implode(', ', $bad)];
    },
    'database' => static function (): array {
        Database::connection()->query('SELECT 1');
        return [true, 'terhubung'];
    },
    'disk' => static function () use ($pct, $diskLimit): array {
        $path = is_dir('/home') ? '/home' : '/';
        $total = (float) disk_total_space($path);
        $used = $total - (float) disk_free_space($path);
        $p = $pct($used, $total);
        return [$p < $diskLimit, "$p% terpakai (batas $diskLimit%)"];
    },
    'memori' => static function () use ($pct, $memLimit): array {
        $info = is_readable('/proc/meminfo') ? (string) file_get_contents('/proc/meminfo') : '';
        if (preg_match('/MemTotal:\s+(\d+)/', $info, $t) !== 1 || preg_match('/MemAvailable:\s+(\d+)/', $info, $a) !== 1) {
            return [true, 'tidak terbaca'];
        }
        $p = $pct((float) $t[1] - (float) $a[1], (float) $t[1]);
        return [$p < $memLimit, "$p% terpakai (batas $memLimit%)"];
    },
];

$stateFile = dirname(__DIR__) . '/storage/health-state.json';
$prev = is_file($stateFile) ? json_decode((string) file_get_contents($stateFile), true) : [];
$result = HealthCheck::evaluate((new HealthCheck($probes))->run(), is_array($prev) ? $prev : [], time(), max(1, Config::int('HEALTH_REPEAT_HOURS', 6)));

if ($result['messages'] !== []) {
    $text = implode("\n", $result['messages']);
    $sent = (new AdminNotifier())->send($text);
    echo date('Y-m-d H:i:s') . ' ' . str_replace("\n", ' | ', $text) . ($sent ? '' : ' (WhatsApp tidak terkirim/nonaktif)') . "\n";
}
file_put_contents($stateFile, json_encode($result['state'], JSON_THROW_ON_ERROR), LOCK_EX);
