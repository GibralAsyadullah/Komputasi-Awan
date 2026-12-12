<?php

declare(strict_types=1);

namespace App\Provisioners\DryRun;

use App\Provisioners\Contracts\FtpProvisioner;

final class DryRunFtpProvisioner implements FtpProvisioner
{
    public function addAccount(string $username, string $slug, string $folder, string $password, int $quotaMb): string
    {
        return trim("[dryrun] echo '***' | sudo -n /usr/local/sbin/sanpanel-ftp add $username $slug $quotaMb $folder");
    }

    public function changePassword(string $username, string $slug, string $password): string
    {
        return "[dryrun] echo '***' | sudo -n /usr/local/sbin/sanpanel-ftp passwd $username $slug";
    }

    public function deleteAccount(string $username, string $slug): string
    {
        return "[dryrun] sudo -n /usr/local/sbin/sanpanel-ftp del $username $slug";
    }
}
