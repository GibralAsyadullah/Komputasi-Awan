<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\HttpException;
use App\Provisioners\Contracts\DomainProvisioner;
use App\Provisioners\ProvisionException;
use App\Support\Plans;
use App\Support\ProvisioningLogger;
use PDO;

/**
 * Domain tenant: vhost Nginx (lewat skrip) lalu DNS otomatis.
 * Jika DNS gagal, vhost dibatalkan lagi (rollback) supaya data konsisten.
 */
final class DomainService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly DomainProvisioner $provisioner,
        private readonly DnsService $dns,
        private readonly ProvisioningLogger $logger,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function all(int $tenantId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT d.*, (SELECT COUNT(*) FROM dns_records r WHERE r.domain_id = d.id AND r.source = 'auto') AS dns_auto
             FROM domains d WHERE d.tenant_id = ? ORDER BY d.name"
        );
        $stmt->execute([$tenantId]);
        return array_map(static function (array $d): array {
            $d['ssl_enabled'] = (bool) $d['ssl_enabled'];
            $d['dns_auto'] = (int) $d['dns_auto'] > 0;
            return $d;
        }, $stmt->fetchAll());
    }

    /** Domain milik tenant (404 bila bukan miliknya). @return array<string, mixed> */
    public function find(int $tenantId, int $domainId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM domains WHERE id = ? AND tenant_id = ?');
        $stmt->execute([$domainId, $tenantId]);
        return $stmt->fetch() ?: throw new HttpException(404, 'DOMAIN_NOT_FOUND', 'Domain tidak ditemukan');
    }

    /**
     * Log website (error atau access) untuk domain milik tenant.
     *
     * @return array{domain: string, type: string, lines: int, content: string}
     */
    public function siteLog(int $tenantId, int $domainId, string $type, int $lines): array
    {
        $domain = $this->find($tenantId, $domainId);
        if (!in_array($type, ['error', 'access'], true)) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'type harus error atau access', ['field' => 'type']);
        }
        $lines = max(10, min(500, $lines));
        try {
            $content = $this->provisioner->tailLog((string) $this->slugOf($tenantId), (string) $domain['name'], $type, $lines);
        } catch (ProvisionException $e) {
            throw new HttpException(500, 'PROVISION_FAILED', 'Gagal membaca log: ' . $e->getMessage());
        }
        return ['domain' => (string) $domain['name'], 'type' => $type, 'lines' => $lines, 'content' => $content];
    }

    private function slugOf(int $tenantId): string
    {
        $stmt = $this->pdo->prepare('SELECT slug FROM tenants WHERE id = ?');
        $stmt->execute([$tenantId]);
        return (string) $stmt->fetchColumn();
    }

    /**
     * @param array<string, mixed> $tenant
     * @return array{domain: array<string, mixed>, dns: array{status: string, message: string}}
     */
    public function create(int $userId, array $tenant, string $domain, string $documentRoot): array
    {
        $tenantId = (int) $tenant['id'];
        $exists = $this->pdo->prepare('SELECT 1 FROM domains WHERE name = ?');
        $exists->execute([$domain]);
        if ($exists->fetchColumn() !== false) {
            throw new HttpException(409, 'DOMAIN_EXISTS', 'Domain sudah terdaftar', ['field' => 'domain']);
        }

        Plans::assertBelow(TenantService::countOf($this->pdo, 'domains', $tenantId), (int) $tenant['max_domains'], 'domain', 'Upgrade paket atau beli topping Domain tambahan untuk menambah.');

        $logId = $this->logger->start($userId, $tenantId, 'domain.create', $domain);
        try {
            $output = $this->provisioner->addDomain($tenant['slug'], $domain, $documentRoot);
        } catch (ProvisionException $e) {
            $this->logger->fail($logId, $e->getMessage());
            throw new HttpException(500, 'PROVISION_FAILED', 'Gagal membuat domain: ' . $e->getMessage(), ['log_id' => $logId]);
        }
        $this->pdo->prepare('INSERT INTO domains (tenant_id, name, document_root) VALUES (?, ?, ?)')
            ->execute([$tenantId, $domain, $documentRoot]);
        $domainId = (int) $this->pdo->lastInsertId();
        $this->logger->success($logId, $output);

        try {
            $dns = $this->dns->createAutoForDomain($userId, $tenantId, $domainId, $domain);
        } catch (HttpException $e) {
            // Rollback: domain tanpa DNS tidak bisa diakses, jadi batalkan vhost-nya.
            $rollbackLog = $this->logger->start($userId, $tenantId, 'domain.rollback', $domain);
            try {
                $this->provisioner->removeDomain($tenant['slug'], $domain);
                $this->pdo->prepare('DELETE FROM domains WHERE id = ?')->execute([$domainId]);
                $this->logger->success($rollbackLog, 'vhost dibatalkan karena DNS gagal');
            } catch (ProvisionException $rollbackError) {
                $this->logger->fail($rollbackLog, $rollbackError->getMessage());
            }
            throw $e;
        }

        $all = array_values(array_filter($this->all($tenantId), static fn (array $d): bool => $d['id'] === $domainId));
        return ['domain' => $all[0], 'dns' => $dns];
    }

    /** @param array<string, mixed> $tenant */
    public function delete(int $userId, array $tenant, int $domainId): void
    {
        $stmt = $this->pdo->prepare('SELECT * FROM domains WHERE id = ? AND tenant_id = ?');
        $stmt->execute([$domainId, $tenant['id']]);
        $domain = $stmt->fetch();
        if ($domain === false) {
            throw new HttpException(404, 'DOMAIN_NOT_FOUND', 'Domain tidak ditemukan');
        }

        $logId = $this->logger->start($userId, (int) $tenant['id'], 'domain.delete', $domain['name']);
        try {
            $dnsCount = $this->dns->deleteForDomain($domainId);
            $output = $this->provisioner->removeDomain($tenant['slug'], $domain['name']);
        } catch (ProvisionException $e) {
            $this->logger->fail($logId, $e->getMessage());
            throw new HttpException(500, 'PROVISION_FAILED', 'Gagal menghapus domain: ' . $e->getMessage(), ['log_id' => $logId]);
        }
        $this->pdo->prepare('DELETE FROM domains WHERE id = ?')->execute([$domainId]);
        $this->logger->success($logId, trim("$output\n$dnsCount record DNS otomatis dihapus"));
    }
}
