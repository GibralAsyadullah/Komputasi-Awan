<?php

declare(strict_types=1);

/*
 * Dipanggil pertama oleh public/index.php dan skrip CLI.
 * - autoload class App\... dari folder src/ (tanpa Composer)
 * - membaca file .env di root repo
 * - semua warning PHP diubah menjadi exception supaya tidak diam-diam terlewat
 */

spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

App\Config::load(dirname(__DIR__, 2) . '/.env');

date_default_timezone_set(App\Config::get('APP_TIMEZONE', 'Asia/Jakarta'));
error_reporting(E_ALL);
ini_set('display_errors', '0');

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});
