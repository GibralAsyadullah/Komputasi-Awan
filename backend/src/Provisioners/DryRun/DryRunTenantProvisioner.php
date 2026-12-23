<?php

declare(strict_types=1);

namespace App\Provisioners\DryRun;

use App\Provisioners\Contracts\TenantProvisioner;

/**
 * Mode dryrun: tidak menyentuh sistem. Hanya membuat folder contoh
 * backend/storage/dryrun-tenants/<slug>/public_html supaya fitur Files bisa dicoba.
 */
final class DryRunTenantProvisioner implements TenantProvisioner
{
    public static function root(string $slug): string
    {
        return dirname(__DIR__, 3) . "/storage/dryrun-tenants/$slug/public_html";
    }

    public function createTenant(string $slug, string $password): string
    {
        $root = self::root($slug);
        if (!is_dir($root)) {
            mkdir($root, 0775, true);
            file_put_contents("$root/index.php", "<?php\necho 'Website $slug sudah aktif';\n");
        }
        return "[dryrun] echo '***' | sudo -n /usr/local/sbin/catpanel-account-create $slug";
    }

    public function deleteTenant(string $slug): string
    {
        $dir = dirname(self::root($slug));
        if (is_dir($dir)) {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($items as $item) {
                $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($dir);
        }
        return "[dryrun] sudo -n /usr/local/sbin/catpanel-account-delete $slug --yes";
    }

    public function changePassword(string $slug, string $password): string
    {
        return "[dryrun] echo '***' | sudo -n /usr/local/sbin/catpanel-account-passwd $slug";
    }

    public function setPhpVersion(string $slug, string $code): string
    {
        return "[dryrun] sudo -n /usr/local/sbin/catpanel-php-version $slug $code";
    }

    public function suspendTenant(string $slug): string
    {
        return "[dryrun] sudo -n /usr/local/sbin/catpanel-account-suspend $slug";
    }

    public function unsuspendTenant(string $slug): string
    {
        return "[dryrun] sudo -n /usr/local/sbin/catpanel-account-unsuspend $slug";
    }

    public function usage(string $slug): array
    {
        $bytes = 0;
        $root = dirname(self::root($slug));
        if (is_dir($root)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
                $bytes += $file->isFile() ? $file->getSize() : 0;
            }
        }
        return ['disk_bytes' => $bytes, 'processes' => 0];
    }
}
