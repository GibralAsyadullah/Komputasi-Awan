<?php

declare(strict_types=1);

namespace App\Support;

use App\Config;
use RuntimeException;

/**
 * Pengirim notifikasi WhatsApp lewat gateway pihak ketiga (bukan API resmi Meta).
 *
 * Driver:
 *  - fonnte   : https://fonnte.com  (token; bisa mengirim ke admin dan pelanggan)
 *  - callmebot: https://www.callmebot.com  (gratis, hanya ke nomor admin sendiri yang sudah mengaktifkan API key)
 *
 * Alamat API dikunci di kode (bukan dari input pengguna) sehingga tidak bisa dipakai untuk SSRF.
 * Token/API key hanya dari .env dan tidak pernah ikut ke pesan error atau log.
 */
final class WhatsApp
{
    public const PROVIDERS = ['fonnte', 'callmebot'];

    /** @var callable(string, string, array<string, string>, ?string): array{status: int, body: string} */
    private $http;

    /**
     * @param callable(string, string, array<string, string>, ?string): array{status: int, body: string}|null $http
     *        (method, url, headers, body) → respons; bawaan memakai cURL (timeout pendek)
     */
    public function __construct(?callable $http = null)
    {
        $this->http = $http ?? self::curl(...);
    }

    public static function provider(): string
    {
        return strtolower((string) Config::get('WA_PROVIDER', 'fonnte'));
    }

    /** Aktif bila WA_NOTIFY=1, driver dikenal, kredensial dan nomor admin terisi. */
    public static function isEnabled(): bool
    {
        if (!Config::bool('WA_NOTIFY')) {
            return false;
        }
        $key = (string) Config::get('WA_TOKEN', '');
        return in_array(self::provider(), self::PROVIDERS, true) && $key !== '' && !str_starts_with($key, 'isi_')
            && self::normalize((string) Config::get('WA_ADMIN_NUMBER', '')) !== null;
    }

    /** Hanya Fonnte yang bisa mengirim ke nomor selain milik admin. */
    public static function canMessageCustomers(): bool
    {
        return self::provider() === 'fonnte';
    }

    /** Nomor Indonesia/internasional → format 628xxx (tanpa + atau spasi); null bila tidak valid. */
    public static function normalize(string $number): ?string
    {
        $digits = preg_replace('/\D+/', '', $number) ?? '';
        if ($digits === '') {
            return null;
        }
        if (str_starts_with($digits, '0')) {
            $digits = '62' . substr($digits, 1);
        } elseif (str_starts_with($digits, '8')) {
            $digits = '62' . $digits;
        }
        return preg_match('/^[1-9]\d{8,14}$/', $digits) === 1 ? $digits : null;
    }

    /** 628123456789 → 6281••••••89 (untuk ditampilkan di panel). */
    public static function mask(string $number): string
    {
        return strlen($number) < 8 ? '••••' : substr($number, 0, 4) . str_repeat('•', strlen($number) - 6) . substr($number, -2);
    }

    /** @throws RuntimeException bila gagal (pesan aman ditampilkan, tanpa kredensial) */
    public function send(string $to, string $message): void
    {
        $number = self::normalize($to) ?? throw new RuntimeException('Nomor WhatsApp tujuan tidak valid');
        $message = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $message));
        $message = mb_substr($message, 0, 1000);
        if ($message === '') {
            throw new RuntimeException('Pesan kosong');
        }
        $key = (string) Config::get('WA_TOKEN', '');
        if ($key === '') {
            throw new RuntimeException('WA_TOKEN belum diisi di .env');
        }

        match (self::provider()) {
            'fonnte' => $this->fonnte($key, $number, $message),
            'callmebot' => $this->callmebot($key, $number, $message),
            default => throw new RuntimeException('WA_PROVIDER tidak dikenal (pilih fonnte atau callmebot)'),
        };
    }

    private function fonnte(string $token, string $number, string $message): void
    {
        $res = ($this->http)('POST', 'https://api.fonnte.com/send', ['Authorization' => $token],
            http_build_query(['target' => $number, 'message' => $message, 'countryCode' => '62']));
        $data = json_decode($res['body'], true);
        if ($res['status'] !== 200 || !is_array($data) || ($data['status'] ?? false) !== true) {
            $reason = is_array($data) && is_string($data['reason'] ?? null) ? $data['reason'] : "HTTP {$res['status']}";
            throw new RuntimeException('Fonnte menolak: ' . mb_substr($reason, 0, 120));
        }
    }

    private function callmebot(string $apiKey, string $number, string $message): void
    {
        $res = ($this->http)('GET', 'https://api.callmebot.com/whatsapp.php?' . http_build_query(['phone' => '+' . $number, 'text' => $message, 'apikey' => $apiKey]), [], null);
        if ($res['status'] !== 200 || stripos($res['body'], 'error') !== false) {
            throw new RuntimeException('CallMeBot menolak: HTTP ' . $res['status'] . ' ' . mb_substr(trim(strip_tags($res['body'])), 0, 100));
        }
    }

    /** @return array{status: int, body: string} */
    private static function curl(string $method, string $url, array $headers, ?string $body): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('Ekstensi cURL PHP belum aktif');
        }
        $ch = curl_init($url);
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = "$name: $value";
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 6,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => $lines,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            throw new RuntimeException('Gateway WhatsApp tidak bisa dihubungi (' . mb_substr($error, 0, 80) . ')');
        }
        return ['status' => $status, 'body' => (string) $raw];
    }
}
