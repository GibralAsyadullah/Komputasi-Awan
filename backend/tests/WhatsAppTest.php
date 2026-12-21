<?php

declare(strict_types=1);

namespace Tests;

use App\Config;
use App\Support\WhatsApp;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class WhatsAppTest extends TestCase
{
    protected function tearDown(): void
    {
        foreach (['WA_NOTIFY', 'WA_NOTIFY_CUSTOMERS'] as $k) {
            Config::set($k, '0');
        }
    }

    protected function setUp(): void
    {
        foreach (['WA_NOTIFY' => '1', 'WA_PROVIDER' => 'fonnte', 'WA_TOKEN' => 'rahasia-token', 'WA_ADMIN_NUMBER' => '081234567890'] as $k => $v) {
            Config::set($k, $v);
        }
    }

    public function testNormalizeNumbers(): void
    {
        self::assertSame('6281234567890', WhatsApp::normalize('0812-3456-7890'));
        self::assertSame('6281234567890', WhatsApp::normalize('+62 812 3456 7890'));
        self::assertSame('6281234567890', WhatsApp::normalize('81234567890'));
        self::assertSame('6281234567890', WhatsApp::normalize('6281234567890'));
        self::assertNull(WhatsApp::normalize('abc'));
        self::assertNull(WhatsApp::normalize('0812'));
        self::assertNull(WhatsApp::normalize(''));
        self::assertSame('6281•••••••90', WhatsApp::mask('6281234567890'));
    }

    public function testEnabledRequiresAllSettings(): void
    {
        self::assertTrue(WhatsApp::isEnabled());
        Config::set('WA_NOTIFY', '0');
        self::assertFalse(WhatsApp::isEnabled());
        Config::set('WA_NOTIFY', '1');
        Config::set('WA_TOKEN', 'isi_token_atau_apikey');
        self::assertFalse(WhatsApp::isEnabled(), 'token contoh belum diganti');
        Config::set('WA_TOKEN', 'x');
        Config::set('WA_ADMIN_NUMBER', 'kosong');
        self::assertFalse(WhatsApp::isEnabled());
        Config::set('WA_ADMIN_NUMBER', '081234567890');
        Config::set('WA_PROVIDER', 'lain');
        self::assertFalse(WhatsApp::isEnabled());
    }

    public function testFonnteRequest(): void
    {
        $seen = [];
        $wa = new WhatsApp(function (string $m, string $url, array $h, ?string $body) use (&$seen): array {
            $seen = compact('m', 'url', 'h', 'body');
            return ['status' => 200, 'body' => '{"status":true,"id":["1"]}'];
        });
        $wa->send('0812-3456-7890', "Halo\x00 dunia");
        self::assertSame('POST', $seen['m']);
        self::assertSame('https://api.fonnte.com/send', $seen['url']);
        self::assertSame(['Authorization' => 'rahasia-token'], $seen['h']);
        parse_str((string) $seen['body'], $form);
        self::assertSame('6281234567890', $form['target']);
        self::assertSame('Halo dunia', $form['message']);
    }

    public function testFonnteRejectionDoesNotLeakToken(): void
    {
        $wa = new WhatsApp(static fn (): array => ['status' => 200, 'body' => '{"status":false,"reason":"token invalid"}']);
        try {
            $wa->send('081234567890', 'tes');
            self::fail('harus gagal');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('token invalid', $e->getMessage());
            self::assertStringNotContainsString('rahasia-token', $e->getMessage());
        }
    }

    public function testCallMeBotRequest(): void
    {
        Config::set('WA_PROVIDER', 'callmebot');
        $seen = '';
        $wa = new WhatsApp(function (string $m, string $url) use (&$seen): array {
            $seen = $url;
            return ['status' => 200, 'body' => 'Message queued. You will receive it in a few seconds.'];
        });
        $wa->send('081234567890', 'Halo & selamat');
        self::assertStringStartsWith('https://api.callmebot.com/whatsapp.php?', $seen);
        parse_str((string) parse_url($seen, PHP_URL_QUERY), $q);
        self::assertSame('+6281234567890', $q['phone']);
        self::assertSame('Halo & selamat', $q['text']);
        self::assertFalse(WhatsApp::canMessageCustomers());
    }

    public function testCallMeBotError(): void
    {
        Config::set('WA_PROVIDER', 'callmebot');
        $wa = new WhatsApp(static fn (): array => ['status' => 200, 'body' => 'ERROR: APIKey is invalid']);
        $this->expectException(RuntimeException::class);
        $wa->send('081234567890', 'tes');
    }

    public function testInvalidTargetAndEmptyMessage(): void
    {
        $wa = new WhatsApp(static fn (): array => ['status' => 200, 'body' => '{"status":true}']);
        foreach ([['bukan-nomor', 'tes'], ['081234567890', " \n "]] as [$to, $msg]) {
            try {
                $wa->send($to, $msg);
                self::fail('harus gagal');
            } catch (RuntimeException) {
                self::assertTrue(true);
            }
        }
    }
}
