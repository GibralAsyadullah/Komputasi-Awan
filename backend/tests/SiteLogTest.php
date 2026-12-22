<?php

declare(strict_types=1);

namespace Tests;

use App\Http\HttpException;
use App\Provisioners\DryRun\DryRunDnsProvisioner;
use App\Provisioners\DryRun\DryRunDomainProvisioner;
use App\Services\DnsService;
use App\Services\DomainService;
use App\Support\ProvisioningLogger;
use PHPUnit\Framework\TestCase;

final class SiteLogTest extends TestCase
{
    public function testOnlyOwnDomainAndValidTypeAreReadable(): void
    {
        $pdo = TestDatabase::create();
        $pdo->exec("INSERT INTO tenants (id, name, slug, owner_id, plan, status) VALUES (1, 'Toko', 'tokobudi', 2, 'starter', 'active'), (2, 'Lain', 'tokosari', 3, 'starter', 'active')");
        $pdo->exec("INSERT INTO domains (id, tenant_id, name, document_root) VALUES (10, 1, 'toko.cat-server.my.id', ''), (20, 2, 'lain.cat-server.my.id', '')");
        $logger = new ProvisioningLogger($pdo);
        $svc = new DomainService($pdo, new DryRunDomainProvisioner(), new DnsService($pdo, new DryRunDnsProvisioner(), $logger), $logger);

        $r = $svc->siteLog(1, 10, 'error', 5000);
        self::assertSame('toko.cat-server.my.id', $r['domain']);
        self::assertSame(500, $r['lines'], 'jumlah baris dibatasi');
        self::assertSame(10, $svc->siteLog(1, 10, 'access', 1)['lines']);

        foreach ([[1, 20, 'error'], [2, 10, 'error'], [1, 999, 'error']] as [$tenant, $domain, $type]) {
            try {
                $svc->siteLog($tenant, $domain, $type, 100);
                self::fail('domain tenant lain harus ditolak');
            } catch (HttpException $e) {
                self::assertSame(404, $e->status);
            }
        }
        try {
            $svc->siteLog(1, 10, '../../etc/passwd', 100);
            self::fail('jenis log harus divalidasi');
        } catch (HttpException $e) {
            self::assertSame(422, $e->status);
        }
    }
}
