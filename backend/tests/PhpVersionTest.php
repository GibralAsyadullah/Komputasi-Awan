<?php

declare(strict_types=1);

namespace Tests;

use App\Http\HttpException;
use App\Provisioners\Contracts\TenantProvisioner;
use App\Provisioners\DryRun\DryRunTenantProvisioner;
use App\Provisioners\ProvisionException;
use App\Services\TenantService;
use App\Support\PhpVersions;
use App\Support\ProvisioningLogger;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PhpVersionTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = TestDatabase::create();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug, plan, status) VALUES (601, 'Toko', 'tokophp', 'starter', 'active')");
        $this->pdo->exec("INSERT INTO tenants (id, name, slug, plan, status) VALUES (602, 'Mati', 'tokomati', 'starter', 'suspended')");
    }

    private function service(?TenantProvisioner $p = null): TenantService
    {
        return new TenantService($this->pdo, $p ?? new DryRunTenantProvisioner(), new ProvisioningLogger($this->pdo));
    }

    public function testDefaultIsLatestRecommended(): void
    {
        self::assertSame('8.3', $this->service()->find(601)['php_version']);
    }

    public function testChangeVersionUpdatesRowAndLogsScriptCall(): void
    {
        $t = $this->service()->setPhpVersion(1, 601, '7.4');
        self::assertSame('7.4', $t['php_version']);
        $log = $this->pdo->query("SELECT status, message FROM provisioning_logs WHERE action = 'tenant.php_version'")->fetch();
        self::assertSame('success', $log['status']);
        self::assertStringContainsString('catpanel-php-version tokophp 74', $log['message']);
        self::assertStringContainsString('8.3 → 7.4', $log['message']);
    }

    public function testSameVersionIsNoop(): void
    {
        $this->service()->setPhpVersion(1, 601, '8.3');
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM provisioning_logs WHERE action = 'tenant.php_version'")->fetchColumn());
    }

    /** @return array<string, array{mixed}> */
    public static function badVersions(): array
    {
        return ['tidak ada' => ['5.6'], 'kosong' => [''], 'injeksi' => ['8.3; rm -rf /'], 'angka kode' => ['83'], 'belum disediakan' => ['8.2'], 'terlalu baru' => ['9.0'], 'array' => [['8.3']]];
    }

    #[DataProvider('badVersions')]
    public function testUnknownVersionRejectedBeforeAnyProvisioning(mixed $bad): void
    {
        $this->expectException(HttpException::class);
        $this->service()->setPhpVersion(1, 601, is_string($bad) ? $bad : 'x');
    }

    public function testSuspendedTenantCannotChangeVersion(): void
    {
        try {
            $this->service()->setPhpVersion(1, 602, '8.1');
            self::fail('seharusnya ditolak');
        } catch (HttpException $e) {
            self::assertSame(409, $e->status);
        }
        self::assertSame('8.3', $this->service()->find(602)['php_version']);
    }

    public function testProvisionFailureKeepsOldVersionAndReturns500(): void
    {
        $failing = new class implements TenantProvisioner {
            private DryRunTenantProvisioner $d;

            public function __construct()
            {
                $this->d = new DryRunTenantProvisioner();
            }

            public function createTenant(string $slug, string $password): string { return $this->d->createTenant($slug, $password); }
            public function deleteTenant(string $slug): string { return $this->d->deleteTenant($slug); }
            public function changePassword(string $slug, string $password): string { return $this->d->changePassword($slug, $password); }
            public function suspendTenant(string $slug): string { return $this->d->suspendTenant($slug); }
            public function unsuspendTenant(string $slug): string { return $this->d->unsuspendTenant($slug); }
            public function usage(string $slug): array { return $this->d->usage($slug); }

            public function setPhpVersion(string $slug, string $code): string
            {
                throw new ProvisionException('PHP 74 belum terpasang di server');
            }
        };
        try {
            $this->service($failing)->setPhpVersion(1, 601, '7.4');
            self::fail('seharusnya gagal');
        } catch (HttpException $e) {
            self::assertSame(500, $e->status);
        }
        self::assertSame('8.3', $this->service()->find(601)['php_version']);
        self::assertSame('failed', $this->pdo->query("SELECT status FROM provisioning_logs WHERE action = 'tenant.php_version'")->fetchColumn());
    }

    public function testCodeMapping(): void
    {
        self::assertSame('74', PhpVersions::code('7.4'));
        self::assertSame('81', PhpVersions::code('8.1'));
        self::assertSame('83', PhpVersions::code('8.3'));
        self::assertSame('84', PhpVersions::code('8.4'));
        self::assertSame('86', PhpVersions::code('8.6'));
        self::assertSame(['7.4', '8.1', '8.3', '8.4', '8.5', '8.6'], array_keys(PhpVersions::ALL));
    }
}
