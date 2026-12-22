<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\HttpException;
use App\Http\Response;
use App\Support\ProvisioningLogger;
use App\Support\WhatsApp;
use PDO;

/**
 * Lupa password mandiri: kode 6 digit dikirim ke nomor WhatsApp yang terdaftar (tanpa admin, tanpa email).
 *
 * Keamanan:
 *  - respons permintaan SELALU sama (akun ada/tidak/tanpa nomor tidak bisa ditebak); pengiriman dilakukan
 *    setelah respons sehingga waktu tanggap pun sama;
 *  - kode disimpan sebagai hash, berlaku 10 menit, sekali pakai, maksimal 5 kali coba lalu hangus;
 *  - maksimal 3 kode/jam dan 8 kode/hari per akun (anti spam WhatsApp & anti tebak), 5 permintaan/jam/IP;
 *  - hanya role customer; admin tidak bisa direset lewat sini;
 *  - berhasil → semua sesi login akun dicabut;
 *  - bila WhatsApp tidak aktif / pelanggan tanpa nomor valid → jatuh ke antrean admin (cara lama).
 */
final class PasswordResetService
{
    public const TTL = 600;
    public const MAX_ATTEMPTS = 5;
    public const MAX_PER_HOUR = 3;
    public const MAX_PER_DAY = 8;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ProvisioningLogger $logger,
        private readonly ?WhatsApp $wa = null,
    ) {
    }

    /** Selalu kembali tanpa memberi tahu apakah akun ada. 429 hanya untuk batas per IP. */
    public function request(string $identifier, ?string $ip): void
    {
        if ($ip !== null) {
            $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM password_resets WHERE ip = ? AND created_at > ?');
            $stmt->execute([$ip, date('Y-m-d H:i:s', time() - 3600)]);
            if ((int) $stmt->fetchColumn() >= AccountService::MAX_RESET_REQUESTS_PER_HOUR) {
                throw new HttpException(429, 'TOO_MANY_REQUESTS', 'Terlalu banyak permintaan. Coba lagi nanti atau hubungi call center.');
            }
        }
        $stmt = $this->pdo->prepare("SELECT id, username, phone FROM users WHERE role = 'customer' AND (username = ? OR email = ?)");
        $stmt->execute([$identifier, strtolower($identifier)]);
        $user = $stmt->fetch();

        if ($user === false) {
            $this->recordRequest(null, $ip, 'done');
            return;
        }
        $phone = WhatsApp::normalize((string) $user['phone']);
        if (WhatsApp::isEnabled() && WhatsApp::canMessageCustomers() && $phone !== null) {
            $this->recordRequest((int) $user['id'], $ip, 'done');
            if ($this->withinLimits((int) $user['id'])) {
                $code = $this->issue((int) $user['id']);
                $send = fn () => $this->deliver((int) $user['id'], (string) $user['username'], $phone, $code);
                PHP_SAPI === 'cli' ? $send() : Response::afterSend($send);
            }
            return;
        }
        // Cara lama: masuk antrean admin (sekali per pelanggan selama masih menunggu).
        $pending = $this->pdo->prepare("SELECT 1 FROM password_resets WHERE user_id = ? AND status = 'pending'");
        $pending->execute([$user['id']]);
        $this->recordRequest((int) $user['id'], $ip, $pending->fetchColumn() === false ? 'pending' : 'done');
    }

    /** @throws HttpException 422 bila kode salah / kedaluwarsa (pesan sama untuk semua sebabnya) */
    public function confirm(string $identifier, string $code, string $newPassword): void
    {
        $fail = static fn (): HttpException => new HttpException(422, 'INVALID_CODE', 'Kode salah atau sudah kedaluwarsa. Minta kode baru bila perlu.', ['field' => 'code']);
        $stmt = $this->pdo->prepare("SELECT id FROM users WHERE role = 'customer' AND (username = ? OR email = ?)");
        $stmt->execute([$identifier, strtolower($identifier)]);
        $userId = $stmt->fetchColumn();
        if ($userId === false || preg_match('/^\d{6}$/', $code) !== 1) {
            throw $fail();
        }
        $stmt = $this->pdo->prepare('SELECT id, code_hash, attempts FROM password_reset_codes WHERE user_id = ? AND used_at IS NULL AND expires_at > ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$userId, date('Y-m-d H:i:s')]);
        $row = $stmt->fetch();
        if ($row === false || (int) $row['attempts'] >= self::MAX_ATTEMPTS) {
            throw $fail();
        }
        if (!hash_equals((string) $row['code_hash'], self::hash((int) $userId, $code))) {
            $this->pdo->prepare('UPDATE password_reset_codes SET attempts = attempts + 1 WHERE id = ?')->execute([$row['id']]);
            throw $fail();
        }
        (new AccountService($this->pdo))->setPasswordAfterReset((int) $userId, $newPassword);
        $now = date('Y-m-d H:i:s');
        $this->pdo->prepare('UPDATE password_reset_codes SET used_at = ? WHERE user_id = ? AND used_at IS NULL')->execute([$now, $userId]);
        $this->pdo->prepare("UPDATE password_resets SET status = 'done', handled_at = ? WHERE user_id = ? AND status = 'pending'")->execute([$now, $userId]);
        $logId = $this->logger->start((int) $userId, null, 'auth.password_reset', 'whatsapp');
        $this->logger->success($logId, 'password diatur ulang dengan kode WhatsApp; semua sesi dicabut');
    }

    private function withinLimits(int $userId): bool
    {
        $count = function (int $seconds) use ($userId): int {
            $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM password_reset_codes WHERE user_id = ? AND created_at > ?');
            $stmt->execute([$userId, date('Y-m-d H:i:s', time() - $seconds)]);
            return (int) $stmt->fetchColumn();
        };
        return $count(3600) < self::MAX_PER_HOUR && $count(86400) < self::MAX_PER_DAY;
    }

    private function issue(int $userId): string
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        // Kode lama yang belum dipakai dibatalkan: hanya kode terbaru yang berlaku.
        $this->pdo->prepare('UPDATE password_reset_codes SET used_at = ? WHERE user_id = ? AND used_at IS NULL')->execute([date('Y-m-d H:i:s'), $userId]);
        $this->pdo->prepare('INSERT INTO password_reset_codes (user_id, code_hash, attempts, expires_at, created_at) VALUES (?, ?, 0, ?, ?)')
            ->execute([$userId, self::hash($userId, $code), date('Y-m-d H:i:s', time() + self::TTL), date('Y-m-d H:i:s')]);
        return $code;
    }

    private function deliver(int $userId, string $username, string $phone, string $code): void
    {
        $logId = $this->logger->start($userId, null, 'auth.reset_code', $username);
        try {
            ($this->wa ?? new WhatsApp())->send($phone, "[CatPanel] Kode reset password Anda: $code\nBerlaku 10 menit. Jangan berikan kode ini kepada siapa pun, termasuk admin. Abaikan pesan ini bila Anda tidak memintanya.");
            $this->logger->success($logId, 'kode dikirim ke ' . WhatsApp::mask($phone));
        } catch (\Throwable $e) {
            $this->logger->fail($logId, $e->getMessage());
        }
    }

    private function recordRequest(?int $userId, ?string $ip, string $status): void
    {
        $this->pdo->prepare('INSERT INTO password_resets (user_id, ip, status, created_at) VALUES (?, ?, ?, ?)')
            ->execute([$userId, $ip, $status, date('Y-m-d H:i:s')]);
    }

    private static function hash(int $userId, string $code): string
    {
        return hash('sha256', "reset:$userId:$code");
    }
}
