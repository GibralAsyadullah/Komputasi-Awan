<?php

declare(strict_types=1);

namespace App\Provisioners\Contracts;

/**
 * Akun hosting = user Linux di grup hostingusers dengan /home/<user>/{public_html,logs,tmp}
 * (Tahap 1.1 Langkah 2.3). Melempar ProvisionException jika gagal.
 */
interface TenantProvisioner
{
    /** @param string $password password Linux (login Web Terminal) */
    public function createTenant(string $slug, string $password): string;

    public function deleteTenant(string $slug): string;

    public function changePassword(string $slug, string $password): string;

    /** Tangguhkan akun (website, SSH/terminal, dan FTP tidak bisa dipakai; data tetap aman). */
    public function suspendTenant(string $slug): string;

    public function unsuspendTenant(string $slug): string;

    /** Arahkan semua website akun ke versi PHP tertentu ($code mis. "81" untuk PHP 8.1). */
    public function setPhpVersion(string $slug, string $code): string;

    /** @return array{disk_bytes: int|null, processes: int|null} */
    public function usage(string $slug): array;
}
