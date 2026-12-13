<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\OrderController;
use App\Http\HttpException;
use App\Http\Request;
use App\Provisioners\DryRun\DryRunDnsProvisioner;
use App\Provisioners\DryRun\DryRunDomainProvisioner;
use App\Provisioners\DryRun\DryRunTenantProvisioner;
use App\Services\DnsService;
use App\Services\DomainService;
use App\Services\OrderService;
use App\Services\TenantService;
use App\Support\ProvisioningLogger;
use PDO;
use PHPUnit\Framework\TestCase;

final class OrderServiceTest extends TestCase
{
    private PDO $pdo;
    private OrderService $orders;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->sqliteCreateFunction('NOW', static fn (): string => date('Y-m-d H:i:s'), 0);
        $this->pdo->exec("CREATE TABLE tenants (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, slug TEXT UNIQUE, plan TEXT,
            disk_mb INT, max_domains INT, max_databases INT, max_ftp INT, status TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
        $this->pdo->exec("CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT UNIQUE, email TEXT UNIQUE,
            password_hash TEXT, role TEXT, tenant_id INT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
        $this->pdo->exec("CREATE TABLE domains (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INT, name TEXT UNIQUE, document_root TEXT,
            ssl_enabled INT DEFAULT 0, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
        $this->pdo->exec("CREATE TABLE dns_records (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INT, domain_id INT, cf_record_id TEXT,
            type TEXT, name TEXT, content TEXT, ttl INT, proxied INT, priority INT, source TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
        $this->pdo->exec('CREATE TABLE tenant_databases (id INTEGER PRIMARY KEY, tenant_id INT)');
        $this->pdo->exec('CREATE TABLE ftp_accounts (id INTEGER PRIMARY KEY, tenant_id INT)');
        $this->pdo->exec("CREATE TABLE provisioning_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, tenant_id INT, action TEXT,
            target TEXT, status TEXT, message TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT)");
        $this->pdo->exec("CREATE TABLE orders (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, email TEXT, phone TEXT, plan TEXT,
            slug TEXT, note TEXT, status TEXT DEFAULT 'pending', tenant_id INT, handled_by INT, ip TEXT,
            created_at TEXT DEFAULT (datetime('now', 'localtime')), handled_at TEXT)");
        $this->pdo->exec("INSERT INTO users (username, password_hash, role) VALUES ('admin', 'x', 'admin')");

        $logger = new ProvisioningLogger($this->pdo);
        $domains = new DomainService($this->pdo, new DryRunDomainProvisioner(), new DnsService($this->pdo, new DryRunDnsProvisioner(), $logger), $logger);
        $this->orders = new OrderService($this->pdo, new TenantService($this->pdo, new DryRunTenantProvisioner(), $logger), $logger, $domains, 'cat-server.my.id');
    }

    protected function tearDown(): void
    {
        (new DryRunTenantProvisioner())->deleteTenant('tokobudi');
    }

    private function data(string $slug = 'tokobudi'): array
    {
        return ['name' => 'Budi Santoso', 'email' => 'budi@example.com', 'phone' => '081234567890',
            'plan' => 'starter', 'slug' => $slug, 'note' => null];
    }

    public function testApproveCreatesTenantAndCustomerLogin(): void
    {
        $order = $this->orders->submit($this->data(), '203.0.113.5');
        self::assertSame('pending', $order['status']);

        $result = $this->orders->approve(1, $order['id']);
        self::assertSame('tokobudi', $result['username']);
        self::assertNotEmpty($result['password']);

        $user = $this->pdo->query("SELECT * FROM users WHERE username = 'tokobudi'")->fetch();
        self::assertSame('customer', $user['role']);
        self::assertSame($result['tenant_id'], (int) $user['tenant_id']);
        self::assertTrue(password_verify($result['password'], $user['password_hash']));
        self::assertSame('approved', $this->orders->all()[0]['status']);
        self::assertSame('https://tokobudi.cat-server.my.id', $result['website']);
        self::assertSame('tokobudi.cat-server.my.id', $this->pdo->query('SELECT name FROM domains')->fetchColumn());
    }

    public function testCannotApproveTwice(): void
    {
        $order = $this->orders->submit($this->data(), null);
        $this->orders->approve(1, $order['id']);
        $this->expectException(HttpException::class);
        $this->orders->approve(1, $order['id']);
    }

    public function testSlugAlreadyPendingIsRejected(): void
    {
        $this->orders->submit($this->data(), null);
        try {
            $this->orders->submit($this->data(), null);
            self::fail('harus ditolak');
        } catch (HttpException $e) {
            self::assertSame('SLUG_TAKEN', $e->errorCode);
        }
    }

    public function testSlugUsedByPanelLoginIsRejected(): void
    {
        $this->pdo->exec("INSERT INTO users (username, password_hash, role) VALUES ('sitiweb', 'x', 'customer')");
        $this->expectException(HttpException::class);
        $this->orders->submit($this->data('sitiweb'), null);
    }

    public function testRateLimitPerIp(): void
    {
        for ($i = 0; $i < OrderService::MAX_PER_HOUR; $i++) {
            $this->orders->submit($this->data("toko$i"), '198.51.100.7');
        }
        try {
            $this->orders->submit($this->data('tokolagi'), '198.51.100.7');
            self::fail('harus dibatasi');
        } catch (HttpException $e) {
            self::assertSame(429, $e->status);
        }
    }

    public function testRejectMarksOrder(): void
    {
        $order = $this->orders->submit($this->data(), null);
        $this->orders->reject(1, $order['id']);
        self::assertSame('rejected', $this->orders->all('rejected')[0]['status']);
    }

    public function testValidationRejectsUtamaPlanAndBadPhone(): void
    {
        $make = fn (array $over) => new Request('POST', '/api/v1/orders', [], ['content-type' => 'application/json'],
            (string) json_encode($over + ['name' => 'Budi', 'email' => 'b@example.com', 'phone' => '081234567890', 'plan' => 'starter', 'slug' => 'tokobudi']));

        self::assertSame('6281234567890', OrderController::validate($make(['phone' => '62 812-3456-7890']))['phone']);
        foreach ([['plan' => 'utama'], ['phone' => '12345'], ['email' => 'bukan-email'], ['slug' => 'Toko Budi']] as $bad) {
            try {
                OrderController::validate($make($bad));
                self::fail('harus gagal: ' . json_encode($bad));
            } catch (HttpException $e) {
                self::assertSame(422, $e->status);
            }
        }
    }
}
