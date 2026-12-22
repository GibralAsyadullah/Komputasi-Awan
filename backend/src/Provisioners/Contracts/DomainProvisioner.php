<?php

declare(strict_types=1);

namespace App\Provisioners\Contracts;

/** Virtual host Nginx untuk domain tenant. */
interface DomainProvisioner
{
    /** @param string $documentRoot folder relatif di public_html ('' = public_html) */
    public function addDomain(string $slug, string $domain, string $documentRoot): string;

    public function removeDomain(string $slug, string $domain): string;

    /** Baris terakhir log website: $type 'error' atau 'access', $lines 10..500. */
    public function tailLog(string $slug, string $domain, string $type, int $lines): string;
}
