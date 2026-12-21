<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\HttpException;
use App\Support\GoogleOAuth;
use App\Support\Validator;
use PDO;
use RuntimeException;

/**
 * Masuk / daftar / hubungkan akun dengan Google.
 *
 * Aturan keamanan:
 *  - state + PKCE + nonce disimpan di server, sekali pakai, berlaku 10 menit;
 *  - akun lama TIDAK pernah disambungkan otomatis lewat kesamaan email (email panel tidak diverifikasi, jadi bisa
 *    dipakai untuk membajak akun); pelanggan harus masuk dengan password lalu menekan "Hubungkan Google";
 *  - hanya role customer yang boleh memakai Google (admin tetap password);
 *  - token login tidak lewat URL: callback hanya memberi kode sekali pakai (2 menit) yang ditukar lewat POST.
 */
final class GoogleLoginService
{
    public const STATE_SECONDS = 600;
    public const CODE_SECONDS = 120;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ?GoogleOAuth $google = null,
    ) {
    }

    /** @return string alamat Google untuk mengarahkan browser */
    public function start(string $mode, ?int $userId): string
    {
        $this->pdo->prepare('DELETE FROM oauth_flows WHERE expires_at < ?')->execute([date('Y-m-d H:i:s')]);
        $state = GoogleOAuth::randomToken();
        $verifier = GoogleOAuth::randomToken(32);
        $nonce = GoogleOAuth::randomToken(16);
        $this->pdo->prepare("INSERT INTO oauth_flows (kind, token_hash, verifier, nonce, mode, user_id, expires_at) VALUES ('state', ?, ?, ?, ?, ?, ?)")
            ->execute([hash('sha256', $state), $verifier, $nonce, $mode, $userId, date('Y-m-d H:i:s', time() + self::STATE_SECONDS)]);
        return ($this->google ?? new GoogleOAuth())->authUrl($state, $verifier, $nonce);
    }

    /**
     * Selesaikan callback Google.
     *
     * @return array{mode: string, code?: string}
     * @throws HttpException errorCode dipakai sebagai alasan di tautan balik ke panel
     */
    public function finish(string $state, string $authCode, ?string $ip): array
    {
        $stmt = $this->pdo->prepare("SELECT id, verifier, nonce, mode, user_id, expires_at FROM oauth_flows WHERE kind = 'state' AND token_hash = ?");
        $stmt->execute([hash('sha256', $state)]);
        $flow = $stmt->fetch();
        if ($flow === false) {
            throw new HttpException(400, 'GOOGLE_STATE', 'Sesi masuk dengan Google tidak dikenal atau sudah dipakai');
        }
        $this->pdo->prepare('DELETE FROM oauth_flows WHERE id = ?')->execute([$flow['id']]);   // sekali pakai
        if (strtotime((string) $flow['expires_at']) < time()) {
            throw new HttpException(400, 'GOOGLE_STATE', 'Sesi masuk dengan Google sudah kedaluwarsa, coba lagi');
        }

        try {
            $claims = ($this->google ?? new GoogleOAuth())->claimsFromCode($authCode, (string) $flow['verifier'], (string) $flow['nonce']);
        } catch (RuntimeException $e) {
            throw new HttpException(502, 'GOOGLE_FAILED', $e->getMessage());
        }

        return $flow['mode'] === 'link'
            ? $this->link((int) $flow['user_id'], $claims)
            : $this->login($claims, $ip);
    }

    /** Tukar kode sekali pakai dengan token login panel. @return array{token: string, expires_at: string, user: array<string, mixed>} */
    public function exchange(string $code): array
    {
        $hash = hash('sha256', $code);
        $stmt = $this->pdo->prepare("SELECT id, user_id, expires_at FROM oauth_flows WHERE kind = 'code' AND token_hash = ?");
        $stmt->execute([$hash]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw new HttpException(400, 'GOOGLE_CODE', 'Kode masuk tidak valid atau sudah dipakai');
        }
        $this->pdo->prepare('DELETE FROM oauth_flows WHERE id = ?')->execute([$row['id']]);
        if (strtotime((string) $row['expires_at']) < time()) {
            throw new HttpException(400, 'GOOGLE_CODE', 'Kode masuk sudah kedaluwarsa, ulangi masuk dengan Google');
        }
        $accounts = new AccountService($this->pdo);
        $issued = $accounts->issueToken((int) $row['user_id']);
        return $issued + ['user' => $accounts->findUser((int) $row['user_id'])];
    }

    /** @param array{sub: string, email: string, name: string} $claims @return array{mode: string} */
    private function link(int $userId, array $claims): array
    {
        $user = $this->user($userId);
        if ($user === null || $user['role'] !== 'customer') {
            throw new HttpException(403, 'GOOGLE_NOT_ALLOWED', 'Hanya akun pelanggan yang bisa dihubungkan dengan Google');
        }
        $other = $this->pdo->prepare('SELECT id FROM users WHERE google_sub = ? AND id <> ?');
        $other->execute([$claims['sub'], $userId]);
        if ($other->fetchColumn() !== false) {
            throw new HttpException(409, 'GOOGLE_ALREADY_LINKED', 'Akun Google ini sudah terhubung ke akun lain');
        }
        $this->pdo->prepare('UPDATE users SET google_sub = ? WHERE id = ?')->execute([$claims['sub'], $userId]);
        return ['mode' => 'link'];
    }

    /** @param array{sub: string, email: string, name: string} $claims @return array{mode: string, code: string} */
    private function login(array $claims, ?string $ip): array
    {
        $stmt = $this->pdo->prepare('SELECT id, role FROM users WHERE google_sub = ?');
        $stmt->execute([$claims['sub']]);
        $known = $stmt->fetch();
        if ($known !== false) {
            if ($known['role'] !== 'customer') {
                throw new HttpException(403, 'GOOGLE_NOT_ALLOWED', 'Akun admin masuk dengan password');
            }
            return ['mode' => 'login', 'code' => $this->loginCode((int) $known['id'])];
        }

        $byEmail = $this->pdo->prepare('SELECT 1 FROM users WHERE email = ?');
        $byEmail->execute([$claims['email']]);
        if ($byEmail->fetchColumn() !== false) {
            throw new HttpException(409, 'EMAIL_EXISTS', 'Email ini sudah terdaftar dengan password');
        }
        if ($ip !== null) {
            $recent = $this->pdo->prepare('SELECT COUNT(*) FROM users WHERE created_ip = ? AND created_at >= ?');
            $recent->execute([$ip, date('Y-m-d H:i:s', time() - 3600)]);
            if ((int) $recent->fetchColumn() >= AccountService::MAX_REGISTER_PER_HOUR) {
                throw new HttpException(429, 'TOO_MANY_REQUESTS', 'Terlalu banyak pendaftaran dari jaringan Anda');
            }
        }

        $name = $claims['name'] !== '' ? mb_substr($claims['name'], 0, 100) : explode('@', $claims['email'])[0];
        $name = mb_strlen($name) < 3 ? str_pad($name, 3, '_') : $name;
        $this->pdo->prepare("INSERT INTO users (username, full_name, email, google_sub, password_hash, password_set, role, created_ip) VALUES (?, ?, ?, ?, ?, 0, 'customer', ?)")
            ->execute([$this->freeUsername($claims['email']), $name, $claims['email'], $claims['sub'],
                password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT), $ip]);
        $newId = (int) $this->pdo->lastInsertId();
        (new ChatAuto($this->pdo))->trigger('register', $newId);
        return ['mode' => 'login', 'code' => $this->loginCode($newId)];
    }

    private function loginCode(int $userId): string
    {
        $code = GoogleOAuth::randomToken();
        $this->pdo->prepare("INSERT INTO oauth_flows (kind, token_hash, user_id, expires_at) VALUES ('code', ?, ?, ?)")
            ->execute([hash('sha256', $code), $userId, date('Y-m-d H:i:s', time() + self::CODE_SECONDS)]);
        return $code;
    }

    /** Username dari bagian depan email: huruf kecil/angka/_ (3-21 karakter, diawali huruf), unik dan tidak dicadangkan. */
    private function freeUsername(string $email): string
    {
        $base = preg_replace('/[^a-z0-9_]/', '', strtolower(explode('@', $email)[0])) ?? '';
        $base = ltrim($base, '0123456789_');
        $base = $base === '' ? 'user' : $base;
        $base = substr(str_pad($base, 3, 'x'), 0, 16);
        $exists = $this->pdo->prepare('SELECT 1 FROM users WHERE username = ?');
        for ($i = 0; $i < 20; $i++) {
            $candidate = $i === 0 ? $base : $base . random_int(100, 9999);
            if (in_array($candidate, Validator::RESERVED, true) || preg_match(Validator::SLUG, $candidate) !== 1) {
                continue;
            }
            $exists->execute([$candidate]);
            if ($exists->fetchColumn() === false) {
                return $candidate;
            }
        }
        return 'user' . random_int(100000, 999999);
    }

    /** @return array<string, mixed>|null */
    private function user(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, role FROM users WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }
}
