<?php

declare(strict_types=1);

/*
 * Front controller: SEMUA request API masuk ke sini.
 * Lokal : php -S localhost:8000 -t public public/index.php
 * Server: nginx → PHP-FPM pool "panel" → file ini
 */

use App\Config;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;

require dirname(__DIR__) . '/src/bootstrap.php';

try {
    /** @var App\Router $router */
    $router = require dirname(__DIR__) . '/src/routes.php';
    $response = $router->dispatch(Request::fromGlobals());
} catch (HttpException $e) {
    $response = Response::error($e->status, $e->errorCode, $e->getMessage(), $e->details);
} catch (PDOException $e) {
    error_log((string) $e);
    $response = Response::error(500, 'DATABASE_ERROR', Config::bool('APP_DEBUG')
        ? $e->getMessage()
        : 'Terjadi kesalahan database');
} catch (Throwable $e) {
    error_log((string) $e);
    $response = Response::error(500, 'INTERNAL_ERROR', Config::bool('APP_DEBUG')
        ? $e->getMessage()
        : 'Terjadi kesalahan pada server');
}

$response->send();
Response::finish();
