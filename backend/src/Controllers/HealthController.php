<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Config;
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
            // Tautan layanan pendukung (Tahap 1.2): Web Terminal & phpMyAdmin.
            'links' => [
                'terminal' => Config::get('TERMINAL_URL') ?: null,
                'phpmyadmin' => Config::get('PHPMYADMIN_URL') ?: null,
            ],
            'time' => date('c'),
        ], $db === 'ok' ? 200 : 503);
    }
}
