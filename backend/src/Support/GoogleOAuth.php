<?php

declare(strict_types=1);

namespace App\Support;

use App\Config;
use RuntimeException;

/**
 * Klien OAuth 2.0 Google (authorization code + PKCE) tanpa pustaka: hanya redirect dan satu panggilan server-ke-server.
 *
 * Alamat Google dikunci di kode. ID token diterima LANGSUNG dari endpoint token Google lewat TLS
 * (bukan dari browser), jadi cukup divalidasi klaimnya (iss, aud, exp, nonce, email_verified) sesuai panduan Google.
 * Client secret hanya di .env dan tidak pernah masuk pesan error.
 */
final class GoogleOAuth
{
    private const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    /** @var callable(string, string, array<string, string>, ?string): array{status: int, body: string} */
    private $http;

    /** @param callable(string, string, array<string, string>, ?string): array{status: int, body: string}|null $http */
    public function __construct(?callable $http = null)
    {
        $this->http = $http ?? self::curl(...);
    }

    public static function isEnabled(): bool
    {
        $id = (string) Config::get('GOOGLE_CLIENT_ID', '');
        $secret = (string) Config::get('GOOGLE_CLIENT_SECRET', '');
        $redirect = (string) Config::get('GOOGLE_REDIRECT_URI', '');
        return $id !== '' && $secret !== '' && !str_starts_with($id, 'isi_') && !str_starts_with($secret, 'isi_')
            && str_starts_with($redirect, 'http') && parse_url($redirect, PHP_URL_HOST) !== null;
    }

    /** Alamat frontend panel (skema + host dari GOOGLE_REDIRECT_URI), untuk mengarahkan pengguna kembali. */
    public static function panelBase(): string
    {
        $parts = parse_url((string) Config::get('GOOGLE_REDIRECT_URI', '')) ?: [];
        return ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? 'localhost') . (isset($parts['port']) ? ':' . $parts['port'] : '') . '/';
    }

    public static function randomToken(int $bytes = 32): string
    {
        return bin2hex(random_bytes($bytes));
    }

    /** code_challenge S256 untuk PKCE. */
    public static function challenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    public function authUrl(string $state, string $verifier, string $nonce): string
    {
        return self::AUTH_URL . '?' . http_build_query([
            'client_id' => Config::get('GOOGLE_CLIENT_ID'),
            'redirect_uri' => Config::get('GOOGLE_REDIRECT_URI'),
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => self::challenge($verifier),
            'code_challenge_method' => 'S256',
            'prompt' => 'select_account',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Tukar kode dengan ID token lalu validasi.
     *
     * @return array{sub: string, email: string, name: string}
     * @throws RuntimeException pesan aman ditampilkan (tanpa rahasia)
     */
    public function claimsFromCode(string $code, string $verifier, string $nonce): array
    {
        $res = ($this->http)('POST', self::TOKEN_URL, ['Content-Type' => 'application/x-www-form-urlencoded'], http_build_query([
            'code' => $code,
            'client_id' => Config::get('GOOGLE_CLIENT_ID'),
            'client_secret' => Config::get('GOOGLE_CLIENT_SECRET'),
            'redirect_uri' => Config::get('GOOGLE_REDIRECT_URI'),
            'grant_type' => 'authorization_code',
            'code_verifier' => $verifier,
        ]));
        $data = json_decode($res['body'], true);
        if ($res['status'] !== 200 || !is_array($data) || !is_string($data['id_token'] ?? null)) {
            throw new RuntimeException('Google menolak permintaan masuk (kode kedaluwarsa atau pengaturan OAuth belum benar)');
        }
        return self::validate(self::payload($data['id_token']), $nonce);
    }

    /** @return array<string, mixed> */
    private static function payload(string $jwt): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new RuntimeException('Respons Google tidak valid');
        }
        $json = base64_decode(strtr($parts[1], '-_', '+/'), true);
        $payload = $json === false ? null : json_decode($json, true);
        if (!is_array($payload)) {
            throw new RuntimeException('Respons Google tidak valid');
        }
        return $payload;
    }

    /**
     * @param array<string, mixed> $p
     * @return array{sub: string, email: string, name: string}
     */
    public static function validate(array $p, string $nonce): array
    {
        if (!in_array($p['iss'] ?? '', ['https://accounts.google.com', 'accounts.google.com'], true)
            || ($p['aud'] ?? '') !== Config::get('GOOGLE_CLIENT_ID')
            || (int) ($p['exp'] ?? 0) < time()
            || !hash_equals($nonce, (string) ($p['nonce'] ?? ''))) {
            throw new RuntimeException('Data masuk dari Google tidak valid');
        }
        $email = strtolower(trim((string) ($p['email'] ?? '')));
        $verified = ($p['email_verified'] ?? false) === true || ($p['email_verified'] ?? '') === 'true';
        $sub = (string) ($p['sub'] ?? '');
        if (!$verified || $email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false || preg_match('/^\d{5,40}$/', $sub) !== 1) {
            throw new RuntimeException('Email Google belum terverifikasi');
        }
        return ['sub' => $sub, 'email' => $email, 'name' => trim((string) ($p['name'] ?? ''))];
    }

    /** @return array{status: int, body: string} */
    private static function curl(string $method, string $url, array $headers, ?string $body): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('Ekstensi cURL PHP belum aktif');
        }
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = "$name: $value";
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_HTTPHEADER => $lines,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            throw new RuntimeException('Google tidak bisa dihubungi (' . mb_substr($error, 0, 80) . ')');
        }
        return ['status' => $status, 'body' => (string) $raw];
    }
}
