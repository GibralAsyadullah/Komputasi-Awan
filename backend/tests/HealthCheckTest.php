<?php

declare(strict_types=1);

namespace Tests;

use App\Config;
use App\Support\AdminNotifier;
use App\Support\HealthCheck;
use App\Support\WhatsApp;
use PHPUnit\Framework\TestCase;

final class HealthCheckTest extends TestCase
{
    protected function tearDown(): void
    {
        Config::set('WA_NOTIFY', '0');
    }

    /** @param array<string, array{0: bool, 1: string}> $r */
    private function now(array $r): array
    {
        return array_map(static fn (array $x): array => ['ok' => $x[0], 'detail' => $x[1]], $r);
    }

    public function testNothingAlertedWhenAllHealthy(): void
    {
        $e = HealthCheck::evaluate($this->now(['layanan' => [true, 'ok'], 'disk' => [true, '40%']]), [], 1000);
        self::assertSame([], $e['messages']);
        self::assertTrue($e['state']['disk']['ok']);
    }

    public function testAlertsOnceThenRepeatsOnlyAfterInterval(): void
    {
        $bad = $this->now(['layanan' => [false, 'mariadb=inactive']]);
        $a = HealthCheck::evaluate($bad, [], 1000);
        self::assertCount(1, $a['messages']);
        self::assertStringContainsString('Masalah: layanan: mariadb=inactive', $a['messages'][0]);

        $b = HealthCheck::evaluate($bad, $a['state'], 1000 + 300);
        self::assertSame([], $b['messages'], 'lima menit kemudian: tidak diulang');

        $c = HealthCheck::evaluate($bad, $b['state'], 1000 + 6 * 3600 + 1);
        self::assertCount(1, $c['messages']);
        self::assertStringContainsString('Masih bermasalah', $c['messages'][0]);
    }

    public function testRecoveryMessageWithDuration(): void
    {
        $bad = $this->now(['disk' => [false, '91% terpakai']]);
        $a = HealthCheck::evaluate($bad, [], 5000);
        $b = HealthCheck::evaluate($this->now(['disk' => [true, '60% terpakai']]), $a['state'], 5000 + 1800);
        self::assertCount(1, $b['messages']);
        self::assertStringContainsString('Pulih: disk', $b['messages'][0]);
        self::assertStringContainsString('30 menit', $b['messages'][0]);
        self::assertTrue($b['state']['disk']['ok']);

        $c = HealthCheck::evaluate($this->now(['disk' => [true, 'ok']]), $b['state'], 9000);
        self::assertSame([], $c['messages'], 'pulih hanya diberitahukan sekali');
    }

    public function testProbeExceptionCountsAsFailure(): void
    {
        $r = (new HealthCheck(['database' => static function (): array { throw new \RuntimeException('tidak bisa konek'); }, 'ok' => static fn (): array => [true, 'baik']]))->run();
        self::assertFalse($r['database']['ok']);
        self::assertStringContainsString('tidak bisa konek', $r['database']['detail']);
        self::assertTrue($r['ok']['ok']);
    }

    public function testAdminNotifierSendsOnlyWhenWhatsAppEnabled(): void
    {
        $sent = [];
        $wa = new WhatsApp(function (string $m, string $url, array $h, ?string $body) use (&$sent): array {
            parse_str((string) $body, $f);
            $sent[] = $f;
            return ['status' => 200, 'body' => '{"status":true}'];
        });
        $notifier = new AdminNotifier($wa);

        Config::set('WA_NOTIFY', '0');
        self::assertFalse($notifier->send('x'));
        self::assertSame([], $sent);

        foreach (['WA_NOTIFY' => '1', 'WA_PROVIDER' => 'fonnte', 'WA_TOKEN' => 'tok', 'WA_ADMIN_NUMBER' => '081200000000'] as $k => $v) {
            Config::set($k, $v);
        }
        self::assertTrue($notifier->send('Disk hampir penuh'));
        self::assertSame('6281200000000', $sent[0]['target']);
        self::assertSame('[CatPanel] Disk hampir penuh', $sent[0]['message']);

        $failing = new AdminNotifier(new WhatsApp(static fn (): array => ['status' => 500, 'body' => 'x']));
        self::assertFalse($failing->send('gagal'), 'galat gateway tidak dilempar');
    }
}
