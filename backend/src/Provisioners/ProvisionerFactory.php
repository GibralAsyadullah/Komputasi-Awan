<?php

declare(strict_types=1);

namespace App\Provisioners;

use App\Config;
use App\Http\HttpException;
use App\Provisioners\Contracts\DatabaseProvisioner;
use App\Provisioners\Contracts\DnsProvisioner;
use App\Provisioners\Contracts\DomainProvisioner;
use App\Provisioners\Contracts\FtpProvisioner;
use App\Provisioners\Contracts\ServiceProvisioner;
use App\Provisioners\Contracts\TenantProvisioner;
use App\Provisioners\DryRun\DryRunDatabaseProvisioner;
use App\Provisioners\DryRun\DryRunDnsProvisioner;
use App\Provisioners\DryRun\DryRunDomainProvisioner;
use App\Provisioners\DryRun\DryRunFtpProvisioner;
use App\Provisioners\DryRun\DryRunServiceProvisioner;
use App\Provisioners\DryRun\DryRunTenantProvisioner;
use App\Provisioners\Live\CloudflareDnsProvisioner;
use App\Provisioners\Live\LiveDatabaseProvisioner;
use App\Provisioners\Live\LiveDomainProvisioner;
use App\Provisioners\Live\LiveFtpProvisioner;
use App\Provisioners\Live\LiveServiceProvisioner;
use App\Provisioners\Live\LiveTenantProvisioner;
use RuntimeException;

/** Memilih implementasi Live atau DryRun berdasarkan PROVISIONER_MODE. */
final class ProvisionerFactory
{
    public static function mode(): string
    {
        $mode = Config::get('PROVISIONER_MODE', 'dryrun');
        if (!in_array($mode, ['dryrun', 'live'], true)) {
            throw new RuntimeException('PROVISIONER_MODE harus dryrun atau live');
        }
        return $mode;
    }

    public static function isLive(): bool
    {
        return self::mode() === 'live';
    }

    public static function tenants(): TenantProvisioner
    {
        return self::isLive() ? new LiveTenantProvisioner() : new DryRunTenantProvisioner();
    }

    public static function services(): ServiceProvisioner
    {
        return self::isLive() ? new LiveServiceProvisioner() : new DryRunServiceProvisioner();
    }

    public static function domains(): DomainProvisioner
    {
        return self::isLive() ? new LiveDomainProvisioner() : new DryRunDomainProvisioner();
    }

    public static function databases(): DatabaseProvisioner
    {
        return self::isLive() ? new LiveDatabaseProvisioner() : new DryRunDatabaseProvisioner();
    }

    public static function ftp(): FtpProvisioner
    {
        return self::isLive() ? new LiveFtpProvisioner() : new DryRunFtpProvisioner();
    }

    public static function dns(): DnsProvisioner
    {
        return self::isLive() ? new CloudflareDnsProvisioner() : new DryRunDnsProvisioner();
    }

    /** File manager untuk public_html milik tenant. */
    public static function files(string $slug): TenantFilesystem
    {
        if (self::isLive()) {
            $base = (string) realpath(rtrim((string) Config::get('TENANTS_ROOT', '/home'), '/'));
            $root = "$base/$slug/public_html";
            // Akun tidak boleh mengganti public_html menjadi symlink ke folder akun lain.
            $real = realpath($root);
            if ($real !== false && $real !== $root) {
                throw new HttpException(409, 'TENANT_FILES_INVALID', 'Folder website akun ini tidak valid (symlink?). Hubungi admin.');
            }
            return new TenantFilesystem($root);
        }
        $root = DryRunTenantProvisioner::root($slug);
        if (!is_dir($root)) {
            mkdir($root, 0775, true); // tenant lama yang dibuat sebelum fitur Files ada
        }
        return new TenantFilesystem($root);
    }
}
