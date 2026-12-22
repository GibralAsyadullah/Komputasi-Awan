<?php

declare(strict_types=1);

namespace Tests;

use App\Config;
use App\Http\HttpException;
use App\Services\PasswordResetService;
use App\Support\ProvisioningLogger;
use App\Support\WhatsApp;
use PDO;
use PHPUnit\Framework\TestCase;

final class PasswordResetTest extends TestCase
{
    private PDO $pdo;
    /** @var list<array<string, string>> */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->pdo = TestDatabase::create();
        $this->pdo->exec("INSERT INTO users (id, username, full_name, email, phone, password_hash, role) VALUES
            (101, 'rbudi', 'Budi', 'rb@reset.test', '081234567890', 'x', 'customer'),
            (102, 'radm', 'Admin', 'ra@reset.test', '081200000001', 'x', 'admin'),
            (103, 'rtanpa', 'Tanpa HP', 'rt@reset.test', '', 'x', 'customer')");
        $this->pdo->exec("INSERT INTO api_tokens (user_id, token_hash, expires_at) VALUES (101, 'abc', '2999-01-01 00:00:00')");
        foreach (['WA_NOTIFY' => '1', 'WA_PROVIDER' => 'fonnte', 'WA_TOKEN' => 'tok', 'WA_ADMIN_NUMBER' => '081299999999'] as $k => $v) {
            Config::set($k, $v);
        }
        $this->sent = [];
    }

    protected function tearDown(): void
    {
        Config::set('WA_NOTIFY', '0');
    }

    private function service(): PasswordResetService
    {
        $wa = new WhatsApp(function (string $m, string $url, array $h, ?string $body): array {
            parse_str((string) $body, $f);
            $this->sent[] = $f;
            return ['status' => 200, 'body' => '{"status":true}'];
        });
        return new PasswordResetService($this->pdo, new ProvisioningLogger($this->pdo), $wa);
    }

    private function lastCode(): string
    {
        preg_match('/: (\d{6})/', end($this->sent)['message'], $m);
        return $m[1];
    }

    private function expectInvalid(callable $fn): void
    {
        try {
            $fn();
            self::fail('seharusnya ditolak');
        } catch (HttpException $e) {
            self::assertSame('INVALID_CODE', $e->errorCode);
        }
    }

    public function testCodeSentToRegisteredNumberAndResetsPasswordAndRevokesSessions(): void
    {
        $svc = $this->service();
        $svc->request('rbudi', '1.1.1.1');
        self::assertCount(1, $this->sent);
        self::assertSame('6281234567890', $this->sent[0]['target']);
        self::assertStringContainsString('Kode reset password', $this->sent[0]['message']);

        $svc->confirm('rb@reset.test', $this->lastCode(), 'passwordbaru1');
        self::assertTrue(password_verify('passwordbaru1', (string) $this->pdo->query('SELECT password_hash FROM users WHERE id = 101')->fetchColumn()));
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM api_tokens WHERE user_id = 101')->fetchColumn(), 'sesi lama dicabut');
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM password_resets WHERE status = 'pending'")->fetchColumn(), 'tidak masuk antrean admin');
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM provisioning_logs WHERE action = 'auth.password_reset' AND status = 'success'")->fetchColumn());
        self::assertStringNotContainsString($this->lastCode(), (string) $this->pdo->query('SELECT group_concat(message) FROM provisioning_logs')->fetchColumn(), 'kode tidak masuk log');
    }

    public function testCodeIsSingleUse(): void
    {
        $svc = $this->service();
        $svc->request('rbudi', null);
        $code = $this->lastCode();
        $svc->confirm('rbudi', $code, 'passwordbaru1');
        $this->expectInvalid(fn () => $svc->confirm('rbudi', $code, 'passwordlain22'));
    }

    public function testWrongCodeBurnsAfterFiveAttempts(): void
    {
        $svc = $this->service();
        $svc->request('rbudi', null);
        $good = $this->lastCode();
        $bad = $good === '000000' ? '000001' : '000000';
        for ($i = 0; $i < 5; $i++) {
            $this->expectInvalid(fn () => $svc->confirm('rbudi', $bad, 'passwordbaru1'));
        }
        $this->expectInvalid(fn () => $svc->confirm('rbudi', $good, 'passwordbaru1'));   // sudah hangus walau benar
        self::assertSame('x', (string) $this->pdo->query('SELECT password_hash FROM users WHERE id = 101')->fetchColumn());
    }

    public function testExpiredCodeRejected(): void
    {
        $svc = $this->service();
        $svc->request('rbudi', null);
        $this->pdo->exec("UPDATE password_reset_codes SET expires_at = '2000-01-01 00:00:00'");
        $this->expectInvalid(fn () => $svc->confirm('rbudi', $this->lastCode(), 'passwordbaru1'));
    }

    public function testNewRequestInvalidatesOlderCode(): void
    {
        $svc = $this->service();
        $svc->request('rbudi', null);
        $old = $this->lastCode();
        $svc->request('rbudi', null);
        $new = $this->lastCode();
        if ($old !== $new) {
            $this->expectInvalid(fn () => $svc->confirm('rbudi', $old, 'passwordbaru1'));
        }
        $svc->confirm('rbudi', $new, 'passwordbaru1');
        self::assertTrue(true);
    }

    public function testPerAccountLimitThreePerHour(): void
    {
        $svc = $this->service();
        for ($i = 0; $i < 5; $i++) {
            $svc->request('rbudi', null);
        }
        self::assertCount(3, $this->sent, 'maksimal 3 kode per jam, sisanya diam-diam diabaikan');
    }

    public function testUnknownAdminAndNoPhoneNeverSendAndLookTheSame(): void
    {
        $svc = $this->service();
        $svc->request('tidakada', null);
        $svc->request('radm', null);            // admin tidak bisa direset lewat sini
        self::assertSame([], $this->sent);
        $svc->request('rtanpa', null);        // tanpa nomor → antrean admin
        self::assertSame([], $this->sent);
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM password_resets WHERE status = 'pending' AND user_id = 103")->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM password_resets WHERE status = 'pending' AND user_id = 102")->fetchColumn());
        $this->expectInvalid(fn () => $svc->confirm('radm', '123456', 'passwordbaru1'));
        $this->expectInvalid(fn () => $svc->confirm('tidakada', '123456', 'passwordbaru1'));
    }

    public function testFallsBackToAdminQueueWhenWhatsAppDisabled(): void
    {
        Config::set('WA_NOTIFY', '0');
        $this->service()->request('rbudi', null);
        self::assertSame([], $this->sent);
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM password_resets WHERE status = 'pending' AND user_id = 101")->fetchColumn());
    }

    public function testIpLimit(): void
    {
        $svc = $this->service();
        for ($i = 0; $i < 5; $i++) {
            $svc->request('tidakada' . $i, '9.9.9.9');
        }
        try {
            $svc->request('rbudi', '9.9.9.9');
            self::fail('IP harus dibatasi');
        } catch (HttpException $e) {
            self::assertSame(429, $e->status);
        }
    }

    public function testCodeFormatAndGatewayFailureDoNotLeak(): void
    {
        $failing = new PasswordResetService($this->pdo, new ProvisioningLogger($this->pdo), new WhatsApp(static fn (): array => ['status' => 500, 'body' => 'x']));
        $failing->request('rbudi', null);   // tidak melempar walau gateway gagal
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM provisioning_logs WHERE action = 'auth.reset_code' AND status = 'failed'")->fetchColumn());
        $this->expectInvalid(fn () => $this->service()->confirm('rbudi', 'abcdef', 'passwordbaru1'));
    }
}
