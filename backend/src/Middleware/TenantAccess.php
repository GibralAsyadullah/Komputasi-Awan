<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Database;
use App\Http\HttpException;
use App\Http\Request;
use PDO;

/**
 * Admin boleh semua tenant. Customer hanya tenant miliknya (tenants.owner_id, atau tautan lama users.tenant_id).
 * Tenant yang ditangguhkan hanya bisa dilihat (GET) dan diperpanjang, tidak bisa diubah.
 */
final class TenantAccess
{
    public static function check(Request $request, int $tenantId, ?PDO $pdo = null): void
    {
        if (($request->user['role'] ?? null) === 'admin') {
            return;
        }
        $stmt = ($pdo ?? Database::connection())->prepare('SELECT owner_id, status FROM tenants WHERE id = ?');
        $stmt->execute([$tenantId]);
        $tenant = $stmt->fetch();

        $userId = (int) ($request->user['id'] ?? 0);
        $isOwner = $tenant !== false && $userId > 0 && (int) ($tenant['owner_id'] ?? 0) === $userId;
        $isLegacy = (int) ($request->user['tenant_id'] ?? 0) === $tenantId;
        if (!$isOwner && !$isLegacy) {
            throw new HttpException(403, 'FORBIDDEN', 'Anda tidak punya akses ke layanan ini');
        }
        if ($tenant !== false && $tenant['status'] === 'suspended'
            && $request->method !== 'GET' && !str_ends_with($request->path, '/renew')) {
            throw new HttpException(403, 'TENANT_SUSPENDED', 'Layanan ditangguhkan karena masa aktif habis. Perpanjang di menu Tagihan untuk mengaktifkannya kembali.');
        }
    }
}
