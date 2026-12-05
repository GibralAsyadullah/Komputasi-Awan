<?php

declare(strict_types=1);

namespace App\Provisioners\Contracts;

/** Membuat/menghapus tenant di server. Melempar ProvisionException jika gagal. */
interface TenantProvisioner
{
    /** @return string pesan hasil untuk provisioning log */
    public function createTenant(string $slug, int $cpuPercent, int $memMb, int $diskMb): string;

    public function deleteTenant(string $slug): string;
}
