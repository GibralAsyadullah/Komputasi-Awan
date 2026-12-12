<?php

declare(strict_types=1);

namespace Tests;

use App\Http\HttpException;
use App\Provisioners\Contracts\ServiceProvisioner;
use App\Provisioners\DryRun\DryRunServiceProvisioner;
use App\Provisioners\DryRun\DryRunTenantProvisioner;
use App\Support\Plans;
use PHPUnit\Framework\TestCase;

final class DryRunProvisionerTest extends TestCase
{
    public function testTenantFolderAndUsage(): void
    {
        $slug = 'uji' . bin2hex(random_bytes(3));
        $p = new DryRunTenantProvisioner();
        self::assertStringContainsString("catpanel-account-create $slug", $p->createTenant($slug, 'rahasia123'));
        self::assertFileExists(DryRunTenantProvisioner::root($slug) . '/index.php');
        self::assertGreaterThan(0, $p->usage($slug)['disk_bytes']);
        $p->deleteTenant($slug);
        self::assertDirectoryDoesNotExist(dirname(DryRunTenantProvisioner::root($slug)));
    }

    public function testServiceStatusCoversAllServices(): void
    {
        $status = (new DryRunServiceProvisioner())->status();
        self::assertSame(array_keys(ServiceProvisioner::SERVICES), array_keys($status));
    }

    public function testPlanLimits(): void
    {
        self::assertSame(1024, Plans::get('starter')['disk_mb']);
        Plans::assertBelow(0, 1, 'domain');
        $this->expectException(HttpException::class);
        Plans::assertBelow(1, 1, 'domain');
    }

    public function testUnknownPlanRejected(): void
    {
        $this->expectException(HttpException::class);
        Plans::get('gratis');
    }
}
