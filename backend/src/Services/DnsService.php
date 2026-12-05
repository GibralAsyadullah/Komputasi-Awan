<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\HttpException;
use App\Provisioners\Contracts\DnsProvisioner;
use App\Provisioners\ProvisionException;
use App\Support\ProvisioningLogger;
use App\Support\Validator;
use PDO;

/**
 * Record DNS milik tenant (Cloudflare).
 * - otomatis: CNAME domain → Cloudflare Tunnel saat domain ditambahkan
 * - manual  : A, AAAA, CNAME, TXT, MX untuk domain milik tenant
 */
final class DnsService
{
    public const TYPES = ['A', 'AAAA', 'CNAME', 'TXT', 'MX'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly DnsProvisioner $provisioner,
        private readonly ProvisioningLogger $logger,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function all(int $tenantId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT r.*, d.name AS domain_name FROM dns_records r
             LEFT JOIN domains d ON d.id = r.domain_id
             WHERE r.tenant_id = ? ORDER BY r.name, r.type, r.id'
        );
        $stmt->execute([$tenantId]);
        return array_map(static function (array $r): array {
            $r['proxied'] = (bool) $r['proxied'];
            return $r;
        }, $stmt->fetchAll());
    }

    /**
     * @param array<string, mixed> $tenant
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createManual(int $userId, array $tenant, array $input): array
    {
        $type = Validator::oneOf(strtoupper((string) ($input['type'] ?? '')), 'type', self::TYPES);
        $name = Validator::domain($input['name'] ?? null, 'name');
        $this->assertOwnedName((int) $tenant['id'], $name);
        $content = $this->validateContent($type, $input['content'] ?? null);
        $ttl = ($input['ttl'] ?? 1) === 1 || ($input['ttl'] ?? null) === '1'
            ? 1 : Validator::intRange($input['ttl'] ?? null, 'ttl', 60, 86400, 1);
        $proxied = in_array($type, ['A', 'AAAA', 'CNAME'], true) && Validator::bool($input['proxied'] ?? null);
        $priority = $type === 'MX' ? Validator::intRange($input['priority'] ?? null, 'priority', 0, 65535, 10) : null;

        return $this->create($userId, (int) $tenant['id'], null, $type, $name, $content, $ttl, $proxied, $priority, 'manual');
    }

    /**
     * Dipanggil DomainService setelah vhost dibuat.
     * @return array{status: string, message: string}
     */
    public function createAutoForDomain(int $userId, int $tenantId, int $domainId, string $domain): array
    {
        if (!$this->provisioner->isConfigured()) {
            return ['status' => 'skipped', 'message' => 'Cloudflare belum dikonfigurasi, atur DNS secara manual'];
        }
        if (!$this->inZone($domain)) {
            return ['status' => 'skipped', 'message' => "Domain di luar zona {$this->provisioner->zoneName()}, atur DNS secara manual"];
        }
        $record = $this->create($userId, $tenantId, $domainId, 'CNAME', $domain, $this->provisioner->tunnelTarget(), 1, true, null, 'auto');
        return ['status' => 'created', 'message' => "CNAME $domain → {$record['content']}"];
    }

    /** @param array<string, mixed> $tenant */
    public function delete(int $userId, array $tenant, int $recordId): void
    {
        $record = $this->find((int) $tenant['id'], $recordId);
        $logId = $this->logger->start($userId, (int) $tenant['id'], 'dns.delete', "{$record['type']} {$record['name']}");
        try {
            $this->provisioner->deleteRecord((string) $record['cf_record_id']);
        } catch (ProvisionException $e) {
            $this->logger->fail($logId, $e->getMessage());
            throw new HttpException(502, 'PROVISION_FAILED', 'Gagal menghapus record DNS: ' . $e->getMessage(), ['log_id' => $logId]);
        }
        $this->pdo->prepare('DELETE FROM dns_records WHERE id = ?')->execute([$recordId]);
        $this->logger->success($logId, "record {$record['type']} {$record['name']} dihapus");
    }

