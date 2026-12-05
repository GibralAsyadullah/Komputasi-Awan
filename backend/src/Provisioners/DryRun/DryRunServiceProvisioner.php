<?php

declare(strict_types=1);

namespace App\Provisioners\DryRun;

use App\Provisioners\Contracts\ServiceProvisioner;

/** Mode dryrun: status service disimpan di file, angka CPU/RAM hanya contoh. */
final class DryRunServiceProvisioner implements ServiceProvisioner
{
    public function __construct(private readonly DryRunState $state = new DryRunState())
    {
    }

    public function control(string $slug, string $action): string
    {
        $this->state->set("service.$slug", $action === 'stop' ? 'stopped' : 'running');
        if ($action !== 'stop') {
            $this->state->set("since.$slug", date('Y-m-d H:i:s'));
        }
        return "[dryrun] sudo -n /usr/local/sbin/minihost-service $slug $action";
    }

    public function status(string $slug): array
    {
        $running = $this->state->get("service.$slug", 'running') === 'running';
        return [
            'unit' => "php-fpm-tenant@$slug.service",
            'state' => $running ? 'running' : 'stopped',
            'memory_bytes' => $running ? 52_428_800 : null,
            'cpu_usage_ns' => $running ? 1_500_000_000 : null,
            'since' => $running ? $this->state->get("since.$slug") : null,
        ];
    }
}
