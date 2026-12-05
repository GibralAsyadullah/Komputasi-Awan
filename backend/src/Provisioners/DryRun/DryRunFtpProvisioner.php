<?php

declare(strict_types=1);

namespace App\Provisioners\DryRun;

use App\Provisioners\Contracts\FtpProvisioner;

final class DryRunFtpProvisioner implements FtpProvisioner
{
    public function addAccount(string $username, string $slug, string $folder, string $password): string
    {
        return trim("[dryrun] echo '***' | sudo -n /usr/local/sbin/minihost-ftp add $username $slug $folder");
    }

    public function changePassword(string $username, string $slug, string $password): string
    {
        return "[dryrun] echo '***' | sudo -n /usr/local/sbin/minihost-ftp passwd $username $slug";
    }

    public function deleteAccount(string $username, string $slug): string
    {
        return "[dryrun] sudo -n /usr/local/sbin/minihost-ftp del $username $slug";
    }
}
