<?php

declare(strict_types=1);

namespace App\Provisioners\Live;

use App\Provisioners\CommandRunner;
use App\Provisioners\Contracts\TenantProvisioner;

/** Mode live: server/sbin/catpanel-account-* dan catpanel-usage lewat sudo. */
final class LiveTenantProvisioner implements TenantProvisioner
{
    public function __construct(private readonly CommandRunner $runner = new CommandRunner())
    {
    }

    public function createTenant(string $slug, string $password): string
    {
        return $this->runner->sudo('catpanel-account-create', [$slug], $password . "\n")->orFail();
    }

    public function deleteTenant(string $slug): string
    {
        return $this->runner->sudo('catpanel-account-delete', [$slug, '--yes'])->orFail();
    }

    public function changePassword(string $slug, string $password): string
    {
        return $this->runner->sudo('catpanel-account-passwd', [$slug], $password . "\n")->orFail();
    }

    public function suspendTenant(string $slug): string
    {
        return $this->runner->sudo('catpanel-account-suspend', [$slug])->orFail();
    }

    public function unsuspendTenant(string $slug): string
    {
        return $this->runner->sudo('catpanel-account-unsuspend', [$slug])->orFail();
    }

    public function setPhpVersion(string $slug, string $code): string
    {
        return $this->runner->sudo('catpanel-php-version', [$slug, $code])->orFail();
    }

    public function usage(string $slug): array
    {
        $v = CommandRunner::parseKeyValues($this->runner->sudo('catpanel-usage', [$slug])->orFail());
        return [
            'disk_bytes' => isset($v['disk_bytes']) && ctype_digit($v['disk_bytes']) ? (int) $v['disk_bytes'] : null,
            'processes' => isset($v['processes']) && ctype_digit($v['processes']) ? (int) $v['processes'] : null,
        ];
    }
}
