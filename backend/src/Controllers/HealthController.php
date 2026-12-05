<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Database;
use App\Http\Request;
use App\Http\Response;
use App\Provisioners\ProvisionerFactory;
use Throwable;

/** GET /api/v1/health — cek cepat apakah API dan database hidup. */
final class HealthController
{
    public function show(Request $request): Response
    {
        try {
            Database::connection()->query('SELECT 1');
            $db = 'ok';
        } catch (Throwable) {
            $db = 'error';
        }
        return Response::json([
            'status' => $db === 'ok' ? 'ok' : 'degraded',
            'database' => $db,
            'provisioner_mode' => ProvisionerFactory::mode(),
            'time' => date('c'),
        ], $db === 'ok' ? 200 : 503);
    }
}
