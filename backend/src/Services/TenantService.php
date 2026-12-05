<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\HttpException;
use App\Provisioners\Contracts\DatabaseProvisioner;
use App\Provisioners\Contracts\DnsProvisioner;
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
        private readonly ?DatabaseProvisioner $databases = null,
        private readonly ?DnsProvisioner $dns = null,
    ) {
    }

    /** Dipakai semua controller fitur untuk mengambil tenant dari {id}. */
    public static function findById(PDO $pdo, int $id): array
    {
        $stmt = $pdo->prepare('SELECT * FROM tenants WHERE id = ?');
        $stmt->execute([$id]);
        $tenant = $stmt->fetch();
        if ($tenant === false) {
            throw new HttpException(404, 'TENANT_NOT_FOUND', 'Tenant tidak ditemukan');
        }
        return $tenant;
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
        return self::findById($this->pdo, $id);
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

    /**
     * Hapus tenant: database MariaDB dan record DNS dihapus di sini,
     * domain + akun FTP + folder dihapus oleh skrip minihost-tenant-delete.
     */
    public function delete(int $userId, int $tenantId): void
    {
        $tenant = $this->find($tenantId);
        $logId = $this->logger->start($userId, $tenantId, 'tenant.delete', $tenant['slug']);
        try {
            $notes = [];
            if ($this->databases !== null) {
                $stmt = $this->pdo->prepare('SELECT db_name, db_user FROM tenant_databases WHERE tenant_id = ?');
                $stmt->execute([$tenantId]);
                foreach ($stmt->fetchAll() as $db) {
                    $notes[] = $this->databases->dropDatabase($db['db_name'], $db['db_user']);
                }
            }
            if ($this->dns !== null) {
                $stmt = $this->pdo->prepare('SELECT cf_record_id FROM dns_records WHERE tenant_id = ?');
                $stmt->execute([$tenantId]);
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $recordId) {
                    $this->dns->deleteRecord((string) $recordId);
                }
            }
            $notes[] = $this->provisioner->deleteTenant($tenant['slug']);
        } catch (ProvisionException $e) {
            $this->logger->fail($logId, $e->getMessage());
            throw new HttpException(502, 'PROVISION_FAILED', 'Gagal menghapus tenant di server: ' . $e->getMessage(), [
                'log_id' => $logId,
            ]);
        }
        // Domain, database, FTP, DNS di database panel ikut terhapus (ON DELETE CASCADE).
        // Baris log tetap ada (tenant_id menjadi NULL), target tetap berisi slug.
        $this->pdo->prepare('DELETE FROM tenants WHERE id = ?')->execute([$tenantId]);
        $this->logger->success($logId, implode("\n", $notes));
    }

    private function setStatus(int $tenantId, string $status): void
    {
        $this->pdo->prepare('UPDATE tenants SET status = ? WHERE id = ?')->execute([$status, $tenantId]);
    }
}
