<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\HttpException;
use App\Provisioners\Contracts\TenantProvisioner;
use App\Provisioners\ProvisionException;
use App\Support\ProvisioningLogger;
use PDO;

final class TenantService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly TenantProvisioner $provisioner,
        private readonly ProvisioningLogger $logger,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function all(?int $onlyTenantId = null): array
    {
        if ($onlyTenantId !== null) {
            $stmt = $this->pdo->prepare('SELECT * FROM tenants WHERE id = ? ORDER BY id');
            $stmt->execute([$onlyTenantId]);
            return $stmt->fetchAll();
        }
        return $this->pdo->query('SELECT * FROM tenants ORDER BY id')->fetchAll();
    }

    /** @return array<string, mixed> */
    public function find(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM tenants WHERE id = ?');
        $stmt->execute([$id]);
        $tenant = $stmt->fetch();
        if ($tenant === false) {
            throw new HttpException(404, 'TENANT_NOT_FOUND', 'Tenant tidak ditemukan');
        }
        return $tenant;
    }

    /**
     * @param array{name: string, slug: string, cpu_percent: int, mem_mb: int, disk_mb: int} $data
     * @return array<string, mixed>
     */
    public function create(int $userId, array $data): array
    {
        $exists = $this->pdo->prepare('SELECT 1 FROM tenants WHERE slug = ?');
        $exists->execute([$data['slug']]);
        if ($exists->fetchColumn() !== false) {
            throw new HttpException(409, 'TENANT_EXISTS', 'Slug tenant sudah dipakai', ['field' => 'slug']);
        }

        $stmt = $this->pdo->prepare(
            "INSERT INTO tenants (name, slug, cpu_percent, mem_mb, disk_mb, status)
             VALUES (?, ?, ?, ?, ?, 'provisioning')"
        );
        $stmt->execute([$data['name'], $data['slug'], $data['cpu_percent'], $data['mem_mb'], $data['disk_mb']]);
        $tenantId = (int) $this->pdo->lastInsertId();

        $logId = $this->logger->start($userId, $tenantId, 'tenant.create', $data['slug']);
        try {
            $output = $this->provisioner->createTenant(
                $data['slug'],
                $data['cpu_percent'],
                $data['mem_mb'],
                $data['disk_mb'],
            );
        } catch (ProvisionException $e) {
            $this->setStatus($tenantId, 'failed');
            $this->logger->fail($logId, $e->getMessage());
            throw new HttpException(502, 'PROVISION_FAILED', 'Gagal membuat tenant di server: ' . $e->getMessage(), [
                'log_id' => $logId,
            ]);
        }

        $this->setStatus($tenantId, 'active');
        $this->logger->success($logId, $output);
        return $this->find($tenantId);
    }

    public function delete(int $userId, int $tenantId): void
    {
        $tenant = $this->find($tenantId);
        $logId = $this->logger->start($userId, $tenantId, 'tenant.delete', $tenant['slug']);
        try {
            $output = $this->provisioner->deleteTenant($tenant['slug']);
        } catch (ProvisionException $e) {
            $this->logger->fail($logId, $e->getMessage());
            throw new HttpException(502, 'PROVISION_FAILED', 'Gagal menghapus tenant di server: ' . $e->getMessage(), [
                'log_id' => $logId,
            ]);
        }
        // Baris log tetap ada (tenant_id menjadi NULL lewat foreign key), target tetap berisi slug.
        $this->pdo->prepare('DELETE FROM tenants WHERE id = ?')->execute([$tenantId]);
        $this->logger->success($logId, $output);
    }

    private function setStatus(int $tenantId, string $status): void
    {
        $this->pdo->prepare('UPDATE tenants SET status = ? WHERE id = ?')->execute([$status, $tenantId]);
    }
}
