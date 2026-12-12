<?php

declare(strict_types=1);

namespace App\Provisioners\DryRun;

use App\Provisioners\Contracts\ServiceProvisioner;

/** Mode dryrun: semua service dianggap aktif; restart hanya dicatat. */
final class DryRunServiceProvisioner implements ServiceProvisioner
{
    public function status(): array
    {
        return array_map(static fn (): string => 'active', self::SERVICES);
    }

    public function restart(string $service): string
    {
        return "[dryrun] sudo -n /usr/local/sbin/catpanel-service restart $service";
    }
}
