<?php

declare(strict_types=1);

namespace App\Provisioners\Live;

use App\Provisioners\CommandRunner;
use App\Provisioners\Contracts\DomainProvisioner;

/**
 * Mode live: server/sbin/catpanel-vhost-add / -remove
 * (vhconf.conf OpenLiteSpeed + virtualhost + map listener HTTP + restart, rollback otomatis).
 */
final class LiveDomainProvisioner implements DomainProvisioner
{
    public function __construct(private readonly CommandRunner $runner = new CommandRunner())
    {
    }

    public function addDomain(string $slug, string $domain, string $documentRoot): string
    {
        $args = $documentRoot === '' ? [$slug, $domain] : [$slug, $domain, $documentRoot];
        return $this->runner->sudo('catpanel-vhost-add', $args)->orFail();
    }

    public function removeDomain(string $slug, string $domain): string
    {
        return $this->runner->sudo('catpanel-vhost-remove', [$slug, $domain])->orFail();
    }

    public function tailLog(string $slug, string $domain, string $type, int $lines): string
    {
        return $this->runner->sudo('catpanel-sitelog', [$slug, $domain, $type, (string) $lines])->orFail();
    }
}
