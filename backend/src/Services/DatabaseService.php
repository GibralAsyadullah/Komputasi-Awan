<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\HttpException;
use App\Provisioners\Contracts\DatabaseProvisioner;
use App\Provisioners\ProvisionException;
use App\Support\Plans;
use App\Support\ProvisioningLogger;
use PDO;

/**
 * Database MariaDB milik akun hosting (Tahap 2.0 modul 5).
 * Nama database & user : <akun>_<nama>, mis. u234421_webapp (maks 32 karakter)
 * Setiap user DB dibatasi MAX_USER_CONNECTIONS 15 dll. (lihat LiveDatabaseProvisioner).
 * Password dibuat acak (tampil sekali) atau dipilih sendiri oleh pemilik (8-72 karakter ASCII; tidak ditampilkan ulang).
 */
final class DatabaseService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly DatabaseProvisioner $provisioner,
        private readonly ProvisioningLogger $logger,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function all(int $tenantId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM tenant_databases WHERE tenant_id = ? ORDER BY db_name');
        $stmt->execute([$tenantId]);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$row) {
            try {
                $row['size_bytes'] = $this->provisioner->sizeBytes($row['db_name']);
            } catch (\Throwable) {
                $row['size_bytes'] = null;
            }
        }
        return $rows;
    }

    /**
     * @param array<string, mixed> $tenant
     * @return array<string, mixed> termasuk password (sekali saja)
     */
    public function create(int $userId, array $tenant, string $name, ?string $chosenPassword = null): array
    {
        $chosen = self::chosenPassword($chosenPassword);
        if (preg_match('/^[a-z0-9][a-z0-9_]{0,15}$/', $name) !== 1) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Nama database: huruf kecil/angka/underscore, maks 16 karakter', ['field' => 'name']);
        }
        $dbName = "{$tenant['slug']}_$name";
        $dbUser = $dbName;
        if (strlen($dbUser) > 32) {
            throw new HttpException(422, 'VALIDATION_ERROR', "Nama terlalu panjang: '$dbUser' melebihi 32 karakter", ['field' => 'name']);
        }
        Plans::assertBelow(TenantService::countOf($this->pdo, 'tenant_databases', (int) $tenant['id']), (int) $tenant['max_databases'], 'database', 'Upgrade paket atau beli topping Database tambahan untuk menambah.');
        $exists = $this->pdo->prepare('SELECT 1 FROM tenant_databases WHERE db_name = ? OR db_user = ?');
        $exists->execute([$dbName, $dbUser]);
        if ($exists->fetchColumn() !== false) {
            throw new HttpException(409, 'DATABASE_EXISTS', 'Database dengan nama itu sudah ada', ['field' => 'name']);
        }

        $password = $chosen ?? self::generatePassword();
        $logId = $this->logger->start($userId, (int) $tenant['id'], 'db.create', $dbName);
        try {
            $output = $this->provisioner->createDatabase($dbName, $dbUser, $password);
        } catch (ProvisionException $e) {
            $this->logger->fail($logId, $e->getMessage());
            throw new HttpException(500, 'PROVISION_FAILED', 'Gagal membuat database: ' . $e->getMessage(), ['log_id' => $logId]);
        }
        $this->pdo->prepare('INSERT INTO tenant_databases (tenant_id, db_name, db_user) VALUES (?, ?, ?)')
            ->execute([$tenant['id'], $dbName, $dbUser]);
        $id = (int) $this->pdo->lastInsertId(); // ambil SEBELUM query lain
        $this->logger->success($logId, $output);

        $row = $this->find((int) $tenant['id'], $id);
        return $row + ['password' => $chosen === null ? $password : null, 'host' => '127.0.0.1'];
    }

    /** @param array<string, mixed> $tenant */
    public function delete(int $userId, array $tenant, int $id): void
    {
        $db = $this->find((int) $tenant['id'], $id);
        $logId = $this->logger->start($userId, (int) $tenant['id'], 'db.delete', $db['db_name']);
        try {
            $output = $this->provisioner->dropDatabase($db['db_name'], $db['db_user']);
        } catch (ProvisionException $e) {
            $this->logger->fail($logId, $e->getMessage());
            throw new HttpException(500, 'PROVISION_FAILED', 'Gagal menghapus database: ' . $e->getMessage(), ['log_id' => $logId]);
        }
        $this->pdo->prepare('DELETE FROM tenant_databases WHERE id = ?')->execute([$id]);
        $this->logger->success($logId, $output);
    }

    /**
     * @param array<string, mixed> $tenant
     * @return array{db_user: string, password: ?string} password hanya diisi bila dibuat acak
     */
    public function resetPassword(int $userId, array $tenant, int $id, ?string $chosenPassword = null): array
    {
        $chosen = self::chosenPassword($chosenPassword);
        $db = $this->find((int) $tenant['id'], $id);
        $password = $chosen ?? self::generatePassword();
        $logId = $this->logger->start($userId, (int) $tenant['id'], 'db.reset_password', $db['db_user']);
        try {
            $output = $this->provisioner->resetPassword($db['db_user'], $password);
        } catch (ProvisionException $e) {
            $this->logger->fail($logId, $e->getMessage());
            throw new HttpException(500, 'PROVISION_FAILED', 'Gagal mengganti password: ' . $e->getMessage(), ['log_id' => $logId]);
        }
        $this->logger->success($logId, $output);
        return ['db_user' => $db['db_user'], 'password' => $chosen === null ? $password : null];
    }

    /** @return array<string, mixed> */
    private function find(int $tenantId, int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM tenant_databases WHERE id = ? AND tenant_id = ?');
        $stmt->execute([$id, $tenantId]);
        $db = $stmt->fetch();
        if ($db === false) {
            throw new HttpException(404, 'DATABASE_NOT_FOUND', 'Database tidak ditemukan');
        }
        return $db;
    }

    public static function generatePassword(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(15)), '+/', 'Kx'), '=');
    }

    /** Password pilihan pemilik: kosong = dibuat acak (null); selain itu 8-72 karakter ASCII yang bisa diketik. */
    public static function chosenPassword(?string $password): ?string
    {
        if ($password === null || $password === '') {
            return null;
        }
        if (preg_match('/^[\x21-\x7E][\x20-\x7E]{6,70}[\x21-\x7E]$/', $password) !== 1) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Password 8-72 karakter (huruf, angka, simbol), tanpa spasi di awal/akhir', ['field' => 'password']);
        }
        return $password;
    }
}
