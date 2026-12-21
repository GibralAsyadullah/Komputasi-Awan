<?php

declare(strict_types=1);

namespace Tests;

use App\Support\DomainCheck;
use PHPUnit\Framework\TestCase;

final class DomainCheckTest extends TestCase
{
    /**
     * @param array<string, list<string>> $ns   host => nameserver
     * @param array<string, list<string>> $addr host => alamat A
     */
    private function checker(array $ns = [], array $addr = [], ?string $zone = 'cat-server.my.id'): DomainCheck
    {
        return new DomainCheck($zone, static function (string $host, int $type) use ($ns, $addr): array {
            return match ($type) {
                DNS_NS => array_map(static fn (string $t): array => ['target' => $t], $ns[$host] ?? []),
                DNS_A => array_map(static fn (string $ip): array => ['ip' => $ip], $addr[$host] ?? []),
                default => [],
            };
        });
    }

    public function testSubdomainOfOurZoneIsInternal(): void
    {
        $c = $this->checker();
        self::assertSame('internal', $c->check('toko.cat-server.my.id')['state']);
        self::assertSame('internal', $c->check('cat-server.my.id')['state']);
        self::assertSame('not_found', $c->check('evilcat-server.my.id')['state'], 'akhiran mirip bukan subdomain');
    }

    public function testUnknownDomain(): void
    {
        self::assertSame('not_found', $this->checker()->check('tidakada.example')['state']);
    }

    public function testNameserversNotCloudflareYet(): void
    {
        $r = $this->checker(['tokoku.com' => ['ns1.registrar.id', 'ns2.registrar.id']])->check('tokoku.com');
        self::assertSame('waiting', $r['state']);
        self::assertFalse($r['cloudflare']);
        self::assertStringContainsString('ns1.registrar.id', $r['message']);
    }

    public function testCloudflareNameserversButNotConnected(): void
    {
        $r = $this->checker(['tokoku.com' => ['ada.ns.cloudflare.com.', 'bob.ns.cloudflare.com.']])->check('tokoku.com');
        self::assertSame('ns_ok', $r['state']);
        self::assertTrue($r['cloudflare']);
        self::assertSame(['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com'], $r['nameservers']);
    }

    public function testLiveWhenCloudflareAndHasAddress(): void
    {
        $r = $this->checker(['tokoku.com' => ['ada.ns.cloudflare.com']], ['tokoku.com' => ['104.21.1.1']])->check('TokoKu.com');
        self::assertSame('live', $r['state']);
        self::assertSame(['104.21.1.1'], $r['addresses']);
    }

    public function testSubdomainUsesParentNameservers(): void
    {
        $r = $this->checker(['tokoku.com' => ['ada.ns.cloudflare.com']], ['blog.tokoku.com' => ['104.21.1.1']])->check('blog.tokoku.com');
        self::assertSame('live', $r['state']);
        self::assertSame(['ada.ns.cloudflare.com'], $r['nameservers']);
    }

    public function testNoZoneConfiguredTreatsEverythingAsExternal(): void
    {
        self::assertSame('not_found', $this->checker([], [], null)->check('cat-server.my.id')['state']);
    }
}
