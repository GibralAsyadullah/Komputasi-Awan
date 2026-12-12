<?php

declare(strict_types=1);

namespace App\Provisioners\Live;

use App\Provisioners\CommandRunner;
use App\Provisioners\Contracts\ServiceProvisioner;

/** Mode live: server/sbin/sanpanel-service lewat sudo. */
final class LiveServiceProvisioner implements ServiceProvisioner
{
    public function __construct(private readonly CommandRunner $runner = new CommandRunner())
    {
    }

    public function status(): array
    {
        $values = CommandRunner::parseKeyValues($this->runner->sudo('sanpanel-service', ['status'])->orFail());
        return array_intersect_key($values, self::SERVICES);
    }

    public function restart(string $service): string
    {
        return $this->runner->sudo('sanpanel-service', ['restart', $service])->orFail();
    }
}
