<?php

declare(strict_types=1);

namespace Tests;

use App\Http\HttpException;
use App\Services\AccountService;
use PDO;
use PHPUnit\Framework\TestCase;

final class AccountServiceTest extends TestCase
{
    private PDO $pdo;
    private AccountService $accounts;

    protected function setUp(): void
    {
        $this->pdo = TestDatabase::create();
        $this->accounts = new AccountService($this->pdo);
    }

    private function data(string $username = 'rina', string $email = 'rina@example.com'): array
    {
        return ['username' => $username, 'full_name' => 'Rina Laundry', 'email' => $email, 'phone' => '085711112222', 'password' => 'RahasiaKuat1'];
    }

    public function testRegisterAndLoginByUsernameOrEmail(): void
    {
        $user = $this->accounts->register($this->data(), '203.0.113.1');
        self::assertSame('customer', $user['role']);
        self::assertArrayNotHasKey('password_hash', $user);
        self::assertSame('rina', $this->accounts->authenticate('rina', 'RahasiaKuat1', null)['username']);
        self::assertSame('rina', $this->accounts->authenticate('RINA@example.com', 'RahasiaKuat1', null)['username']);
    }

    public function testDuplicateUsernameOrEmail(): void
    {
        $this->accounts->register($this->data(), null);
        foreach ([$this->data('rina', 'lain@example.com'), $this->data('lain', 'rina@example.com')] as $dup) {
            try {
                $this->accounts->register($dup, null);
                self::fail('harus ditolak');
            } catch (HttpException $e) {
                self::assertSame(409, $e->status);
            }
        }
    }

    public function testRegisterRateLimitPerIp(): void
    {
        for ($i = 0; $i < AccountService::MAX_REGISTER_PER_HOUR; $i++) {
            $this->accounts->register($this->data("user$i", "user$i@example.com"), '198.51.100.9');
        }
        $this->expectExceptionObject(new HttpException(429, 'TOO_MANY_REQUESTS', 'Terlalu banyak pendaftaran dari jaringan Anda. Coba lagi nanti.'));
        $this->accounts->register($this->data('lagi', 'lagi@example.com'), '198.51.100.9');
    }

    public function testLoginThrottleAfterManyFailures(): void
    {
        $this->accounts->register($this->data(), null);
        for ($i = 0; $i < AccountService::MAX_FAILED_LOGIN; $i++) {
            try {
                $this->accounts->authenticate('rina', 'salah', '192.0.2.50');
            } catch (HttpException $e) {
                self::assertSame(401, $e->status);
            }
        }
        try {
            $this->accounts->authenticate('rina', 'RahasiaKuat1', '192.0.2.50');   // password benar pun diblokir sementara
            self::fail('harus diblokir');
        } catch (HttpException $e) {
            self::assertSame(429, $e->status);
        }
        self::assertSame('rina', $this->accounts->authenticate('rina', 'RahasiaKuat1', '192.0.2.51')['username'], 'IP lain tidak terdampak');
    }

    public function testPasswordValidation(): void
    {
        $this->expectException(HttpException::class);
        AccountService::validatePassword('pendek');
    }

    public function testChangePasswordRevokesOtherSessions(): void
    {
        $user = $this->accounts->register($this->data(), null);
        $this->pdo->exec("INSERT INTO api_tokens (user_id, token_hash, expires_at) VALUES ({$user['id']}, 'keep', '2099-01-01'), ({$user['id']}, 'other', '2099-01-01')");
        try {
            $this->accounts->changePassword((int) $user['id'], 'salah', 'PasswordBaru123', 'keep');
            self::fail('password lama salah');
        } catch (HttpException $e) {
            self::assertSame(422, $e->status);
        }
        $this->accounts->changePassword((int) $user['id'], 'RahasiaKuat1', 'PasswordBaru123', 'keep');
        self::assertSame(['keep'], $this->pdo->query('SELECT token_hash FROM api_tokens')->fetchAll(PDO::FETCH_COLUMN));
        self::assertSame('rina', $this->accounts->authenticate('rina', 'PasswordBaru123', null)['username']);
    }

    public function testAdminResetOnlyForCustomers(): void
    {
        $user = $this->accounts->register($this->data(), null);
        $result = $this->accounts->adminReset((int) $user['id']);
        self::assertSame('rina', $this->accounts->authenticate('rina', $result['password'], null)['username']);
        $this->expectException(HttpException::class);
        $this->accounts->adminReset(1);   // admin tidak bisa direset lewat jalur ini
    }

    public function testProfileEmailMustBeUnique(): void
    {
        $this->accounts->register($this->data(), null);
        $this->expectException(HttpException::class);
        $this->accounts->updateProfile(2, 'Budi Santoso', 'rina@example.com', '081234567890');
    }
}
