<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\HttpException;
use PDO;

/**
 * Akun login panel: pendaftaran pelanggan, login (username atau email) dengan pembatas percobaan,
 * profil, ganti password, dan reset password oleh admin.
 */
final class AccountService
{
    public const MAX_REGISTER_PER_HOUR = 5;
    public const MAX_FAILED_LOGIN = 10;     // per IP per 15 menit
    public const MAX_RESET_REQUESTS_PER_HOUR = 5;   // per IP
    public const PASSWORD_MIN = 8;
    public const PASSWORD_MAX = 72;         // batas bcrypt

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function validatePassword(mixed $value, string $field = 'password'): string
    {
        if (!is_string($value) || strlen($value) < self::PASSWORD_MIN || strlen($value) > self::PASSWORD_MAX) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Password minimal ' . self::PASSWORD_MIN . ' dan maksimal ' . self::PASSWORD_MAX . ' karakter', ['field' => $field]);
        }
        return $value;
    }

    public static function validateEmail(mixed $value): string
    {
        $email = strtolower(trim((string) $value));
        if (strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Email tidak valid', ['field' => 'email']);
        }
        return $email;
    }

    public static function validatePhone(mixed $value): string
    {
        $phone = preg_replace('/[\s-]/', '', (string) $value);
        if (preg_match('/^(\+62|62|0)8[0-9]{7,12}$/', (string) $phone) !== 1) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Nomor WhatsApp tidak valid (contoh 081234567890)', ['field' => 'phone']);
        }
        return (string) $phone;
    }

    /**
     * @param array{username: string, full_name: string, email: string, phone: string, password: string} $data
     * @return array<string, mixed> user baru (tanpa hash)
     */
    public function register(array $data, ?string $ip): array
    {
        if ($ip !== null) {
            $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM users WHERE created_ip = ? AND created_at >= ?');
            $stmt->execute([$ip, date('Y-m-d H:i:s', time() - 3600)]);
            if ((int) $stmt->fetchColumn() >= self::MAX_REGISTER_PER_HOUR) {
                throw new HttpException(429, 'TOO_MANY_REQUESTS', 'Terlalu banyak pendaftaran dari jaringan Anda. Coba lagi nanti.');
            }
        }
        $this->assertFree('username', $data['username'], 'Username sudah dipakai, pilih yang lain');
        $this->assertFree('email', $data['email'], 'Email sudah terdaftar. Silakan masuk, atau hubungi call center bila lupa password.');

        $this->pdo->prepare("INSERT INTO users (username, full_name, email, phone, password_hash, role, created_ip) VALUES (?, ?, ?, ?, ?, 'customer', ?)")
            ->execute([$data['username'], $data['full_name'], $data['email'], $data['phone'], password_hash($data['password'], PASSWORD_DEFAULT), $ip]);
        return $this->findUser((int) $this->pdo->lastInsertId());
    }

    /**
     * Cek username/email + password. Pesan error sama untuk semua kegagalan.
     * @return array<string, mixed> user (tanpa hash)
     */
    public function authenticate(string $identifier, string $password, ?string $ip): array
    {
        if ($ip !== null) {
            $this->pdo->prepare('DELETE FROM login_attempts WHERE created_at < ?')->execute([date('Y-m-d H:i:s', time() - 900)]);
            $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ?');
            $stmt->execute([$ip]);
            if ((int) $stmt->fetchColumn() >= self::MAX_FAILED_LOGIN) {
                throw new HttpException(429, 'TOO_MANY_REQUESTS', 'Terlalu banyak percobaan login gagal. Coba lagi dalam 15 menit.');
            }
        }
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE username = ? OR email = ?');
        $stmt->execute([$identifier, strtolower($identifier)]);
        $user = $stmt->fetch();

        if ($user === false || !password_verify($password, $user['password_hash'])) {
            if ($ip !== null) {
                $this->pdo->prepare('INSERT INTO login_attempts (ip, created_at) VALUES (?, ?)')->execute([$ip, date('Y-m-d H:i:s')]);
            }
            throw new HttpException(401, 'INVALID_CREDENTIALS', 'Username/email atau password salah');
        }
        if ($ip !== null) {
            $this->pdo->prepare('DELETE FROM login_attempts WHERE ip = ?')->execute([$ip]);
        }
        return self::publicUser($user);
    }

    /** Buang kolom rahasia dan ganti google_sub/password_set menjadi bendera google_linked/password_set. @param array<string, mixed> $user */
    public static function publicUser(array $user): array
    {
        $user['google_linked'] = ($user['google_sub'] ?? null) !== null;
        $user['password_set'] = (int) ($user['password_set'] ?? 1) === 1;
        unset($user['password_hash'], $user['created_ip'], $user['google_sub'], $user['admin_note']);
        return $user;
    }

    /** Token login baru untuk pengguna. @return array{token: string, expires_at: string} */
    public function issueToken(int $userId): array
    {
        $token = bin2hex(random_bytes(32));
        $expiresAt = date('Y-m-d H:i:s', time() + \App\Config::int('TOKEN_EXPIRE_MINUTES', 60) * 60);
        $this->pdo->prepare('INSERT INTO api_tokens (user_id, token_hash, expires_at) VALUES (?, ?, ?)')
            ->execute([$userId, hash('sha256', $token), $expiresAt]);
        $this->pdo->prepare('DELETE FROM api_tokens WHERE expires_at < ?')->execute([date('Y-m-d H:i:s')]);
        return ['token' => $token, 'expires_at' => $expiresAt];
    }

    public const IMPERSONATE_MINUTES = 120;

    /**
     * Admin "masuk sebagai" pelanggan: token sementara (2 jam) yang ditandai impersonated_by.
     * @return array{token: string, expires_at: string, user: array<string, mixed>}
     */
    public function impersonate(int $adminId, int $customerId): array
    {
        $user = $this->findUser($customerId);
        if ($user['role'] !== 'customer') {
            throw new HttpException(422, 'NOT_A_CUSTOMER', 'Hanya akun pelanggan yang bisa dimasuki');
        }
        $token = bin2hex(random_bytes(32));
        $expiresAt = date('Y-m-d H:i:s', time() + self::IMPERSONATE_MINUTES * 60);
        $this->pdo->prepare('INSERT INTO api_tokens (user_id, token_hash, expires_at, impersonated_by) VALUES (?, ?, ?, ?)')
            ->execute([$customerId, hash('sha256', $token), $expiresAt, $adminId]);
        return ['token' => $token, 'expires_at' => $expiresAt, 'user' => $user + ['impersonated_by' => $adminId]];
    }

    /** @return array<string, mixed> */
    public function updateProfile(int $userId, string $fullName, string $email, string $phone): array
    {
        $this->assertFree('email', $email, 'Email sudah dipakai akun lain', $userId);
        $this->pdo->prepare('UPDATE users SET full_name = ?, email = ?, phone = ? WHERE id = ?')->execute([$fullName, $email, $phone, $userId]);
        return $this->findUser($userId);
    }

    public function changePassword(int $userId, string $current, string $new, ?string $keepTokenHash): void
    {
        $stmt = $this->pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $hash = $stmt->fetchColumn();
        if ($hash === false || !password_verify($current, (string) $hash)) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Password saat ini salah', ['field' => 'current_password']);
        }
        $this->setPassword($userId, $new, $keepTokenHash);
    }

    /** Reset oleh admin: password acak, semua sesi login pelanggan dicabut. @return array{username: string, password: string} */
    /**
     * Pelanggan lupa password: catat permintaan untuk admin (tanpa email). Respons ke pengguna selalu sama
     * agar username/email yang terdaftar tidak bisa ditebak. Dibatasi 5 permintaan/jam/IP.
     */
    public function requestPasswordReset(string $identifier, ?string $ip): void
    {
        if ($ip !== null) {
            $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM password_resets WHERE ip = ? AND created_at > ?');
            $stmt->execute([$ip, date('Y-m-d H:i:s', time() - 3600)]);
            if ((int) $stmt->fetchColumn() >= self::MAX_RESET_REQUESTS_PER_HOUR) {
                throw new HttpException(429, 'TOO_MANY_REQUESTS', 'Terlalu banyak permintaan. Coba lagi nanti atau hubungi call center.');
            }
        }
        $stmt = $this->pdo->prepare("SELECT id FROM users WHERE role = 'customer' AND (username = ? OR email = ?)");
        $stmt->execute([$identifier, strtolower($identifier)]);
        $userId = $stmt->fetchColumn();
        $status = 'done';   // permintaan tak dikenal / dobel hanya dicatat untuk pembatas IP, tidak masuk antrean admin
        if ($userId !== false) {
            $pending = $this->pdo->prepare("SELECT 1 FROM password_resets WHERE user_id = ? AND status = 'pending'");
            $pending->execute([$userId]);
            $status = $pending->fetchColumn() === false ? 'pending' : 'done';
        }
        $this->pdo->prepare('INSERT INTO password_resets (user_id, ip, status, created_at) VALUES (?, ?, ?, ?)')
            ->execute([$userId === false ? null : $userId, $ip, $status, date('Y-m-d H:i:s')]);
    }

    /** @return list<array<string, mixed>> permintaan reset yang menunggu admin */
    public function pendingResets(): array
    {
        return $this->pdo->query(
            "SELECT r.id, r.created_at, u.id AS user_id, u.username, u.full_name, u.phone
               FROM password_resets r JOIN users u ON u.id = r.user_id
              WHERE r.status = 'pending' ORDER BY r.id"
        )->fetchAll();
    }

    public function adminReset(int $userId): array
    {
        $user = $this->findUser($userId);
        if ($user['role'] !== 'customer') {
            throw new HttpException(403, 'FORBIDDEN', 'Hanya akun pelanggan yang bisa direset dari sini');
        }
        $password = DatabaseService::generatePassword();
        $this->setPassword($userId, $password, null);
        $this->pdo->prepare("UPDATE password_resets SET status = 'done', handled_at = ? WHERE user_id = ? AND status = 'pending'")
            ->execute([date('Y-m-d H:i:s'), $userId]);
        return ['username' => $user['username'], 'password' => $password];
    }

    /** @return list<array<string, mixed>> pelanggan beserta jumlah layanan & tagihan */
    public function customers(): array
    {
        return $this->pdo->query(
            "SELECT u.id, u.username, u.full_name, u.email, u.phone, u.admin_note, u.created_at,
                    (SELECT COUNT(*) FROM tenants t WHERE t.owner_id = u.id) AS services,
                    (SELECT COUNT(*) FROM invoices i WHERE i.user_id = u.id AND i.status IN ('unpaid', 'verifying')) AS open_invoices
             FROM users u WHERE u.role = 'customer' ORDER BY u.id DESC"
        )->fetchAll();
    }

    /**
     * Pastikan pelanggan boleh dihapus: hanya role customer dan tidak lagi memiliki akun hosting.
     * @return array<string, mixed> data pelanggan
     */
    public function assertDeletableCustomer(int $userId): array
    {
        $user = $this->findUser($userId);
        if ($user['role'] !== 'customer') {
            throw new HttpException(422, 'NOT_A_CUSTOMER', 'Hanya akun pelanggan yang bisa dihapus');
        }
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM tenants WHERE owner_id = ? OR id = ?');
        $stmt->execute([$userId, $user['tenant_id'] ?? 0]);
        $services = (int) $stmt->fetchColumn();
        if ($services > 0) {
            throw new HttpException(409, 'HAS_SERVICES', "Pelanggan masih memiliki $services akun hosting. Hapus akun hostingnya dulu di menu Akun Hosting.");
        }
        return $user;
    }

    /** Simpan catatan internal admin tentang pelanggan (kosong = hapus catatan). */
    public function setAdminNote(int $userId, ?string $note): void
    {
        $user = $this->findUser($userId);
        if ($user['role'] !== 'customer') {
            throw new HttpException(422, 'NOT_A_CUSTOMER', 'Catatan hanya untuk akun pelanggan');
        }
        $this->pdo->prepare('UPDATE users SET admin_note = ? WHERE id = ?')->execute([$note === null || trim($note) === '' ? null : trim($note), $userId]);
    }

    /** Hapus login pelanggan (token ikut terhapus). Panggil setelah assertDeletableCustomer. */
    public function deleteCustomer(int $userId): void
    {
        $this->assertDeletableCustomer($userId);
        $this->pdo->prepare("DELETE FROM users WHERE id = ? AND role = 'customer'")->execute([$userId]);
    }

    /** @return array<string, mixed> */
    public function findUser(int $userId): array
    {
        $stmt = $this->pdo->prepare('SELECT id, username, full_name, email, phone, role, tenant_id, google_sub, password_set, created_at FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $user = $stmt->fetch();
        if ($user === false) {
            throw new HttpException(404, 'NOT_FOUND', 'Pengguna tidak ditemukan');
        }
        return self::publicUser($user);
    }

    /** Dipakai alur reset mandiri setelah kode WhatsApp terbukti benar: ganti password dan cabut semua sesi. */
    public function setPasswordAfterReset(int $userId, string $password): void
    {
        $this->setPassword($userId, $password, null);
    }

    private function setPassword(int $userId, string $password, ?string $keepTokenHash): void
    {
        $this->pdo->prepare('UPDATE users SET password_hash = ?, password_set = 1 WHERE id = ?')->execute([password_hash($password, PASSWORD_DEFAULT), $userId]);
        if ($keepTokenHash === null) {
            $this->pdo->prepare('DELETE FROM api_tokens WHERE user_id = ?')->execute([$userId]);
        } else {
            $this->pdo->prepare('DELETE FROM api_tokens WHERE user_id = ? AND token_hash <> ?')->execute([$userId, $keepTokenHash]);
        }
    }

    private function assertFree(string $column, string $value, string $message, ?int $exceptUserId = null): void
    {
        if (!in_array($column, ['username', 'email'], true)) {
            throw new \InvalidArgumentException('kolom tidak dikenal');
        }
        $stmt = $this->pdo->prepare("SELECT 1 FROM users WHERE $column = ? AND id <> ?");
        $stmt->execute([$value, $exceptUserId ?? 0]);
        if ($stmt->fetchColumn() !== false) {
            throw new HttpException(409, 'ALREADY_EXISTS', $message, ['field' => $column]);
        }
    }
}
