<?php

declare(strict_types=1);

namespace App\Provisioners\Live;

use App\Provisioners\CommandRunner;
use App\Provisioners\Contracts\ServiceProvisioner;

/** Mode live: memanggil server/sbin/minihost-service lewat sudo. */
final class LiveServiceProvisioner implements ServiceProvisioner
{
    public function __construct(private readonly CommandRunner $runner = new CommandRunner())
    {
    }

    public function control(string $slug, string $action): string
    {
        return $this->runner->sudo('minihost-service', [$slug, $action])->orFail();
    }

    public function status(string $slug): array
    {
        // Keluaran skrip berupa baris key=value (lihat server/sbin/minihost-service).
        $values = [];
        foreach (explode("\n", $this->runner->sudo('minihost-service', [$slug, 'status'])->orFail()) as $line) {
            if (str_contains($line, '=')) {
                [$key, $value] = explode('=', trim($line), 2);
                $values[$key] = $value;
            }
        }
        $number = static fn (?string $v): ?int => $v !== null && ctype_digit($v) ? (int) $v : null;

        return [
            'unit' => $values['unit'] ?? "php-fpm-tenant@$slug.service",
            'state' => ($values['active'] ?? '') === 'active' ? 'running' : 'stopped',
            'memory_bytes' => $number($values['MemoryCurrent'] ?? null),
            'cpu_usage_ns' => $number($values['CPUUsageNSec'] ?? null),
            'since' => ($values['ActiveEnterTimestamp'] ?? '') !== '' ? $values['ActiveEnterTimestamp'] : null,
        ];
    }
}
