<?php

declare(strict_types=1);

namespace App\Provisioners\Contracts;

/** Akun FTP virtual (Pure-FTPd). Password tidak pernah jadi argumen perintah. */
interface FtpProvisioner
{
    /** @param string $folder folder relatif di public_html ('' = public_html) */
    public function addAccount(string $username, string $slug, string $folder, string $password): string;

    public function changePassword(string $username, string $slug, string $password): string;

    public function deleteAccount(string $username, string $slug): string;
}
