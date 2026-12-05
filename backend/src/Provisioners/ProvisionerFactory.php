<?php

declare(strict_types=1);

namespace App\Provisioners;

use App\Config;
use App\Provisioners\Contracts\ServiceProvisioner;
use App\Provisioners\Contracts\TenantProvisioner;
use App\Provisioners\DryRun\DryRunServiceProvisioner;
use App\Provisioners\DryRun\DryRunTenantProvisioner;
use App\Provisioners\Live\LiveServiceProvisioner;
use App\Provisioners\Live\LiveTenantProvisioner;
use RuntimeException;

/** Memilih implementasi Live atau DryRun berdasarkan PROVISIONER_MODE. */
final class ProvisionerFactory
{
    public static function mode(): string
    {
        $mode = Config::get('PROVISIONER_MODE', 'dryrun');
        if (!in_array($mode, ['dryrun', 'live'], true)) {
            throw new RuntimeException('PROVISIONER_MODE harus dryrun atau live');
        }
        return $mode;
    }

    public static function tenants(): TenantProvisioner
    {
        return self::mode() === 'live' ? new LiveTenantProvisioner() : new DryRunTenantProvisioner();
    }

    public static function services(): ServiceProvisioner
    {
        return self::mode() === 'live' ? new LiveServiceProvisioner() : new DryRunServiceProvisioner();
    }
}
