<?php

declare(strict_types=1);

namespace Tests;

use App\Http\HttpException;
use App\Provisioners\DryRun\DryRunDatabaseProvisioner;
use App\Services\DatabaseService;
use App\Support\ProvisioningLogger;
use PDO;
use PHPUnit\Framework\TestCase;

final class DatabaseServiceTest extends TestCase
{
    private PDO $pdo;
    private DatabaseService $service;
    /** @var array<string, mixed> */
    private array $tenant;

    protected function setUp(): void
    {
        $this->pdo = TestDatabase::create();
        $this->service = new DatabaseService($this->pdo, new DryRunDatabaseProvisioner(), new ProvisioningLogger($this->pdo));
        $this->pdo->exec("INSERT INTO tenants (id, name, slug, owner_id, plan, disk_mb, max_domains, max_databases, max_ftp, status)
            VALUES (1, 'Toko', 'tokobudi', 2, 'starter', 1024, 1, 2, 1, 'active')");
        $this->tenant = ['id' => 1, 'slug' => 'tokobudi', 'max_databases' => 2];
    }

    public function testGeneratedPasswordIsReturnedOnce(): void
    {
        $r = $this->service->create(2, $this->tenant, 'toko');
        self::assertSame('tokobudi_toko', $r['db_name']);
        self::assertGreaterThanOrEqual(16, strlen((string) $r['password']));
    }

    public function testChosenPasswordIsAcceptedAndNotEchoed(): void
    {
        $r = $this->service->create(2, $this->tenant, 'toko', 'Rahasia-Saya_2026!');
        self::assertNull($r['password'], 'password pilihan sendiri tidak dikirim balik');
        $reset = $this->service->resetPassword(2, $this->tenant, (int) $r['id'], 'GantiLagi#2027');
        self::assertNull($reset['password']);
        $random = $this->service->resetPassword(2, $this->tenant, (int) $r['id']);
        self::assertNotNull($random['password'], 'tanpa pilihan: dibuat acak dan ditampilkan');
    }

    public function testWeakOrWeirdPasswordsRejected(): void
    {
        foreach (['pendek', str_repeat('a', 73), " diawali-spasi1", "diakhiri-spasi1 ", "ada\ttab-1234", 'tidak-ascii-é-1234'] as $bad) {
            try {
                $this->service->create(2, $this->tenant, 'toko', $bad);
                self::fail('harus ditolak: ' . json_encode($bad));
            } catch (HttpException $e) {
                self::assertSame(422, $e->status);
            }
        }
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM tenant_databases')->fetchColumn(), 'tidak ada database yang terbuat');
    }

    public function testPlanLimitAndNameRules(): void
    {
        $this->service->create(2, $this->tenant, 'satu');
        $this->service->create(2, $this->tenant, 'dua');
        $this->expectException(HttpException::class);
        $this->service->create(2, $this->tenant, 'tiga');
    }
}
