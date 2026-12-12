<?php

declare(strict_types=1);

namespace App\Provisioners\Contracts;

/** Record DNS (Cloudflare). */
interface DnsProvisioner
{
    /** Apakah DNS otomatis bisa dipakai (live: token Cloudflare sudah diisi). */
    public function isConfigured(): bool;

    /** Nama zona Cloudflare, mis. "domainanda.my.id"; null = tidak dibatasi. */
    public function zoneName(): ?string;

    /** Target CNAME otomatis untuk domain baru (Cloudflare Tunnel). */
    public function tunnelTarget(): string;

    /** @return string id record di Cloudflare */
    public function createRecord(string $type, string $name, string $content, int $ttl, bool $proxied, ?int $priority): string;

    public function deleteRecord(string $recordId): void;
}
