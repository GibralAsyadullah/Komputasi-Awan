<?php

declare(strict_types=1);

namespace Tests;

use App\Config;
use App\Http\HttpException;
use App\Services\GoogleLoginService;
use App\Support\GoogleOAuth;
use PDO;
use PHPUnit\Framework\TestCase;

final class GoogleLoginServiceTest extends TestCase
{
    private PDO $pdo;
    /** @var array<string, mixed> klaim yang dikembalikan "Google" pada tes ini */
    private array $claims;
    private int $tokenCalls = 0;
    private string $nonce = '';

    protected function setUp(): void
    {
        foreach (['GOOGLE_CLIENT_ID' => 'klien-123.apps.googleusercontent.com', 'GOOGLE_CLIENT_SECRET' => 'rahasia',
            'GOOGLE_REDIRECT_URI' => 'https://panel.contoh.id/api/v1/auth/google/callback'] as $k => $v) {
            Config::set($k, $v);
        }
        $this->pdo = TestDatabase::create();
        $this->claims = ['sub' => '110000000000000000001', 'email' => 'Dewi.Lestari@gmail.com', 'name' => 'Dewi Lestari', 'email_verified' => true];
        $this->tokenCalls = 0;
    }

    private function service(): GoogleLoginService
    {
        $http = function (string $method, string $url, array $headers, ?string $body): array {
            $this->tokenCalls++;
            parse_str((string) $body, $form);
            self::assertSame('https://oauth2.googleapis.com/token', $url);
            self::assertSame('authorization_code', $form['grant_type']);
            // Google mengembalikan nonce yang dikirim pada permintaan awal
            $payload = $this->claims + ['iss' => 'https://accounts.google.com', 'aud' => Config::get('GOOGLE_CLIENT_ID'), 'exp' => time() + 600, 'nonce' => $this->nonce];
            $jwt = 'x.' . rtrim(strtr(base64_encode((string) json_encode($payload)), '+/', '-_'), '=') . '.y';
            return ['status' => 200, 'body' => (string) json_encode(['id_token' => $jwt])];
        };
        return new GoogleLoginService($this->pdo, new GoogleOAuth($http));
    }

