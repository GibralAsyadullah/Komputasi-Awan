<?php

declare(strict_types=1);

namespace App\Provisioners\Live;

use App\Config;
use App\Provisioners\Contracts\DatabaseProvisioner;
use App\Provisioners\ProvisionException;
use PDO;
use PDOException;

/**
 * Mode live: membuat database & user lewat koneksi MariaDB "catpanel_admin"@127.0.0.1
 * (Tahap 1.1 Langkah 4.1), lengkap dengan batas anti-rebutan per user DB.
 * Nama database/user sudah divalidasi regex oleh DatabaseService sebelum sampai sini
 * (identifier SQL tidak bisa di-bind, jadi wajib divalidasi lalu dibungkus backtick).
 */
final class LiveDatabaseProvisioner implements DatabaseProvisioner
{
    private const IDENT = '/^[a-z][a-z0-9_]{2,63}$/';
    /** Host user DB tenant, sama seperti Tahap 1.1 (PHP konek ke 127.0.0.1). */
    private const HOST = '127.0.0.1';

    private ?PDO $pdo = null;

    public function createDatabase(string $dbName, string $dbUser, string $password): string
    {
        $this->guard($dbName, $dbUser);
        $pdo = $this->admin();
        try {
            $pdo->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        } catch (PDOException $e) {
            throw new ProvisionException('gagal membuat database: ' . $e->getMessage());
        }
        try {
            $h = self::HOST;
            $pdo->exec("CREATE USER '$dbUser'@'$h' IDENTIFIED BY " . $pdo->quote($password));
            $pdo->exec("GRANT ALL PRIVILEGES ON `$dbName`.* TO '$dbUser'@'$h'");
            // Batas anti-rebutan per user DB (Tahap 1.1 Langkah 4.1).
            $pdo->exec("ALTER USER '$dbUser'@'$h' WITH MAX_QUERIES_PER_HOUR 5000 MAX_UPDATES_PER_HOUR 1000"
                . ' MAX_CONNECTIONS_PER_HOUR 500 MAX_USER_CONNECTIONS 15');
        } catch (PDOException $e) {
            $pdo->exec("DROP DATABASE IF EXISTS `$dbName`"); // rollback
            $pdo->exec("DROP USER IF EXISTS '$dbUser'@'" . self::HOST . "'");
            throw new ProvisionException('gagal membuat user database: ' . $e->getMessage());
        }
        return "database $dbName dan user $dbUser dibuat";
    }

    public function dropDatabase(string $dbName, string $dbUser): string
    {
        $this->guard($dbName, $dbUser);
        try {
            $this->admin()->exec("DROP DATABASE IF EXISTS `$dbName`");
            $this->admin()->exec("DROP USER IF EXISTS '$dbUser'@'" . self::HOST . "'");
        } catch (PDOException $e) {
            throw new ProvisionException('gagal menghapus database: ' . $e->getMessage());
        }
        return "database $dbName dan user $dbUser dihapus";
    }

    public function resetPassword(string $dbUser, string $password): string
    {
        $this->guard(null, $dbUser);
        try {
            $pdo = $this->admin();
            $pdo->exec("ALTER USER '$dbUser'@'" . self::HOST . "' IDENTIFIED BY " . $pdo->quote($password));
        } catch (PDOException $e) {
            throw new ProvisionException('gagal mengganti password: ' . $e->getMessage());
        }
        return "password user $dbUser diganti";
    }

    public function sizeBytes(string $dbName): ?int
    {
        $stmt = $this->admin()->prepare(
            'SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.tables WHERE table_schema = ?'
        );
        $stmt->execute([$dbName]);
        return (int) $stmt->fetchColumn();
    }

    private function guard(?string $dbName, string $dbUser): void
    {
        if (($dbName !== null && preg_match(self::IDENT, $dbName) !== 1)
            || preg_match(self::IDENT, $dbUser) !== 1 || strlen($dbUser) > 32) {
            throw new ProvisionException('nama database/user tidak valid');
        }
    }

    private function admin(): PDO
    {
        if ($this->pdo === null) {
            $dsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', Config::get('DB_HOST', '127.0.0.1'), Config::int('DB_PORT', 3306));
            try {
                $this->pdo = new PDO($dsn, Config::get('DB_ADMIN_USER', 'catpanel_admin'), Config::get('DB_ADMIN_PASS', ''), [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]);
            } catch (PDOException $e) {
                throw new ProvisionException('tidak bisa login sebagai DB_ADMIN_USER: ' . $e->getMessage());
            }
        }
        return $this->pdo;
    }
}
