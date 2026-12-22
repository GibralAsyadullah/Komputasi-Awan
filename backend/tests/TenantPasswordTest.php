<?php

declare(strict_types=1);

namespace Tests;

use App\Http\HttpException;
use App\Provisioners\DryRun\DryRunTenantProvisioner;
use App\Services\TenantService;
use App\Support\ProvisioningLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TenantPasswordTest extends TestCase
{
    private TenantService $tenants;

    protected function setUp(): void
    {
        $pdo = TestDatabase::create();
        $pdo->exec("INSERT INTO tenants (id, name, slug, plan, status) VALUES (501, 'Toko', 'tokopw', 'starter', 'active')");
        $this->tenants = new TenantService($pdo, new DryRunTenantProvisioner(), new ProvisioningLogger($pdo));
    }

    public function testRandomPasswordShownOnceWhenNoneChosen(): void
    {
        $r = $this->tenants->resetPassword(1, 501);
        self::assertSame('tokopw', $r['slug']);
        self::assertGreaterThanOrEqual(16, strlen((string) $r['password']));
        self::assertNotNull($this->tenants->resetPassword(1, 501, '')['password'], 'string kosong = acak');
    }

    public function testChosenPasswordIsUsedAndNeverReturned(): void
    {
        self::assertNull($this->tenants->resetPassword(1, 501, 'Terminal#2027')['password']);
    }

    #[DataProvider('badPasswords')]
    public function testInvalidChosenPasswordRejected(string $bad): void
    {
        $this->expectException(HttpException::class);
        $this->tenants->resetPassword(1, 501, $bad);
    }

    /** @return array<string, array{string}> */
    public static function badPasswords(): array
    {
        return ['terlalu pendek' => ['abc123'], 'titik dua (ditolak chpasswd)' => ['abcd:efgh1234'], 'spasi di tepi' => [' abcdefgh12'], 'tak bisa diketik' => ["abcdefgh\n12"], 'terlalu panjang' => [str_repeat('a', 80)]];
    }
}
