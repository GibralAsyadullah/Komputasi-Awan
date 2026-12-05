<?php

declare(strict_types=1);

use App\Controllers\AuthController;
use App\Controllers\HealthController;
use App\Controllers\LogController;
use App\Controllers\ServiceController;
use App\Controllers\TenantController;
use App\Router;

/*
 * Daftar endpoint API v1. Tambahkan endpoint fitur baru di sini.
 * Lihat CLAUDE.md bagian 5 untuk desain lengkap.
 */
$r = new Router();
$v1 = '/api/v1';

$r->add('GET', "$v1/health", [HealthController::class, 'show'], ['auth' => false]);

$r->add('POST', "$v1/auth/login", [AuthController::class, 'login'], ['auth' => false]);
$r->add('POST', "$v1/auth/logout", [AuthController::class, 'logout']);
$r->add('GET', "$v1/auth/me", [AuthController::class, 'me']);

$r->add('GET', "$v1/tenants", [TenantController::class, 'index']);
$r->add('POST', "$v1/tenants", [TenantController::class, 'store'], ['role' => 'admin']);
$r->add('GET', "$v1/tenants/{id}", [TenantController::class, 'show'], ['tenant' => 'id']);
$r->add('DELETE', "$v1/tenants/{id}", [TenantController::class, 'destroy'], ['role' => 'admin']);

$r->add('GET', "$v1/tenants/{id}/services", [ServiceController::class, 'status'], ['tenant' => 'id']);
$r->add('POST', "$v1/tenants/{id}/services/{action}", [ServiceController::class, 'control'], ['tenant' => 'id']);

$r->add('GET', "$v1/logs", [LogController::class, 'index']);

return $r;
