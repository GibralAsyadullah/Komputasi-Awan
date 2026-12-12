<?php

declare(strict_types=1);

namespace App\Provisioners\Contracts;

/** Akun FTP virtual Pure-FTPd (chroot + kuota + batas bandwidth). Password tidak pernah jadi argumen. */
interface FtpProvisioner
{
    /** @param string $folder folder relatif di public_html ('' = public_html) */
    public function addAccount(string $username, string $slug, string $folder, string $password, int $quotaMb): string;

    public function changePassword(string $username, string $slug, string $password): string;

    public function deleteAccount(string $username, string $slug): string;
}
