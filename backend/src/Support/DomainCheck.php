<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Pemeriksa DNS untuk domain milik sendiri (di luar zona Cat-Server).
 *
 * Hanya MEMBACA DNS publik (tidak membuka koneksi ke domain tersebut), sehingga aman dari SSRF.
 * Alur penyambungan: pelanggan mengganti nameserver domainnya ke Cloudflare milik Cat-Server,
 * admin menambahkan domain sebagai zona + rute tunnel, lalu hasilnya bisa dicek lewat sini.
 */
final class DomainCheck
{
    /** @var callable(string, int): array<int, array<string, mixed>> */
    private $lookup;

    /**
     * @param callable(string, int): array<int, array<string, mixed>>|null $lookup pencari DNS (bawaan: dns_get_record)
     * @param string|null $zone zona milik Cat-Server, mis. cat-server.my.id
     */
    public function __construct(private readonly ?string $zone, ?callable $lookup = null)
    {
        $this->lookup = $lookup ?? static function (string $host, int $type): array {
            if (!function_exists('dns_get_record')) {
                return [];
            }
            $records = @dns_get_record($host, $type);
            return is_array($records) ? $records : [];
        };
    }

    public function isInternal(string $domain): bool
    {
        return $this->zone !== null && ($domain === $this->zone || str_ends_with($domain, '.' . $this->zone));
    }

    /**
     * @return array{domain: string, state: string, message: string, nameservers: list<string>, cloudflare: bool, addresses: list<string>, checked_at: string}
     */
    public function check(string $domain): array
    {
        $domain = strtolower($domain);
        $base = ['domain' => $domain, 'nameservers' => [], 'cloudflare' => false, 'addresses' => [], 'checked_at' => date('c')];
        if ($this->isInternal($domain)) {
            return $base + ['state' => 'internal', 'message' => "Subdomain {$this->zone}: DNS diatur otomatis oleh Cat-Server, tidak perlu langkah tambahan."];
        }

        $ns = $this->nameservers($domain);
        $base['nameservers'] = $ns;
        if ($ns === []) {
            return $base + ['state' => 'not_found', 'message' => 'Domain belum ditemukan di DNS. Periksa penulisan nama domain dan pastikan sudah terdaftar (aktif) di registrar.'];
        }

        $cloudflare = false;
        foreach ($ns as $host) {
            $cloudflare = $cloudflare || str_ends_with($host, '.ns.cloudflare.com');
        }
        $base['cloudflare'] = $cloudflare;
        if (!$cloudflare) {
            return $base + ['state' => 'waiting', 'message' => 'Nameserver domain masih ' . implode(', ', $ns) . ' (bukan Cloudflare). Ganti nameserver sesuai yang diberikan admin, lalu cek lagi nanti (bisa butuh beberapa menit sampai beberapa jam).'];
        }

        $addresses = $this->addresses($domain);
        $base['addresses'] = $addresses;
        if ($addresses === []) {
            return $base + ['state' => 'ns_ok', 'message' => 'Nameserver sudah di Cloudflare, tetapi domain belum diarahkan ke server. Admin perlu menyambungkannya; hubungi lewat Chat bila belum dikabari.'];
        }
        return $base + ['state' => 'live', 'message' => 'DNS sudah mengarah lewat Cloudflare. Website seharusnya sudah bisa dibuka; bila belum, tunggu beberapa menit lalu muat ulang.'];
    }

    /**
     * Nameserver domain; untuk subdomain, naik ke induknya sampai ketemu (mis. blog.tokoku.com → tokoku.com).
     *
     * @return list<string>
     */
    private function nameservers(string $domain): array
    {
        $labels = explode('.', $domain);
        while (count($labels) >= 2) {
            $found = [];
            foreach (($this->lookup)(implode('.', $labels), DNS_NS) as $record) {
                if (isset($record['target']) && is_string($record['target'])) {
                    $found[] = strtolower(rtrim($record['target'], '.'));
                }
            }
            if ($found !== []) {
                sort($found);
                return array_values(array_unique($found));
            }
            array_shift($labels);
        }
        return [];
    }

    /** @return list<string> alamat (A/AAAA) atau tujuan CNAME yang dikembalikan DNS */
    private function addresses(string $domain): array
    {
        $out = [];
        foreach ([DNS_A => 'ip', DNS_AAAA => 'ipv6', DNS_CNAME => 'target'] as $type => $field) {
            foreach (($this->lookup)($domain, $type) as $record) {
                if (isset($record[$field]) && is_string($record[$field]) && $record[$field] !== '') {
                    $out[] = strtolower(rtrim($record[$field], '.'));
                }
            }
        }
        return array_values(array_unique($out));
    }
}
