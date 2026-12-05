<?php

declare(strict_types=1);

namespace App\Provisioners\Live;

use App\Provisioners\CommandRunner;
use App\Provisioners\Contracts\TenantProvisioner;

/** Mode live: memanggil server/sbin/minihost-tenant-* lewat sudo. */
final class LiveTenantProvisioner implements TenantProvisioner
{
    public function __construct(private readonly CommandRunner $runner = new CommandRunner())
    {
    }

    public function createTenant(string $slug, int $cpuPercent, int $memMb, int $diskMb): string
    {
        return $this->runner
            ->sudo('minihost-tenant-create', [$slug, (string) $cpuPercent, (string) $memMb, (string) $diskMb])
            ->orFail();
    }

    public function deleteTenant(string $slug): string
    {
        return $this->runner->sudo('minihost-tenant-delete', [$slug, '--yes'])->orFail();
    }
}
