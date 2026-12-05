<?php

declare(strict_types=1);

namespace App\Provisioners\DryRun;

use App\Config;
use App\Provisioners\Contracts\DnsProvisioner;

/** Mode dryrun: record DNS hanya disimpan di database panel, id Cloudflare palsu. */
final class DryRunDnsProvisioner implements DnsProvisioner
{
    public function isConfigured(): bool
    {
        return true;
    }

    public function zoneName(): ?string
    {
        $zone = (string) Config::get('CF_ZONE_NAME', '');
        return $zone === '' || str_starts_with($zone, 'isi_') ? null : strtolower($zone);
    }

    public function tunnelTarget(): string
    {
        return 'dryrun-tunnel.cfargotunnel.com';
    }

    public function createRecord(string $type, string $name, string $content, int $ttl, bool $proxied, ?int $priority): string
    {
        return 'dryrun-' . bin2hex(random_bytes(8));
    }

    public function deleteRecord(string $recordId): void
    {
    }
}
