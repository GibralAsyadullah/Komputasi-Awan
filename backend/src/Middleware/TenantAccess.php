<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Http\HttpException;
use App\Http\Request;

/** Admin boleh semua tenant; customer hanya tenant miliknya sendiri. */
final class TenantAccess
{
    public static function check(Request $request, int $tenantId): void
    {
        if (($request->user['role'] ?? null) === 'admin') {
            return;
        }
        if ((int) ($request->user['tenant_id'] ?? 0) !== $tenantId) {
            throw new HttpException(403, 'FORBIDDEN', 'Anda tidak punya akses ke tenant ini');
        }
    }
}
