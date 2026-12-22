<?php

declare(strict_types=1);

namespace App\Provisioners\DryRun;

use App\Provisioners\Contracts\DomainProvisioner;

final class DryRunDomainProvisioner implements DomainProvisioner
{
    public function addDomain(string $slug, string $domain, string $documentRoot): string
    {
        // Seperti skrip asli: folder document root dibuat jika belum ada.
        if ($documentRoot !== '') {
            $dir = DryRunTenantProvisioner::root($slug) . '/' . $documentRoot;
            if (is_dir(DryRunTenantProvisioner::root($slug)) && !is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
        }
        return trim("[dryrun] sudo -n /usr/local/sbin/catpanel-vhost-add $slug $domain $documentRoot");
    }

    public function tailLog(string $slug, string $domain, string $type, int $lines): string
    {
        return "[dryrun] belum ada catatan $type untuk $domain (mode dryrun tidak punya log web server)";
    }

    public function removeDomain(string $slug, string $domain): string
    {
        return "[dryrun] sudo -n /usr/local/sbin/catpanel-vhost-remove $slug $domain";
    }
}
