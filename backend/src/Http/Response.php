<?php

declare(strict_types=1);

namespace App\Http;

use App\Config;

final class Response
{
    private ?string $downloadPath = null;
    private string $downloadName = '';
    private bool $inline = false;
    private ?string $csv = null;
    private ?string $location = null;

    public function __construct(
        private readonly mixed $data,
        private readonly int $status = 200,
    ) {
    }

    /** Kirim file sebagai unduhan (dipakai fitur Files). */
    public static function download(string $absolutePath, string $name, bool $inline = false): self
    {
        $response = new self(null, 200);
        $response->downloadPath = $absolutePath;
        $response->downloadName = $name;
        $response->inline = $inline;
        return $response;
    }

    /** Kirim teks CSV sebagai unduhan (laporan admin). */
    public static function csv(string $content, string $name): self
    {
        $response = new self(null, 200);
        $response->csv = $content;
        $response->downloadName = $name;
        return $response;
    }

    public static function json(mixed $data, int $status = 200): self
    {
        return new self($data, $status);
    }

    /** Arahkan browser ke alamat lain (dipakai alur masuk dengan Google). */
    public static function redirect(string $url): self
    {
        $response = new self(null, 302);
        $response->location = $url;
        return $response;
    }

    public static function noContent(): self
    {
        return new self(null, 204);
    }

    /** @param array<string, mixed> $details */
    public static function error(int $status, string $code, string $message, array $details = []): self
    {
        $error = ['code' => $code, 'message' => $message];
        if ($details !== []) {
            $error['details'] = $details;
        }
        return new self(['error' => $error], $status);
    }

    /** @var list<callable(): void> */
    private static array $afterSend = [];

    /** Jalankan pekerjaan lambat (mis. kirim notifikasi) SETELAH respons sampai ke klien. */
    public static function afterSend(callable $job): void
    {
        self::$afterSend[] = $job;
    }

    /** Dipanggil front controller setelah send(): lepaskan koneksi klien lalu jalankan pekerjaan tertunda. */
    public static function finish(): void
    {
        if (self::$afterSend === []) {
            return;
        }
        ignore_user_abort(true);
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        }
        $jobs = self::$afterSend;
        self::$afterSend = [];
        foreach ($jobs as $job) {
            try {
                $job();
            } catch (\Throwable $e) {
                error_log('afterSend: ' . $e->getMessage());
            }
        }
    }

    public function status(): int
    {
        return $this->status;
    }

    public function data(): mixed
    {
        return $this->data;
    }

    public function send(): void
    {
        http_response_code($this->status);
        header('X-Content-Type-Options: nosniff');

        // CORS_ORIGIN boleh berisi beberapa origin dipisah koma; hanya origin yang cocok yang dibalas.
        $allowed = array_filter(array_map('trim', explode(',', (string) Config::get('CORS_ORIGIN', ''))));
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        if ($origin !== '' && in_array($origin, $allowed, true)) {
            header('Access-Control-Allow-Origin: ' . $origin);
            header('Vary: Origin');
            header('Access-Control-Allow-Headers: Authorization, Content-Type');
            header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
        }

        if ($this->location !== null) {
            header('Location: ' . str_replace(["\r", "\n"], '', $this->location));
            header('Cache-Control: no-store');
            return;
        }

        if ($this->csv !== null) {
            $ascii = preg_replace('/[^A-Za-z0-9._-]/', '_', $this->downloadName) ?: 'laporan.csv';
            header('Content-Type: text/csv; charset=utf-8');
            header("Content-Disposition: attachment; filename=\"$ascii\"");
            header('Access-Control-Expose-Headers: Content-Disposition');
            echo "\xEF\xBB\xBF" . $this->csv;   // BOM agar Excel membaca UTF-8
            return;
        }

        if ($this->downloadPath !== null) {
            $ascii = preg_replace('/[^A-Za-z0-9._-]/', '_', $this->downloadName) ?: 'download';
            $mime = $this->inline ? (string) (new \finfo(FILEINFO_MIME_TYPE))->file($this->downloadPath) : '';
            $inlineOk = in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true);
            header('Content-Type: ' . ($inlineOk ? $mime : 'application/octet-stream'));
            header('Content-Length: ' . (string) filesize($this->downloadPath));
            header('Content-Disposition: ' . ($inlineOk ? 'inline' : 'attachment') . "; filename=\"$ascii\"; filename*=UTF-8''" . rawurlencode($this->downloadName));
            header('Access-Control-Expose-Headers: Content-Disposition');
            readfile($this->downloadPath);
            return;
        }

        header('Content-Type: application/json; charset=utf-8');
        if ($this->status !== 204) {
            echo json_encode($this->data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
    }
}