    /** Hapus semua record otomatis milik satu domain (dipanggil saat domain dihapus). */
    public function deleteForDomain(int $domainId): int
    {
        $stmt = $this->pdo->prepare('SELECT id, cf_record_id FROM dns_records WHERE domain_id = ?');
        $stmt->execute([$domainId]);
        $count = 0;
        foreach ($stmt->fetchAll() as $record) {
            $this->provisioner->deleteRecord((string) $record['cf_record_id']);
            $this->pdo->prepare('DELETE FROM dns_records WHERE id = ?')->execute([$record['id']]);
            $count++;
        }
        return $count;
    }

    /** @return array<string, mixed> */
    private function create(
        int $userId,
        int $tenantId,
        ?int $domainId,
        string $type,
        string $name,
        string $content,
        int $ttl,
        bool $proxied,
        ?int $priority,
        string $source,
    ): array {
        $logId = $this->logger->start($userId, $tenantId, 'dns.create', "$type $name");
        try {
            $cfId = $this->provisioner->createRecord($type, $name, $content, $ttl, $proxied, $priority);
        } catch (ProvisionException $e) {
            $this->logger->fail($logId, $e->getMessage());
            throw new HttpException(502, 'PROVISION_FAILED', 'Gagal membuat record DNS: ' . $e->getMessage(), ['log_id' => $logId]);
        }
        $this->pdo->prepare(
            'INSERT INTO dns_records (tenant_id, domain_id, cf_record_id, type, name, content, ttl, proxied, priority, source)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$tenantId, $domainId, $cfId, $type, $name, $content, $ttl, (int) $proxied, $priority, $source]);
        $recordId = (int) $this->pdo->lastInsertId(); // ambil SEBELUM query lain
        $this->logger->success($logId, "$type $name → $content ($source)");
        return $this->find($tenantId, $recordId);
    }

    /** @return array<string, mixed> */
    private function find(int $tenantId, int $recordId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM dns_records WHERE id = ? AND tenant_id = ?');
        $stmt->execute([$recordId, $tenantId]);
        $record = $stmt->fetch();
        if ($record === false) {
            throw new HttpException(404, 'DNS_RECORD_NOT_FOUND', 'Record DNS tidak ditemukan');
        }
        $record['proxied'] = (bool) $record['proxied'];
        return $record;
    }

    /** Nama record harus domain milik tenant atau subdomainnya, dan berada di zona Cloudflare. */
    private function assertOwnedName(int $tenantId, string $name): void
    {
        $stmt = $this->pdo->prepare('SELECT name FROM domains WHERE tenant_id = ?');
        $stmt->execute([$tenantId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $domain) {
            if ($name === $domain || str_ends_with($name, ".$domain")) {
                if (!$this->inZone($name)) {
                    throw new HttpException(422, 'VALIDATION_ERROR', "Nama harus di dalam zona {$this->provisioner->zoneName()}", ['field' => 'name']);
                }
                return;
            }
        }
        throw new HttpException(422, 'VALIDATION_ERROR', 'Nama record harus domain milik tenant ini (tambahkan dulu di menu Domain)', ['field' => 'name']);
    }

    private function inZone(string $name): bool
    {
        $zone = $this->provisioner->zoneName();
        return $zone === null || $name === $zone || str_ends_with($name, ".$zone");
    }

    private function validateContent(string $type, mixed $content): string
    {
        $content = is_string($content) ? trim($content) : '';
        $ok = match ($type) {
            'A' => filter_var($content, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false,
            'AAAA' => filter_var($content, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false,
            'CNAME', 'MX' => strlen($content) <= 253 && preg_match(Validator::DOMAIN, strtolower($content)) === 1,
            'TXT' => $content !== '' && strlen($content) <= 2048 && preg_match('/^[\x20-\x7E]+$/', $content) === 1,
        };
        if (!$ok) {
            throw new HttpException(422, 'VALIDATION_ERROR', "Isi record $type tidak valid", ['field' => 'content']);
        }
        return in_array($type, ['CNAME', 'MX'], true) ? strtolower($content) : $content;
    }
}