    /** Mulai alur lalu kembalikan state asli yang dikirim ke Google. */
    private function begin(GoogleLoginService $svc, string $mode = 'login', ?int $userId = null): string
    {
        $url = $svc->start($mode, $userId);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        self::assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $url);
        self::assertSame('S256', $q['code_challenge_method']);
        self::assertSame('code', $q['response_type']);
        self::assertSame('openid email profile', $q['scope']);
        $this->nonce = (string) $q['nonce'];
        return (string) $q['state'];
    }

    public function testNewUserIsCreatedAndLoggedInViaOneTimeCode(): void
    {
        $svc = $this->service();
        $res = $svc->finish($this->begin($svc), 'kode-google', '1.2.3.4');
        self::assertSame('login', $res['mode']);

        $user = $this->pdo->query("SELECT * FROM users WHERE email = 'dewi.lestari@gmail.com'")->fetch();
        self::assertSame('customer', $user['role']);
        self::assertSame('dewilestari', $user['username']);
        self::assertSame('Dewi Lestari', $user['full_name']);
        self::assertSame('110000000000000000001', $user['google_sub']);
        self::assertSame(0, (int) $user['password_set']);
        self::assertNull($user['phone']);

        $login = $svc->exchange($res['code']);
        self::assertSame(64, strlen($login['token']));
        self::assertSame($user['id'], $login['user']['id']);
        self::assertTrue($login['user']['google_linked']);
        self::assertFalse($login['user']['password_set']);
        self::assertArrayNotHasKey('google_sub', $login['user']);
        self::assertArrayNotHasKey('password_hash', $login['user']);

        $this->expectException(HttpException::class);   // kode hanya sekali pakai
        $svc->exchange($res['code']);
    }

    public function testExistingGoogleUserLogsInWithoutNewAccount(): void
    {
        $svc = $this->service();
        $svc->finish($this->begin($svc), 'k1', null);
        $svc->finish($this->begin($svc), 'k2', null);
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM users WHERE google_sub IS NOT NULL")->fetchColumn());
    }

    public function testEmailOfExistingPasswordAccountIsNotAutoLinked(): void
    {
        $this->claims['email'] = 'budi@example.com';   // sudah dipakai akun password (id 2)
        $svc = $this->service();
        try {
            $svc->finish($this->begin($svc), 'kode', null);
            self::fail('harus ditolak');
        } catch (HttpException $e) {
            self::assertSame('EMAIL_EXISTS', $e->errorCode);
        }
        self::assertNull($this->pdo->query('SELECT google_sub FROM users WHERE id = 2')->fetchColumn());
    }

    public function testLinkMode(): void
    {
        $svc = $this->service();
        $res = $svc->finish($this->begin($svc, 'link', 2), 'kode', null);
        self::assertSame(['mode' => 'link'], $res);
        self::assertSame('110000000000000000001', $this->pdo->query('SELECT google_sub FROM users WHERE id = 2')->fetchColumn());

        // akun Google yang sama tidak boleh dipakai pelanggan lain
        try {
            $svc->finish($this->begin($svc, 'link', 3), 'kode', null);
            self::fail('harus ditolak');
        } catch (HttpException $e) {
            self::assertSame('GOOGLE_ALREADY_LINKED', $e->errorCode);
        }
    }

    public function testAdminCannotUseGoogle(): void
    {
        $svc = $this->service();
        try {
            $svc->finish($this->begin($svc, 'link', 1), 'kode', null);
            self::fail('admin tidak boleh');
        } catch (HttpException $e) {
            self::assertSame('GOOGLE_NOT_ALLOWED', $e->errorCode);
        }
        $this->pdo->exec("UPDATE users SET google_sub = '110000000000000000001' WHERE id = 1");
        $this->expectException(HttpException::class);
        $svc->finish($this->begin($svc), 'kode', null);
    }

    public function testStateIsSingleUseAndUnknownStateRejected(): void
    {
        $svc = $this->service();
        $state = $this->begin($svc);
        $svc->finish($state, 'kode', null);
        foreach ([$state, 'state-palsu'] as $bad) {
            try {
                $svc->finish($bad, 'kode', null);
                self::fail('state harus ditolak');
            } catch (HttpException $e) {
                self::assertSame('GOOGLE_STATE', $e->errorCode);
            }
        }
        self::assertSame(1, $this->tokenCalls, 'state tak valid tidak sampai memanggil Google');
    }

    public function testExpiredStateAndExpiredCode(): void
    {
        $svc = $this->service();
        $state = $this->begin($svc);
        $this->pdo->exec("UPDATE oauth_flows SET expires_at = datetime('now', '-1 minute')");
        try {
            $svc->finish($state, 'kode', null);
            self::fail('kedaluwarsa');
        } catch (HttpException $e) {
            self::assertSame('GOOGLE_STATE', $e->errorCode);
        }

        $res = $svc->finish($this->begin($svc), 'kode', null);
        $this->pdo->exec("UPDATE oauth_flows SET expires_at = datetime('now', '-1 minute')");
        $this->expectException(HttpException::class);
        $svc->exchange($res['code']);
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function badClaims(): array
    {
        return [
            'email belum terverifikasi' => [['email_verified' => false]],
            'audience salah' => [['aud' => 'klien-lain']],
            'nonce salah' => [['nonce' => 'nonce-palsu']],
            'sub tidak valid' => [['sub' => 'abc']],
            'sudah kedaluwarsa' => [['exp' => 1000]],
            'issuer salah' => [['iss' => 'https://evil.example']],
        ];
    }

    /** @param array<string, mixed> $override @dataProvider badClaims */
    #[\PHPUnit\Framework\Attributes\DataProvider('badClaims')]
    public function testInvalidIdTokenClaimsAreRejected(array $override): void
    {
        $this->claims = $override + $this->claims;
        $svc = $this->service();
        try {
            $svc->finish($this->begin($svc), 'kode', null);
            self::fail('harus ditolak');
        } catch (HttpException $e) {
            self::assertSame('GOOGLE_FAILED', $e->errorCode);
        }
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM users WHERE google_sub IS NOT NULL")->fetchColumn());
    }

    public function testUsernameIsUniqueAndValid(): void
    {
        $this->pdo->exec("INSERT INTO users (username, full_name, email, password_hash, role) VALUES ('dewilestari', 'Lain', 'lain@example.com', 'x', 'customer')");
        $svc = $this->service();
        $svc->finish($this->begin($svc), 'kode', null);
        $name = (string) $this->pdo->query("SELECT username FROM users WHERE google_sub IS NOT NULL")->fetchColumn();
        self::assertMatchesRegularExpression('/^[a-z][a-z0-9_]{2,20}$/', $name);
        self::assertNotSame('dewilestari', $name);
    }

    public function testReservedOrOddEmailPrefixStillGivesValidUsername(): void
    {
        $this->claims['email'] = '123@gmail.com';
        $this->claims['name'] = '';
        $svc = $this->service();
        $svc->finish($this->begin($svc), 'kode', null);
        $row = $this->pdo->query('SELECT username, full_name FROM users WHERE google_sub IS NOT NULL')->fetch();
        self::assertMatchesRegularExpression('/^[a-z][a-z0-9_]{2,20}$/', $row['username']);
        self::assertGreaterThanOrEqual(3, mb_strlen($row['full_name']));
    }

    public function testRegistrationRateLimitAppliesToGoogleSignups(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->pdo->exec("INSERT INTO users (username, full_name, email, password_hash, role, created_ip) VALUES ('baru$i', 'Baru $i', 'b$i@example.com', 'x', 'customer', '9.9.9.9')");
        }
        $svc = $this->service();
        $this->expectException(HttpException::class);
        $svc->finish($this->begin($svc), 'kode', '9.9.9.9');
    }

    public function testPkceChallengeMatchesRfcExample(): void
    {
        self::assertSame('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', GoogleOAuth::challenge('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk'));
    }

    public function testProvidersFlagFollowsConfiguration(): void
    {
        self::assertTrue(GoogleOAuth::isEnabled());
        Config::set('GOOGLE_CLIENT_ID', '');
        self::assertFalse(GoogleOAuth::isEnabled());
        Config::set('GOOGLE_CLIENT_ID', 'isi_client_id');
        self::assertFalse(GoogleOAuth::isEnabled());
        self::assertSame('https://panel.contoh.id/', GoogleOAuth::panelBase());
    }
}
