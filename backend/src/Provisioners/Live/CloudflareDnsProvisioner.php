<?php

declare(strict_types=1);

namespace App\Provisioners\Live;

use App\Config;
use App\Provisioners\Contracts\DnsProvisioner;
use App\Provisioners\ProvisionException;

/** Mode live: Cloudflare API v4 lewat curl. Token hanya dibaca dari .env. */
final class CloudflareDnsProvisioner implements DnsProvisioner
{
    private const API = 'https://api.cloudflare.com/client/v4';

    public function isConfigured(): bool
    {
        foreach (['CF_API_TOKEN', 'CF_ZONE_ID', 'CF_TUNNEL_ID'] as $key) {
            $value = (string) Config::get($key, '');
            if ($value === '' || str_starts_with($value, 'isi_')) {
                return false;
            }
        }
        return true;
    }

    public function zoneName(): ?string
    {
        $zone = (string) Config::get('CF_ZONE_NAME', '');
        return $zone === '' || str_starts_with($zone, 'isi_') ? null : strtolower($zone);
    }

    public function tunnelTarget(): string
    {
        return Config::get('CF_TUNNEL_ID', '') . '.cfargotunnel.com';
    }

    public function createRecord(string $type, string $name, string $content, int $ttl, bool $proxied, ?int $priority): string
    {
        $body = ['type' => $type, 'name' => $name, 'content' => $content, 'ttl' => $ttl];
        if (in_array($type, ['A', 'AAAA', 'CNAME'], true)) {
            $body['proxied'] = $proxied;
        }
        if ($priority !== null) {
            $body['priority'] = $priority;
        }
        $result = $this->request('POST', '/zones/' . Config::get('CF_ZONE_ID') . '/dns_records', $body);
        return (string) ($result['id'] ?? '');
    }

    public function deleteRecord(string $recordId): void
    {
        if (preg_match('/^[a-f0-9]{32}$/', $recordId) !== 1) {
            throw new ProvisionException('id record Cloudflare tidak valid');
        }
        $this->request('DELETE', '/zones/' . Config::get('CF_ZONE_ID') . "/dns_records/$recordId");
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $body = null): array
    {
        if (!$this->isConfigured()) {
            throw new ProvisionException('Cloudflare belum dikonfigurasi (CF_API_TOKEN, CF_ZONE_ID, CF_TUNNEL_ID)');
        }
        $ch = curl_init(self::API . $path);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . Config::get('CF_API_TOKEN'),
                'Content-Type: application/json',
            ],
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
        }
        $raw = curl_exec($ch);
        $error = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            throw new ProvisionException("Cloudflare tidak bisa dihubungi: $error");
        }
        $data = json_decode((string) $raw, true);
        if (!is_array($data) || ($data['success'] ?? false) !== true) {
            $messages = array_map(static fn (array $e): string => (string) ($e['message'] ?? ''), $data['errors'] ?? []);
            throw new ProvisionException('Cloudflare menolak: ' . (implode('; ', $messages) ?: 'respons tidak dikenal'));
        }
        return is_array($data['result'] ?? null) ? $data['result'] : [];
    }
}
