<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Config;
use App\Database;
use App\Http\Request;
use App\Http\Response;
use App\Provisioners\ProvisionerFactory;

/** GET /server (admin) — ringkasan kondisi server untuk dashboard. */
final class ServerController
{
    public function show(Request $request): Response
    {
        $pdo = Database::connection();
        $counts = [];
        foreach (['tenants', 'domains', 'tenant_databases', 'ftp_accounts', 'dns_records'] as $table) {
            $counts[$table] = (int) $pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn();
        }

        $diskPath = ProvisionerFactory::isLive() ? (string) Config::get('TENANTS_ROOT', '/home') : dirname(__DIR__, 2);
        $load = function_exists('sys_getloadavg') ? sys_getloadavg() : false;

        return Response::json(['data' => [
            'mode' => ProvisionerFactory::mode(),
            'hostname' => gethostname() ?: null,
            'os' => PHP_OS_FAMILY,
            'php_version' => PHP_VERSION,
            'cpu_count' => self::cpuCount(),
            'load_average' => $load === false ? null : array_map(static fn (float $v): float => round($v, 2), $load),
            'memory' => self::memory(),
            'disk' => [
                'path' => $diskPath,
                'total_bytes' => @disk_total_space($diskPath) ?: null,
                'free_bytes' => @disk_free_space($diskPath) ?: null,
            ],
            'counts' => $counts,
        ]]);
    }

    private static function cpuCount(): ?int
    {
        if (is_readable('/proc/cpuinfo')) {
            return substr_count((string) file_get_contents('/proc/cpuinfo'), "\nprocessor") + 1;
        }
        $env = getenv('NUMBER_OF_PROCESSORS'); // Windows
        return $env !== false ? (int) $env : null;
    }

    /** @return array{total_bytes: int, available_bytes: int}|null */
    private static function memory(): ?array
    {
        if (!is_readable('/proc/meminfo')) {
            return null;
        }
        preg_match('/MemTotal:\s+(\d+)/', (string) file_get_contents('/proc/meminfo'), $total);
        preg_match('/MemAvailable:\s+(\d+)/', (string) file_get_contents('/proc/meminfo'), $available);
        return isset($total[1], $available[1])
            ? ['total_bytes' => (int) $total[1] * 1024, 'available_bytes' => (int) $available[1] * 1024]
            : null;
    }
}
