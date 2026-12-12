<?php

declare(strict_types=1);

namespace App\Support;

use PDO;

/**
 * Mencatat setiap aksi provisioning ke tabel provisioning_logs:
 * start() → status pending, lalu success() atau fail().
 */
final class ProvisioningLogger
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function start(?int $userId, ?int $tenantId, string $action, string $target): int
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO provisioning_logs (user_id, tenant_id, action, target, status)
             VALUES (?, ?, ?, ?, 'pending')"
        );
        $stmt->execute([$userId, $tenantId, $action, $target]);
        return (int) $this->pdo->lastInsertId();
    }

    public function success(int $logId, string $message = ''): void
    {
        $this->finish($logId, 'success', $message);
    }

    public function fail(int $logId, string $message): void
    {
        $this->finish($logId, 'failed', $message);
    }

    private function finish(int $logId, string $status, string $message): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE provisioning_logs SET status = ?, message = ?, updated_at = NOW() WHERE id = ?'
        );
        $stmt->execute([$status, mb_substr(trim($message), 0, 2000), $logId]);
    }
}
