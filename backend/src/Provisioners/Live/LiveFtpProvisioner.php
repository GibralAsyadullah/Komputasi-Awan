<?php

declare(strict_types=1);

namespace App\Provisioners\Live;

use App\Provisioners\CommandRunner;
use App\Provisioners\Contracts\FtpProvisioner;

/** Mode live: server/sbin/sanpanel-ftp, password dikirim lewat stdin. */
final class LiveFtpProvisioner implements FtpProvisioner
{
    public function __construct(private readonly CommandRunner $runner = new CommandRunner())
    {
    }

    public function addAccount(string $username, string $slug, string $folder, string $password, int $quotaMb): string
    {
        $args = ['add', $username, $slug, (string) $quotaMb];
        if ($folder !== '') {
            $args[] = $folder;
        }
        return $this->runner->sudo('sanpanel-ftp', $args, $password . "\n")->orFail();
    }

    public function changePassword(string $username, string $slug, string $password): string
    {
        return $this->runner->sudo('sanpanel-ftp', ['passwd', $username, $slug], $password . "\n")->orFail();
    }

    public function deleteAccount(string $username, string $slug): string
    {
        return $this->runner->sudo('sanpanel-ftp', ['del', $username, $slug])->orFail();
    }
}
