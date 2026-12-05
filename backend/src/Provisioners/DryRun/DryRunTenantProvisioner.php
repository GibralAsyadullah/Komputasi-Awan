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
    public function __construct(private readonly DryRunState $state = new DryRunState())
    {
    }

    public static function root(string $slug): string
    {
        return dirname(__DIR__, 3) . "/storage/dryrun-tenants/$slug/public_html";
    }

    public function createTenant(string $slug, int $cpuPercent, int $memMb, int $diskMb): string
    {
        $root = self::root($slug);
        if (!is_dir($root)) {
            mkdir($root, 0775, true);
            file_put_contents("$root/index.php", "<?php\necho 'Website $slug sudah aktif';\n");
        }
        $this->state->set("service.$slug", 'running');
        return "[dryrun] sudo -n /usr/local/sbin/minihost-tenant-create $slug $cpuPercent $memMb $diskMb";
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
        $this->state->set("service.$slug", null);
        return "[dryrun] sudo -n /usr/local/sbin/minihost-tenant-delete $slug --yes";
    }
}
