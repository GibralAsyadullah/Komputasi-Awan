<?php

declare(strict_types=1);

namespace Tests;

use App\Http\HttpException;
use App\Http\Request;
use App\Middleware\TenantAccess;
use PDO;
use PHPUnit\Framework\TestCase;

final class TenantAccessTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = TestDatabase::create();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug, owner_id, plan, status) VALUES (10, 'Toko Budi', 'tokobudi', 2, 'starter', 'active')");
        $this->pdo->exec("INSERT INTO tenants (id, name, slug, owner_id, plan, status) VALUES (11, 'Toko Mati', 'tokomati', 2, 'starter', 'suspended')");
    }

    private function request(int $userId, string $role, string $method = 'GET', string $path = '/api/v1/tenants/10/files', ?int $legacy = null): Request
    {
        $request = new Request($method, $path);
        $request->user = ['id' => $userId, 'role' => $role, 'tenant_id' => $legacy];
        return $request;
    }

    private function denied(Request $request, int $tenantId, string $code): void
    {
        try {
            TenantAccess::check($request, $tenantId, $this->pdo);
            self::fail("harus ditolak: $code");
        } catch (HttpException $e) {
            self::assertSame($code, $e->errorCode);
        }
    }

    public function testOwnerAdminAndLegacyAllowed(): void
    {
        TenantAccess::check($this->request(2, 'customer'), 10, $this->pdo);
        TenantAccess::check($this->request(1, 'admin'), 10, $this->pdo);
        TenantAccess::check($this->request(3, 'customer', 'GET', '/x', 10), 10, $this->pdo);   // tautan lama users.tenant_id
        self::assertTrue(true);
    }

    public function testOtherCustomerDenied(): void
    {
        $this->denied($this->request(3, 'customer'), 10, 'FORBIDDEN');
        $this->denied($this->request(3, 'customer'), 999, 'FORBIDDEN');
    }

    public function testSuspendedIsReadOnlyExceptRenew(): void
    {
        TenantAccess::check($this->request(2, 'customer', 'GET', '/api/v1/tenants/11/files'), 11, $this->pdo);
        TenantAccess::check($this->request(2, 'customer', 'POST', '/api/v1/tenants/11/renew'), 11, $this->pdo);
        $this->denied($this->request(2, 'customer', 'POST', '/api/v1/tenants/11/files/upload'), 11, 'TENANT_SUSPENDED');
        TenantAccess::check($this->request(1, 'admin', 'POST', '/api/v1/tenants/11/files/upload'), 11, $this->pdo);
    }
}
