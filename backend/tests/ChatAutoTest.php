<?php

declare(strict_types=1);

namespace Tests;

use App\Config;
use App\Http\HttpException;
use App\Services\ChatAuto;
use App\Services\ChatService;
use PDO;
use PHPUnit\Framework\TestCase;

final class ChatAutoTest extends TestCase
{
    private PDO $pdo;
    private ChatAuto $auto;
    private ChatService $chat;

    protected function setUp(): void
    {
        Config::set('WA_NOTIFY', '0');
        Config::set('ORDER_BASE_DOMAIN', 'contoh.id');
        $this->pdo = TestDatabase::create();
        $this->auto = new ChatAuto($this->pdo);
        $this->chat = new ChatService($this->pdo);
    }

    /** @return list<array<string, mixed>> */
    private function messages(int $customerId = 2): array
    {
        return $this->chat->messages($customerId, 'customer')['messages'];
    }

    public function testTriggerSendsRenderedMessageFromTeam(): void
    {
        $this->auto->trigger('order_created', 2, ['layanan' => 'Bisnis · tokobudi', 'invoice' => 'INV-1', 'jumlah' => 'Rp45.000', 'tanggal' => '1 Jan 2027']);
        $m = $this->messages();
        self::assertCount(1, $m);
        self::assertSame('admin', $m[0]['sender_role']);
        self::assertFalse($m[0]['mine']);
        self::assertTrue($m[0]['auto'], 'ditandai pesan otomatis');
        self::assertStringContainsString('Terima kasih Budi!', $m[0]['body']);
        self::assertStringContainsString('INV-1 sebesar Rp45.000', $m[0]['body']);
        self::assertStringNotContainsString('{', $m[0]['body'], 'semua placeholder terisi');
        self::assertSame(1, $this->chat->unread(2, 'customer'));
    }

    public function testRegisterWelcomeMentionsNextSteps(): void
    {
        $this->auto->trigger('register', 3);
        self::assertStringContainsString('Halo Sari', $this->messages(3)[0]['body']);
        self::assertSame([], $this->messages(2), 'pelanggan lain tidak menerima');
    }

    public function testEditedTemplateIsUsedAndCanBeReset(): void
    {
        $this->auto->save('register', true, 'Hai {nama} ({username})! Panel: {panel}');
        $this->auto->trigger('register', 2);
        self::assertSame('Hai Budi (budi)! Panel: https://panel.contoh.id/', $this->messages()[0]['body']);

        $row = array_values(array_filter($this->auto->templates(), static fn ($t) => $t['event'] === 'register'))[0];
        self::assertFalse($row['is_default']);

        $this->auto->reset('register');
        $row = array_values(array_filter($this->auto->templates(), static fn ($t) => $t['event'] === 'register'))[0];
        self::assertTrue($row['is_default']);
        self::assertSame($row['default_body'], $row['body']);
    }

    public function testDisabledEventSendsNothing(): void
    {
        $this->auto->save('register', false, 'tidak akan terkirim');
        $this->auto->trigger('register', 2);
        self::assertSame([], $this->messages());
    }

    public function testUnknownPlaceholdersStayAndValuesAreSanitized(): void
    {
        $this->auto->save('payment_rejected', true, 'Catatan: {catatan} / {tidak_ada}');
        $this->auto->trigger('payment_rejected', 2, ['catatan' => "kurang\x00 bayar"]);
        self::assertSame('Catatan: kurang bayar / {tidak_ada}', $this->messages()[0]['body']);
    }

    public function testValidationAndUnknownEvent(): void
    {
        foreach ([['register', ''], ['register', str_repeat('x', 1001)]] as [$event, $body]) {
            try {
                $this->auto->save($event, true, $body);
                self::fail('harus ditolak');
            } catch (HttpException $e) {
                self::assertSame(422, $e->status);
            }
        }
        $this->expectException(HttpException::class);
        $this->auto->save('tidak_ada', true, 'x');
    }

    public function testTriggerNeverThrowsForBadInput(): void
    {
        $this->auto->trigger('tidak_ada', 2);
        $this->auto->trigger('register', 1);      // admin bukan pelanggan
        $this->auto->trigger('register', 9999);   // tidak ada
        self::assertSame([], $this->messages());
        self::assertTrue(true);
    }

    public function testAutoMessagesIgnoreRateLimit(): void
    {
        for ($i = 0; $i < ChatService::PER_MINUTE + 5; $i++) {
            $this->chat->system(2, "otomatis $i");
        }
        self::assertCount(ChatService::PAGE > ChatService::PER_MINUTE + 5 ? ChatService::PER_MINUTE + 5 : ChatService::PAGE, $this->messages());
    }

    public function testAllDefaultTemplatesFitAndUseOnlyKnownPlaceholders(): void
    {
        foreach ($this->auto->templates() as $t) {
            self::assertLessThanOrEqual(ChatService::MAX_LENGTH, mb_strlen($t['default_body']), $t['event']);
            preg_match_all('/\{([a-z_]+)\}/', $t['default_body'], $m);
            foreach ($m[1] as $placeholder) {
                self::assertArrayHasKey($placeholder, $t['placeholders'], "{$t['event']}: {{$placeholder}} tidak terdaftar");
            }
            $filled = ChatAuto::render($t['default_body'], $t['sample']);
            self::assertStringNotContainsString('{', $filled, $t['event']);
            self::assertLessThanOrEqual(ChatService::MAX_LENGTH, mb_strlen($filled), $t['event']);
        }
    }

    public function testFormatters(): void
    {
        self::assertSame('Rp135.000', ChatAuto::idr(135000));
        self::assertSame('28 Des 2026', ChatAuto::day('2026-12-28'));
        self::assertSame('-', ChatAuto::day(null));
    }
}
