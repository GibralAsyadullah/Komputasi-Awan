<?php

declare(strict_types=1);

namespace Tests;

use App\Provisioners\DryRun\DryRunServiceProvisioner;
use App\Provisioners\DryRun\DryRunState;
use App\Provisioners\DryRun\DryRunTenantProvisioner;
use PHPUnit\Framework\TestCase;

final class DryRunProvisionerTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/minihost-test-' . bin2hex(random_bytes(4)) . '.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    public function testStartStopIsRemembered(): void
    {
        $state = new DryRunState($this->file);
        $tenants = new DryRunTenantProvisioner($state);
        $services = new DryRunServiceProvisioner($state);

        self::assertStringContainsString('minihost-tenant-create tenant1 150 2048 10240', $tenants->createTenant('tenant1', 150, 2048, 10240));
        self::assertSame('running', $services->status('tenant1')['state']);

        $services->control('tenant1', 'stop');
        self::assertSame('stopped', $services->status('tenant1')['state']);

        $services->control('tenant1', 'start');
        self::assertSame('running', $services->status('tenant1')['state']);
    }
}
