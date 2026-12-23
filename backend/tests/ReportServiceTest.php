<?php

declare(strict_types=1);

namespace Tests;

use App\Services\ReportService;
use PDO;
use PHPUnit\Framework\TestCase;

final class ReportServiceTest extends TestCase
{
    private PDO $pdo;
    private \DateTimeImmutable $today;

    protected function setUp(): void
    {
        $this->pdo = TestDatabase::create();
        $this->today = new \DateTimeImmutable('2026-12-23');
        $this->pdo->exec('DELETE FROM users WHERE id IN (2, 3)');   // pelanggan contoh bawaan TestDatabase
    }

    private function tenant(string $slug, string $plan, string $status, int $internal, string $created): void
    {
        $this->pdo->prepare('INSERT INTO tenants (name, slug, plan, status, internal, created_at) VALUES (?, ?, ?, ?, ?, ?)')->execute([$slug, $slug, $plan, $status, $internal, $created]);
    }

    public function testGrowthPerMonthSkipsInternalTenants(): void
    {
        $ins = $this->pdo->prepare("INSERT INTO users (username, email, role, created_at) VALUES (?, ?, 'customer', ?)");
        $ins->execute(['a', 'a@x.id', '2026-11-05 10:00:00']);
        $ins->execute(['b', 'b@x.id', '2026-12-01 10:00:00']);
        $ins->execute(['c', 'c@x.id', '2026-12-20 10:00:00']);
        $this->pdo->exec("INSERT INTO users (username, email, role, created_at) VALUES ('adm', 'adm@x.id', 'admin', '2026-12-02 10:00:00')");
        $this->tenant('t1', 'starter', 'active', 0, '2026-12-03 10:00:00');
        $this->tenant('demo', 'utama', 'active', 1, '2026-12-03 10:00:00');
        $r = (new ReportService($this->pdo))->overview(3, $this->today);
        self::assertSame(['2026-10', '2026-11', '2026-12'], array_column($r['growth'], 'month'));
        self::assertSame([0, 1, 2], array_column($r['growth'], 'customers'), 'admin tidak dihitung');
        self::assertSame([0, 0, 1], array_column($r['growth'], 'tenants'), 'akun internal tidak dihitung');
        self::assertSame(3, $r['totals']['customers']);
        self::assertSame(1, $r['totals']['tenants_internal']);
    }

    public function testPlanCompositionAndStatusCountOnlyCustomerTenants(): void
    {
        $this->tenant('s1', 'starter', 'active', 0, '2026-12-01 00:00:00');
        $this->tenant('s2', 'starter', 'suspended', 0, '2026-12-01 00:00:00');
        $this->tenant('b1', 'bisnis', 'active', 0, '2026-12-01 00:00:00');
        $this->tenant('f1', 'bisnis', 'failed', 0, '2026-12-01 00:00:00');
        $this->tenant('u1', 'utama', 'active', 1, '2026-12-01 00:00:00');
        $r = (new ReportService($this->pdo))->overview(6, $this->today);
        $byPlan = array_column($r['plans'], 'count', 'plan');
        self::assertSame(['starter' => 2, 'bisnis' => 1, 'utama' => 0], $byPlan, 'gagal & internal tidak masuk komposisi');
        self::assertSame(['active' => 2, 'suspended' => 1, 'provisioning' => 0, 'failed' => 1], $r['tenant_status']);
    }

    public function testInvoiceStatusTotals(): void
    {
        $ins = $this->pdo->prepare('INSERT INTO invoices (number, status, amount, kind) VALUES (?, ?, ?, ?)');
        $ins->execute(['I1', 'paid', 20000, 'new']);
        $ins->execute(['I2', 'paid', 45000, 'renewal']);
        $ins->execute(['I3', 'unpaid', 20000, 'renewal']);
        $ins->execute(['I4', 'verifying', 5000, 'addon']);
        $r = (new ReportService($this->pdo))->overview(6, $this->today);
        $by = array_column($r['invoice_status'], null, 'status');
        self::assertSame([2, 65000], [$by['paid']['count'], $by['paid']['amount']]);
        self::assertSame(1, $by['unpaid']['count']);
        self::assertSame(0, $by['cancelled']['count']);
        self::assertSame(2, $r['totals']['open_invoices']);
    }

    public function testActivityCoversFourteenDaysAndCountsOutcomes(): void
    {
        $ins = $this->pdo->prepare('INSERT INTO provisioning_logs (action, status, created_at) VALUES (?, ?, ?)');
        $ins->execute(['x', 'success', '2026-12-23 08:00:00']);
        $ins->execute(['x', 'success', '2026-12-23 09:00:00']);
        $ins->execute(['x', 'failed', '2026-12-22 09:00:00']);
        $ins->execute(['x', 'pending', '2026-12-22 09:00:00']);
        $ins->execute(['x', 'success', '2026-12-01 09:00:00']);
        $a = (new ReportService($this->pdo))->overview(6, $this->today)['activity'];
        self::assertCount(14, $a);
        self::assertSame('2026-12-10', $a[0]['date']);
        self::assertSame('2026-12-23', $a[13]['date']);
        self::assertSame([2, 0], [$a[13]['success'], $a[13]['failed']]);
        self::assertSame([0, 1], [$a[12]['success'], $a[12]['failed']], 'pending diabaikan, di luar 14 hari diabaikan');
    }

    public function testMonthsClamped(): void
    {
        self::assertCount(3, (new ReportService($this->pdo))->overview(1, $this->today)['growth']);
        self::assertCount(24, (new ReportService($this->pdo))->overview(99, $this->today)['growth']);
    }
}
