<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\HttpException;
use App\Provisioners\Contracts\DatabaseProvisioner;
use App\Provisioners\Contracts\DnsProvisioner;
use App\Provisioners\Contracts\TenantProvisioner;
use App\Provisioners\ProvisionException;
use App\Support\PhpVersions;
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

    private const SELECT = "SELECT t.*,
                  (SELECT COUNT(*) FROM domains d WHERE d.tenant_id = t.id) AS used_domains,
                  (SELECT COUNT(*) FROM tenant_databases b WHERE b.tenant_id = t.id) AS used_databases,
                  (SELECT COUNT(*) FROM ftp_accounts f WHERE f.tenant_id = t.id) AS used_ftp,
                  (SELECT COALESCE(u.full_name, u.username) FROM users u WHERE u.id = t.owner_id) AS owner_name
                FROM tenants t";

    /** @return list<array<string, mixed>> */
    public function all(?int $onlyTenantId = null): array
    {
        if ($onlyTenantId !== null) {
            $stmt = $this->pdo->prepare(self::SELECT . ' WHERE t.id = ? ORDER BY t.id');
            $stmt->execute([$onlyTenantId]);
            return $stmt->fetchAll();
        }
        return $this->pdo->query(self::SELECT . ' ORDER BY t.id')->fetchAll();
    }

    /**
     * Layanan milik seorang pelanggan (tenants.owner_id) ditambah tautan lama users.tenant_id.
     * @return list<array<string, mixed>>
     */
    public function forUser(int $userId, ?int $legacyTenantId = null): array
    {
        $stmt = $this->pdo->prepare(self::SELECT . ' WHERE t.owner_id = ? OR t.id = ? ORDER BY t.id');
        $stmt->execute([$userId, $legacyTenantId ?? 0]);
        return $stmt->fetchAll();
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
     * @param array{name: string, slug: string, plan: string, owner_id?: ?int, expires_at?: ?string} $data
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
            "INSERT INTO tenants (name, slug, owner_id, plan, disk_mb, max_domains, max_databases, max_ftp, expires_at, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'provisioning')"
        );
        $stmt->execute([$data['name'], $data['slug'], $data['owner_id'] ?? null, $data['plan'], $plan['disk_mb'], $plan['max_domains'],
            $plan['max_databases'], $plan['max_ftp'], $data['expires_at'] ?? null]);
        $tenantId = (int) $this->pdo->lastInsertId();

        $password = DatabaseService::generatePassword();
        $logId = $this->logger->start($userId, $tenantId, 'tenant.create', $data['slug']);
        try {
            $output = $this->provisioner->createTenant($data['slug'], $password);
        } catch (ProvisionException $e) {
            $this->setStatus($tenantId, 'failed');
            $this->logger->fail($logId, $e->getMessage());
            throw new HttpException(500, 'PROVISION_FAILED', 'Gagal membuat akun di server: ' . $e->getMessage(), ['log_id' => $logId]);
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
        // Batas total = batas paket + topping yang sedang aktif (topping tidak hilang saat ganti paket).
        $limits = ['disk_mb' => $plan['disk_mb'], 'max_domains' => $plan['max_domains'], 'max_databases' => $plan['max_databases'], 'max_ftp' => $plan['max_ftp']];
        foreach (Plans::ADDONS as $a) {
            $limits[$a['limit']] += (int) ($tenant[$a['column']] ?? 0) * $a['step'];
        }
        $this->pdo->prepare('UPDATE tenants SET plan = ?, disk_mb = ?, max_domains = ?, max_databases = ?, max_ftp = ? WHERE id = ?')
            ->execute([$planKey, $limits['disk_mb'], $limits['max_domains'], $limits['max_databases'], $limits['max_ftp'], $tenantId]);
        $logId = $this->logger->start($userId, $tenantId, 'tenant.plan', $tenant['slug']);
        $this->logger->success($logId, "paket {$tenant['plan']} → $planKey");
        return $this->find($tenantId);
    }

    /** Tambahkan $qty unit topping setelah pembayarannya dikonfirmasi. @return array<string, mixed> */
    public function applyAddon(int $userId, int $tenantId, string $kind, int $qty): array
    {
        $addon = Plans::addon($kind);
        $tenant = $this->find($tenantId);
        $current = (int) $tenant[$addon['column']];
        if ($qty < 1 || $current + $qty > $addon['max_qty']) {
            throw new HttpException(409, 'ADDON_LIMIT', "Topping {$addon['label']} maksimal {$addon['max_qty']} per layanan (sekarang $current)");
        }
        $this->pdo->prepare("UPDATE tenants SET {$addon['column']} = {$addon['column']} + ?, {$addon['limit']} = {$addon['limit']} + ? WHERE id = ?")
            ->execute([$qty, $qty * $addon['step'], $tenantId]);
        $logId = $this->logger->start($userId, $tenantId, 'tenant.addon', $tenant['slug']);
        $this->logger->success($logId, sprintf('%s +%d (jadi %d)', $addon['label'], $qty, $current + $qty));
        return $this->find($tenantId);
    }

    /**
     * Kurangi topping ke jumlah $newQty (tanpa pengembalian dana). Ditolak bila jumlah yang sudah dipakai
     * melebihi batas baru, supaya data pelanggan tidak ikut terpotong.
     *
     * @return array<string, mixed>
     */
    public function reduceAddon(int $userId, int $tenantId, string $kind, int $newQty): array
    {
        $addon = Plans::addon($kind);
        $tenant = $this->find($tenantId);
        $current = (int) $tenant[$addon['column']];
        if ($newQty < 0 || $newQty >= $current) {
            throw new HttpException(422, 'VALIDATION_ERROR', "Jumlah baru harus antara 0 dan " . ($current - 1), ['field' => 'quantity']);
        }
        $newLimit = (int) $tenant[$addon['limit']] - ($current - $newQty) * $addon['step'];
        if ($addon['table'] !== null) {
            $used = self::countOf($this->pdo, $addon['table'], $tenantId);
            if ($used > $newLimit) {
                throw new HttpException(409, 'ADDON_IN_USE', "Masih ada $used {$addon['unit']} terpakai, batas baru hanya $newLimit. Hapus dulu {$addon['unit']} yang tidak dipakai.");
            }
        }
        $this->pdo->prepare("UPDATE tenants SET {$addon['column']} = ?, {$addon['limit']} = ? WHERE id = ?")->execute([$newQty, $newLimit, $tenantId]);
        $logId = $this->logger->start($userId, $tenantId, 'tenant.addon', $tenant['slug']);
        $this->logger->success($logId, sprintf('%s dikurangi %d → %d', $addon['label'], $current, $newQty));
        return $this->find($tenantId);
    }

    /** @return array{slug: string, password: string} password Linux baru (login Web Terminal) */
    /** Ubah nama tampilan layanan (slug/username Linux tidak berubah). */
    public function rename(int $userId, int $tenantId, string $name): array
    {
        $tenant = $this->find($tenantId);
        $this->pdo->prepare('UPDATE tenants SET name = ? WHERE id = ?')->execute([$name, $tenantId]);
        $logId = $this->logger->start($userId, $tenantId, 'tenant.rename', $tenant['slug']);
        $this->logger->success($logId, "nama \"{$tenant['name']}\" → \"$name\"");
        return $this->find($tenantId);
    }

    /** Ganti versi PHP seluruh website akun. Skrip di server mengubah vhost dan mengembalikannya bila OpenLiteSpeed gagal. @return array<string, mixed> */
    public function setPhpVersion(int $userId, int $tenantId, string $version): array
    {
        $version = PhpVersions::validate($version);
        $tenant = $this->find($tenantId);
        if ($tenant['status'] !== 'active') {
            throw new HttpException(409, 'TENANT_NOT_ACTIVE', 'Versi PHP hanya bisa diganti pada layanan yang aktif');
        }
        $old = (string) ($tenant['php_version'] ?? PhpVersions::DEFAULT);
        if ($old === $version) {
            return $tenant;
        }
        $logId = $this->logger->start($userId, $tenantId, 'tenant.php_version', $tenant['slug']);
        try {
            $output = $this->provisioner->setPhpVersion($tenant['slug'], PhpVersions::code($version));
        } catch (ProvisionException $e) {
            $this->logger->fail($logId, $e->getMessage());
            throw new HttpException(500, 'PROVISION_FAILED', 'Gagal mengganti versi PHP: ' . $e->getMessage(), ['log_id' => $logId]);
        }
        $this->pdo->prepare('UPDATE tenants SET php_version = ? WHERE id = ?')->execute([$version, $tenantId]);
        $this->logger->success($logId, "PHP $old → $version. $output");
        return $this->find($tenantId);
    }

    /** Tandai akun internal/demo: tidak dihitung dalam pendapatan dan ringkasan langganan. @return array<string, mixed> */
    public function setInternal(int $userId, int $tenantId, bool $internal): array
    {
        $tenant = $this->find($tenantId);
        $this->pdo->prepare('UPDATE tenants SET internal = ? WHERE id = ?')->execute([$internal ? 1 : 0, $tenantId]);
        $logId = $this->logger->start($userId, $tenantId, 'tenant.internal', $tenant['slug']);
        $this->logger->success($logId, $internal ? 'ditandai akun internal/demo (tidak dihitung sebagai pendapatan)' : 'dikembalikan sebagai akun pelanggan');
        return $this->find($tenantId);
    }

    /**
     * Password Linux (login Web Terminal). $chosen = pilihan pemilik (kosong = dibuat acak dan ditampilkan sekali).
     *
     * @return array{slug: string, password: ?string} password null bila memakai pilihan sendiri
     */
    public function resetPassword(int $userId, int $tenantId, ?string $chosen = null): array
    {
        $tenant = $this->find($tenantId);
        $chosen = DatabaseService::chosenPassword($chosen);
        if ($chosen !== null && str_contains($chosen, ':')) {
            throw new HttpException(422, 'VALIDATION_ERROR', "Password terminal tidak boleh mengandung ':'", ['field' => 'password']);
        }
        $password = $chosen ?? DatabaseService::generatePassword();
        $logId = $this->logger->start($userId, $tenantId, 'tenant.reset_password', $tenant['slug']);
        try {
            $output = $this->provisioner->changePassword($tenant['slug'], $password);
        } catch (ProvisionException $e) {
            $this->logger->fail($logId, $e->getMessage());
            throw new HttpException(500, 'PROVISION_FAILED', 'Gagal mengganti password: ' . $e->getMessage(), ['log_id' => $logId]);
        }
        $this->logger->success($logId, $output . ($chosen === null ? '' : ' (password pilihan pemilik)'));
        return ['slug' => $tenant['slug'], 'password' => $chosen === null ? $password : null];
    }

    /** @return array<string, mixed> */
    public function usage(int $tenantId): array
    {
        $tenant = $this->find($tenantId);
        try {
            $usage = $this->provisioner->usage($tenant['slug']);
        } catch (ProvisionException $e) {
            throw new HttpException(500, 'PROVISION_FAILED', 'Gagal membaca pemakaian: ' . $e->getMessage());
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
            throw new HttpException(500, 'PROVISION_FAILED', 'Gagal menghapus akun di server: ' . $e->getMessage(), ['log_id' => $logId]);
        }
        $this->pdo->prepare('DELETE FROM tenants WHERE id = ?')->execute([$tenantId]);
        $this->logger->success($logId, implode("\n", $notes));
    }

    /** Tangguhkan layanan. $userId null = proses otomatis (jadwal harian). */
    public function suspend(?int $userId, int $tenantId): array
    {
        $tenant = $this->find($tenantId);
        if ($tenant['status'] === 'suspended') {
            return $tenant;
        }
        $logId = $this->logger->start($userId, $tenantId, 'tenant.suspend', $tenant['slug']);
        try {
            $output = $this->provisioner->suspendTenant($tenant['slug']);
        } catch (ProvisionException $e) {
            $this->logger->fail($logId, $e->getMessage());
            throw new HttpException(500, 'PROVISION_FAILED', 'Gagal menangguhkan akun: ' . $e->getMessage(), ['log_id' => $logId]);
        }
        $this->setStatus($tenantId, 'suspended');
        $this->logger->success($logId, $output);
        return $this->find($tenantId);
    }

    public function unsuspend(?int $userId, int $tenantId): array
    {
        $tenant = $this->find($tenantId);
        if ($tenant['status'] !== 'suspended') {
            return $tenant;
        }
        $logId = $this->logger->start($userId, $tenantId, 'tenant.unsuspend', $tenant['slug']);
        try {
            $output = $this->provisioner->unsuspendTenant($tenant['slug']);
        } catch (ProvisionException $e) {
            $this->logger->fail($logId, $e->getMessage());
            throw new HttpException(500, 'PROVISION_FAILED', 'Gagal mengaktifkan akun: ' . $e->getMessage(), ['log_id' => $logId]);
        }
        $this->setStatus($tenantId, 'active');
        $this->logger->success($logId, $output);
        return $this->find($tenantId);
    }

    /**
     * Perpanjang masa aktif: dihitung dari tanggal berakhir (atau hari ini bila sudah lewat),
     * lalu layanan yang ditangguhkan diaktifkan kembali.
     */
    public function extend(?int $userId, int $tenantId, int $months): array
    {
        $tenant = $this->find($tenantId);
        $today = new \DateTimeImmutable('today');
        $base = $tenant['expires_at'] !== null ? new \DateTimeImmutable((string) $tenant['expires_at']) : $today;
        if ($base < $today) {
            $base = $today;
        }
        $newExpiry = $base->modify("+$months months")->format('Y-m-d');
        $this->pdo->prepare('UPDATE tenants SET expires_at = ? WHERE id = ?')->execute([$newExpiry, $tenantId]);
        $logId = $this->logger->start($userId, $tenantId, 'tenant.extend', $tenant['slug']);
        $this->logger->success($logId, "masa aktif diperpanjang $months bulan → $newExpiry");
        return $this->unsuspend($userId, $tenantId);
    }

    /**
     * Tangguhkan layanan yang lewat masa aktif + masa tenggang. Dipanggil jadwal harian.
     * @return list<string> slug yang ditangguhkan
     */
    public function suspendExpired(int $graceDays): array
    {
        $limit = (new \DateTimeImmutable('today'))->modify("-$graceDays days")->format('Y-m-d');
        $stmt = $this->pdo->prepare("SELECT id, name, slug, owner_id FROM tenants WHERE status = 'active' AND expires_at IS NOT NULL AND expires_at < ?");
        $stmt->execute([$limit]);
        $done = [];
        foreach ($stmt->fetchAll() as $row) {
            try {
                $this->suspend(null, (int) $row['id']);
                $done[] = $row['slug'];
                if ($row['owner_id'] !== null) {
                    (new ChatAuto($this->pdo))->trigger('service_suspended', (int) $row['owner_id'], ['layanan' => (string) $row['name']]);
                }
            } catch (HttpException) {
                // dicatat di provisioning_logs; lanjut ke akun berikutnya
            }
        }
        return $done;
    }

    private function setStatus(int $tenantId, string $status): void
    {
        $this->pdo->prepare('UPDATE tenants SET status = ? WHERE id = ?')->execute([$status, $tenantId]);
    }
}
