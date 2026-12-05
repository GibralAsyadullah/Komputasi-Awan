<?php

declare(strict_types=1);

namespace App\Provisioners\Live;

use App\Provisioners\CommandRunner;
use App\Provisioners\Contracts\FtpProvisioner;

/** Mode live: server/sbin/minihost-ftp, password dikirim lewat stdin. */
final class LiveFtpProvisioner implements FtpProvisioner
{
    public function __construct(private readonly CommandRunner $runner = new CommandRunner())
    {
    }

    public function addAccount(string $username, string $slug, string $folder, string $password): string
    {
        $args = $folder === '' ? ['add', $username, $slug] : ['add', $username, $slug, $folder];
        return $this->runner->sudo('minihost-ftp', $args, $password . "\n")->orFail();
    }

    public function changePassword(string $username, string $slug, string $password): string
    {
        return $this->runner->sudo('minihost-ftp', ['passwd', $username, $slug], $password . "\n")->orFail();
    }

    public function deleteAccount(string $username, string $slug): string
    {
        return $this->runner->sudo('minihost-ftp', ['del', $username, $slug])->orFail();
    }
}
