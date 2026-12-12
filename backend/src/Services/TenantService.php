<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\HttpException;
use App\Provisioners\Contracts\DatabaseProvisioner;
use App\Provisioners\Contracts\DnsProvisioner;
use App\Provisioners\Contracts\TenantProvisioner;
use App\Provisioners\ProvisionException;
use App\Support\Plans;
use App\Support\ProvisioningLogger;
use PDO;

/**
 * Akun hosting (tenant) = user Linux di grup hostingusers + paket hosting.
 * slug = username Linux, mis. "sanutama" atau "u234421".
 */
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
            throw new HttpException(404, 'TENANT_NOT_FOUND', 'Akun hosting tidak ditemukan');
        }
        return $tenant;
    }

    /** Hitung pemakaian fitur tenant, mis. count($pdo, 'domains', 1). */
    public static function countOf(PDO $pdo, string $table, int $tenantId): int
    {
        $allowed = ['domains', 'tenant_databases', 'ftp_accounts'];
        if (!in_array($table, $allowed, true)) {
            throw new \InvalidArgumentException('tabel tidak dikenal');
        }
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM $table WHERE tenant_id = ?");
        $stmt->execute([$tenantId]);
        return (int) $stmt->fetchColumn();
    }

    /** @return list<array<string, mixed>> */
    public function all(?int $onlyTenantId = null): array
    {
        $sql = "SELECT t.*,
                  (SELECT COUNT(*) FROM domains d WHERE d.tenant_id = t.id) AS used_domains,
                  (SELECT COUNT(*) FROM tenant_databases b WHERE b.tenant_id = t.id) AS used_databases,
                  (SELECT COUNT(*) FROM ftp_accounts f WHERE f.tenant_id = t.id) AS used_ftp
                FROM tenants t";
        if ($onlyTenantId !== null) {
            $stmt = $this->pdo->prepare("$sql WHERE t.id = ? ORDER BY t.id");
            $stmt->execute([$onlyTenantId]);
            return $stmt->fetchAll();
        }
        return $this->pdo->query("$sql ORDER BY t.id")->fetchAll();
    }

    /** @return array<string, mixed> */
    public function find(int $id): array
    {
        $rows = $this->all($id);
        if ($rows === []) {
            throw new HttpException(404, 'TENANT_NOT_FOUND', 'Akun hosting tidak ditemukan');
        }
        return $rows[0];
    }

    /**
     * @param array{name: string, slug: string, plan: string} $data
     * @return array<string, mixed> data tenant + password Linux (ditampilkan sekali)
     */
    public function create(int $userId, array $data): array
    {
        $plan = Plans::get($data['plan']);
        $exists = $this->pdo->prepare('SELECT 1 FROM tenants WHERE slug = ?');
        $exists->execute([$data['slug']]);
        if ($exists->fetchColumn() !== false) {
            throw new HttpException(409, 'TENANT_EXISTS', 'Username akun sudah dipakai', ['field' => 'slug']);
        }

        $stmt = $this->pdo->prepare(
            "INSERT INTO tenants (name, slug, plan, disk_mb, max_domains, max_databases, max_ftp, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, 'provisioning')"
        );
        $stmt->execute([$data['name'], $data['slug'], $data['plan'], $plan['disk_mb'], $plan['max_domains'], $plan['max_databases'], $plan['max_ftp']]);
        $tenantId = (int) $this->pdo->lastInsertId();

        $password = DatabaseService::generatePassword();
        $logId = $this->logger->start($userId, $tenantId, 'tenant.create', $data['slug']);
        try {
            $output = $this->provisioner->createTenant($data['slug'], $password);
        } catch (ProvisionException $e) {
            $this->setStatus($tenantId, 'failed');
            $this->logger->fail($logId, $e->getMessage());
            throw new HttpException(502, 'PROVISION_FAILED', 'Gagal membuat akun di server: ' . $e->getMessage(), ['log_id' => $logId]);
        }

        $this->setStatus($tenantId, 'active');
        $this->logger->success($logId, $output);
        return $this->find($tenantId) + ['password' => $password];
    }

    /** Ganti paket (admin): batas baru disalin dari Plans. */
    public function changePlan(int $userId, int $tenantId, string $planKey): array
    {
        $tenant = $this->find($tenantId);
        $plan = Plans::get($planKey);
        $this->pdo->prepare('UPDATE tenants SET plan = ?, disk_mb = ?, max_domains = ?, max_databases = ?, max_ftp = ? WHERE id = ?')
            ->execute([$planKey, $plan['disk_mb'], $plan['max_domains'], $plan['max_databases'], $plan['max_ftp'], $tenantId]);
        $logId = $this->logger->start($userId, $tenantId, 'tenant.plan', $tenant['slug']);
        $this->logger->success($logId, "paket {$tenant['plan']} → $planKey");
        return $this->find($tenantId);
    }

    /** @return array{slug: string, password: string} password Linux baru (login Web Terminal) */
    public function resetPassword(int $userId, int $tenantId): array
    {
        $tenant = $this->find($tenantId);
        $password = DatabaseService::generatePassword();
        $logId = $this->logger->start($userId, $tenantId, 'tenant.reset_password', $tenant['slug']);
        try {
            $output = $this->provisioner->changePassword($tenant['slug'], $password);
        } catch (ProvisionException $e) {
            $this->logger->fail($logId, $e->getMessage());
            throw new HttpException(502, 'PROVISION_FAILED', 'Gagal mengganti password: ' . $e->getMessage(), ['log_id' => $logId]);
        }
        $this->logger->success($logId, $output);
        return ['slug' => $tenant['slug'], 'password' => $password];
    }

    /** @return array<string, mixed> */
    public function usage(int $tenantId): array
    {
        $tenant = $this->find($tenantId);
        try {
            $usage = $this->provisioner->usage($tenant['slug']);
        } catch (ProvisionException $e) {
            throw new HttpException(502, 'PROVISION_FAILED', 'Gagal membaca pemakaian: ' . $e->getMessage());
        }
        return $usage + [
            'disk_quota_bytes' => (int) $tenant['disk_mb'] * 1048576,
            'domains' => ['used' => (int) $tenant['used_domains'], 'max' => (int) $tenant['max_domains']],
            'databases' => ['used' => (int) $tenant['used_databases'], 'max' => (int) $tenant['max_databases']],
            'ftp' => ['used' => (int) $tenant['used_ftp'], 'max' => (int) $tenant['max_ftp']],
        ];
    }

    /**
     * Hapus tenant: database MariaDB dan record DNS dihapus di sini,
     * domain + akun FTP + user Linux dihapus oleh skrip catpanel-account-delete.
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
            throw new HttpException(502, 'PROVISION_FAILED', 'Gagal menghapus akun di server: ' . $e->getMessage(), ['log_id' => $logId]);
        }
        $this->pdo->prepare('DELETE FROM tenants WHERE id = ?')->execute([$tenantId]);
        $this->logger->success($logId, implode("\n", $notes));
    }

    private function setStatus(int $tenantId, string $status): void
    {
        $this->pdo->prepare('UPDATE tenants SET status = ? WHERE id = ?')->execute([$status, $tenantId]);
    }
}
