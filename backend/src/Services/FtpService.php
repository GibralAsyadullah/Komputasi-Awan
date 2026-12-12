<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\HttpException;
use App\Provisioners\Contracts\FtpProvisioner;
use App\Provisioners\ProvisionException;
use App\Support\Plans;
use App\Support\ProvisioningLogger;
use App\Support\Validator;
use PDO;

/**
 * Akun FTP virtual (Tahap 2.0 modul 6). Username selalu berawalan "<akun>_" supaya tidak bentrok antar akun.
 * Password boleh diisi sendiri (min 8) atau dibuat acak (ditampilkan sekali).
 */
final class FtpService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly FtpProvisioner $provisioner,
        private readonly ProvisioningLogger $logger,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function all(int $tenantId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM ftp_accounts WHERE tenant_id = ? ORDER BY username');
        $stmt->execute([$tenantId]);
        return $stmt->fetchAll();
    }

    /**
     * @param array<string, mixed> $tenant
     * @return array<string, mixed>
     */
    public function create(int $userId, array $tenant, mixed $name, mixed $folder, mixed $password): array
    {
        if (!is_string($name) || preg_match('/^[a-z0-9][a-z0-9_]{0,15}$/', $name) !== 1) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Nama akun: huruf kecil/angka/underscore, maks 16 karakter', ['field' => 'username']);
        }
        $username = "{$tenant['slug']}_$name";
        if (strlen($username) > 32) {
            throw new HttpException(422, 'VALIDATION_ERROR', "Username '$username' melebihi 32 karakter", ['field' => 'username']);
        }
        $folder = Validator::relativePath($folder, 'folder');
        [$password, $generated] = $this->password($password);

        $exists = $this->pdo->prepare('SELECT 1 FROM ftp_accounts WHERE username = ?');
        $exists->execute([$username]);
        if ($exists->fetchColumn() !== false) {
            throw new HttpException(409, 'FTP_EXISTS', 'Akun FTP sudah ada', ['field' => 'username']);
        }

        Plans::assertBelow(TenantService::countOf($this->pdo, 'ftp_accounts', (int) $tenant['id']), (int) $tenant['max_ftp'], 'akun FTP');

        $logId = $this->logger->start($userId, (int) $tenant['id'], 'ftp.create', $username);
        try {
            // Kuota disk FTP = kuota paket akun (Pure-FTPd -N), bandwidth 5 MB/s (-t/-T).
            $output = $this->provisioner->addAccount($username, $tenant['slug'], $folder, $password, (int) $tenant['disk_mb']);
        } catch (ProvisionException $e) {
            $this->logger->fail($logId, $e->getMessage());
            throw new HttpException(502, 'PROVISION_FAILED', 'Gagal membuat akun FTP: ' . $e->getMessage(), ['log_id' => $logId]);
        }
        $this->pdo->prepare('INSERT INTO ftp_accounts (tenant_id, username, home_dir) VALUES (?, ?, ?)')
            ->execute([$tenant['id'], $username, $folder]);
        $id = (int) $this->pdo->lastInsertId(); // ambil SEBELUM query lain
        $this->logger->success($logId, $output);

        $row = $this->find((int) $tenant['id'], $id);
        return $generated ? $row + ['password' => $password] : $row;
    }

    /**
     * @param array<string, mixed> $tenant
     * @return array<string, mixed>
     */
    public function resetPassword(int $userId, array $tenant, int $id, mixed $password): array
    {
        $account = $this->find((int) $tenant['id'], $id);
        [$password, $generated] = $this->password($password);
        $logId = $this->logger->start($userId, (int) $tenant['id'], 'ftp.reset_password', $account['username']);
        try {
            $output = $this->provisioner->changePassword($account['username'], $tenant['slug'], $password);
        } catch (ProvisionException $e) {
            $this->logger->fail($logId, $e->getMessage());
            throw new HttpException(502, 'PROVISION_FAILED', 'Gagal mengganti password FTP: ' . $e->getMessage(), ['log_id' => $logId]);
        }
        $this->logger->success($logId, $output);
        return ['username' => $account['username']] + ($generated ? ['password' => $password] : []);
    }

    /** @param array<string, mixed> $tenant */
    public function delete(int $userId, array $tenant, int $id): void
    {
        $account = $this->find((int) $tenant['id'], $id);
        $logId = $this->logger->start($userId, (int) $tenant['id'], 'ftp.delete', $account['username']);
        try {
            $output = $this->provisioner->deleteAccount($account['username'], $tenant['slug']);
        } catch (ProvisionException $e) {
            $this->logger->fail($logId, $e->getMessage());
            throw new HttpException(502, 'PROVISION_FAILED', 'Gagal menghapus akun FTP: ' . $e->getMessage(), ['log_id' => $logId]);
        }
        $this->pdo->prepare('DELETE FROM ftp_accounts WHERE id = ?')->execute([$id]);
        $this->logger->success($logId, $output);
    }

    /** @return array{0: string, 1: bool} [password, dibuat otomatis?] */
    private function password(mixed $password): array
    {
        if ($password === null || $password === '') {
            return [DatabaseService::generatePassword(), true];
        }
        if (!is_string($password) || strlen($password) < 8 || strlen($password) > 128 || preg_match('/[\r\n\0]/', $password) === 1) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Password FTP minimal 8 karakter', ['field' => 'password']);
        }
        return [$password, false];
    }

    /** @return array<string, mixed> */
    private function find(int $tenantId, int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM ftp_accounts WHERE id = ? AND tenant_id = ?');
        $stmt->execute([$id, $tenantId]);
        $account = $stmt->fetch();
        if ($account === false) {
            throw new HttpException(404, 'FTP_NOT_FOUND', 'Akun FTP tidak ditemukan');
        }
        return $account;
    }
}
