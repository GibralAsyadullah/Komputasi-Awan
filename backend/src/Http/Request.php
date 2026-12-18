<?php

declare(strict_types=1);

namespace App\Http;

final class Request
{
    /** @var array<string, string> parameter dari pola route, mis. {id} */
    public array $params = [];

    /** @var array<string, mixed>|null user yang sedang login (diisi middleware Auth) */
    public ?array $user = null;

    /** @var array<string, mixed>|null */
    private ?array $jsonCache = null;

    /**
     * @param array<string, mixed>  $query
     * @param array<string, string> $headers kunci huruf kecil
     * @param array<string, mixed>  $form    isian form multipart ($_POST)
     * @param array<string, mixed>  $files   file upload ($_FILES)
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        private readonly array $headers = [],
        private readonly string $rawBody = '',
        public readonly array $form = [],
        public readonly array $files = [],
    ) {
    }

    public static function fromGlobals(): self
    {
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        $path = rtrim($path, '/') ?: '/';

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = (string) $value;
            }
        }
        foreach (['CONTENT_TYPE' => 'content-type', 'REDIRECT_HTTP_AUTHORIZATION' => 'authorization'] as $key => $name) {
            if (isset($_SERVER[$key]) && !isset($headers[$name])) {
                $headers[$name] = (string) $_SERVER[$key];
            }
        }

        return new self(
            strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            $path,
            $_GET,
            $headers,
            (string) file_get_contents('php://input'),
            $_POST,
            $_FILES,
        );
    }

    /** IP pengunjung. Di belakang Cloudflare Tunnel, IP asli ada di header CF-Connecting-IP. */
    public function clientIp(): ?string
    {
        $ip = $this->header('cf-connecting-ip') ?? ($_SERVER['REMOTE_ADDR'] ?? null);
        return is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function bearerToken(): ?string
    {
        $auth = $this->header('authorization') ?? '';
        return preg_match('/^Bearer\s+([A-Za-z0-9]+)$/', $auth, $m) === 1 ? $m[1] : null;
    }

    /** @return array<string, mixed> */
    public function json(): array
    {
        if ($this->jsonCache === null) {
            if (trim($this->rawBody) === '') {
                $this->jsonCache = [];
            } else {
                $data = json_decode($this->rawBody, true);
                if (!is_array($data) || array_is_list($data) && $data !== []) {
                    throw new HttpException(400, 'INVALID_JSON', 'Body harus berupa JSON object yang valid');
                }
                $this->jsonCache = $data;
            }
        }
        return $this->jsonCache;
    }

    public function isMultipart(): bool
    {
        return str_starts_with(strtolower($this->header('content-type') ?? ''), 'multipart/form-data');
    }

    /** Ambil isian dari body JSON, atau dari form jika request multipart. */
    public function input(string $key, mixed $default = null): mixed
    {
        if ($this->isMultipart()) {
            return $this->form[$key] ?? $default;
        }
        return $this->json()[$key] ?? $default;
    }

    public function param(string $key): string
    {
        return $this->params[$key] ?? '';
    }

    /** Parameter route berupa angka id, mis. /tenants/{id}. */
    public function intParam(string $key): int
    {
        $value = $this->param($key);
        if (!ctype_digit($value) || (int) $value < 1) {
            throw new HttpException(404, 'NOT_FOUND', 'Data tidak ditemukan');
        }
        return (int) $value;
    }
}
