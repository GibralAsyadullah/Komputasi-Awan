<?php

declare(strict_types=1);

namespace App\Provisioners\DryRun;

use App\Provisioners\Contracts\TenantProvisioner;

/** Mode dryrun: tidak menyentuh sistem, hanya mengembalikan perintah yang AKAN dijalankan. */
final class DryRunTenantProvisioner implements TenantProvisioner
{
    public function __construct(private readonly DryRunState $state = new DryRunState())
    {
    }

    public function createTenant(string $slug, int $cpuPercent, int $memMb, int $diskMb): string
    {
        $this->state->set("service.$slug", 'running');
        return "[dryrun] sudo -n /usr/local/sbin/minihost-tenant-create $slug $cpuPercent $memMb $diskMb";
    }

    public function deleteTenant(string $slug): string
    {
        $this->state->set("service.$slug", null);
        return "[dryrun] sudo -n /usr/local/sbin/minihost-tenant-delete $slug --yes";
    }
}
