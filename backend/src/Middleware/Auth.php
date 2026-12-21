<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Database;
use App\Http\HttpException;
use App\Http\Request;

/** Mengecek token login (header Authorization: Bearer <token>). */
final class Auth
{
    public static function authenticate(Request $request): void
    {
        $token = $request->bearerToken();
        if ($token === null) {
            throw new HttpException(401, 'UNAUTHENTICATED', 'Silakan login terlebih dahulu');
        }

        $stmt = Database::connection()->prepare(
            'SELECT u.id, u.username, u.full_name, u.email, u.phone, u.role, u.tenant_id, u.google_sub, u.password_set, t.impersonated_by
             FROM api_tokens t JOIN users u ON u.id = t.user_id
             WHERE t.token_hash = ? AND t.expires_at > NOW()'
        );
        $stmt->execute([hash('sha256', $token)]);
        $user = $stmt->fetch();
        if ($user === false) {
            throw new HttpException(401, 'UNAUTHENTICATED', 'Token tidak valid atau sudah kedaluwarsa');
        }
        $user['google_linked'] = $user['google_sub'] !== null;
        $user['password_set'] = (int) $user['password_set'] === 1;
        unset($user['google_sub']);
        $request->user = $user;
    }

    public static function requireRole(Request $request, string $role): void
    {
        if (($request->user['role'] ?? null) !== $role) {
            throw new HttpException(403, 'FORBIDDEN', 'Anda tidak punya izin untuk aksi ini');
        }
    }
}
