<?php

declare(strict_types=1);

namespace Tests;

use App\Http\HttpException;
use App\Services\ChatService;
use PDO;
use PHPUnit\Framework\TestCase;

final class ChatServiceTest extends TestCase
{
    private PDO $pdo;
    private ChatService $chat;
    /** @var array<string, mixed> */
    private array $admin = ['id' => 1, 'role' => 'admin'];
    /** @var array<string, mixed> */
    private array $budi = ['id' => 2, 'role' => 'customer'];
    /** @var array<string, mixed> */
    private array $sari = ['id' => 3, 'role' => 'customer'];

    protected function setUp(): void
    {
        $this->pdo = TestDatabase::create();
        $this->chat = new ChatService($this->pdo);
    }

    public function testCustomerAndAdminExchangeMessages(): void
    {
        $this->chat->send(2, $this->budi, '  Halo admin, website saya belum aktif  ');
        $this->chat->send(2, $this->admin, 'Halo Budi, sebentar kami cek.');

        $asCustomer = $this->chat->messages(2, 'customer');
        self::assertSame(['Halo admin, website saya belum aktif', 'Halo Budi, sebentar kami cek.'], array_column($asCustomer['messages'], 'body'));
        self::assertSame([true, false], array_column($asCustomer['messages'], 'mine'));

        $asAdmin = $this->chat->messages(2, 'admin');
        self::assertSame([false, true], array_column($asAdmin['messages'], 'mine'));
    }

    public function testPollingOnlyReturnsNewerMessages(): void
    {
        $first = $this->chat->send(2, $this->budi, 'satu');
        $this->chat->send(2, $this->admin, 'dua');
        $newer = $this->chat->messages(2, 'customer', $first['id'])['messages'];
        self::assertSame(['dua'], array_column($newer, 'body'));
    }

    public function testUnreadCountsAndMarkRead(): void
    {
        $this->chat->send(2, $this->budi, 'a');
        $this->chat->send(3, $this->sari, 'b');
        $this->chat->send(2, $this->admin, 'balasan');

        self::assertSame(2, $this->chat->unread(1, 'admin'), 'admin: pesan pelanggan yang belum dibaca');
        self::assertSame(1, $this->chat->unread(2, 'customer'));
        self::assertSame(0, $this->chat->unread(3, 'customer'));

        $this->chat->markRead(2, 'admin');
        self::assertSame(1, $this->chat->unread(1, 'admin'), 'hanya percakapan Budi yang ditandai');
        self::assertSame(1, $this->chat->unread(2, 'customer'), 'pesan admin belum dibaca Budi');

        $this->chat->markRead(2, 'customer');
        self::assertSame(0, $this->chat->unread(2, 'customer'));
    }

    public function testPeerReadIdTracksReadReceipts(): void
    {
        $m = $this->chat->send(2, $this->budi, 'tolong cek');
        self::assertSame(0, $this->chat->messages(2, 'customer')['peer_read_id']);
        $this->chat->markRead(2, 'admin');
        self::assertSame($m['id'], $this->chat->messages(2, 'customer')['peer_read_id']);
    }

    public function testCustomerCannotWriteInOthersConversation(): void
    {
        $this->expectException(HttpException::class);
        $this->chat->send(3, $this->budi, 'intip');
    }

    public function testRejectsInvalidTargets(): void
    {
        foreach ([1, 99] as $id) { // admin bukan pelanggan, 99 tidak ada
            try {
                $this->chat->send($id, $this->admin, 'x');
                self::fail("target $id harus ditolak");
            } catch (HttpException $e) {
                self::assertSame(404, $e->status);
            }
        }
    }

    public function testBodyValidation(): void
    {
        foreach (['', "   \n ", str_repeat('x', ChatService::MAX_LENGTH + 1)] as $body) {
            try {
                $this->chat->send(2, $this->budi, $body);
                self::fail('harus ditolak');
            } catch (HttpException $e) {
                self::assertSame(422, $e->status);
            }
        }
        self::assertSame("a\n\nb", ChatService::cleanBody("a\n\n\n\n\nb\x00\x07"));
        self::assertSame(str_repeat('é', ChatService::MAX_LENGTH), ChatService::cleanBody(str_repeat('é', ChatService::MAX_LENGTH)));
    }

    public function testRateLimit(): void
    {
        for ($i = 0; $i < ChatService::PER_MINUTE; $i++) {
            $this->chat->send(2, $this->budi, "pesan $i");
        }
        try {
            $this->chat->send(2, $this->budi, 'kelebihan');
            self::fail('harus dibatasi');
        } catch (HttpException $e) {
            self::assertSame(429, $e->status);
        }
        $this->chat->send(2, $this->admin, 'admin tidak ikut terbatasi');
        self::assertCount(ChatService::PER_MINUTE + 1, $this->chat->messages(2, 'admin')['messages']);
    }

    public function testConversationListForAdmin(): void
    {
        self::assertSame([], $this->chat->conversations());
        $this->chat->send(2, $this->budi, 'dari budi');
        $this->chat->send(3, $this->sari, 'dari sari yang paling baru');
        $this->chat->send(2, $this->admin, 'balasan untuk budi');

        $list = $this->chat->conversations();
        self::assertSame([2, 3], array_column($list, 'id'), 'percakapan dengan pesan terbaru di atas');
        self::assertSame([1, 1], array_column($list, 'unread'));
        self::assertSame('admin', $list[0]['last_from']);
        self::assertSame('balasan untuk budi', $list[0]['last_body']);
    }

    public function testAdminCanDeleteOneMessageOrWholeConversation(): void
    {
        $a = $this->chat->send(2, $this->budi, 'satu');
        $this->chat->send(2, $this->admin, 'dua');
        $this->chat->send(3, $this->sari, 'milik sari');

        self::assertSame(2, $this->chat->deleteMessage($a['id']));
        self::assertSame(['dua'], array_column($this->chat->messages(2, 'admin')['messages'], 'body'));

        self::assertSame(1, $this->chat->deleteConversation(2));
        self::assertSame([], $this->chat->messages(2, 'admin')['messages']);
        self::assertSame(['milik sari'], array_column($this->chat->messages(3, 'admin')['messages'], 'body'), 'percakapan lain utuh');
        self::assertSame([3], array_column($this->chat->conversations(), 'id'));
    }

    public function testDeletingMissingMessageIs404(): void
    {
        $this->expectException(HttpException::class);
        $this->chat->deleteMessage(999);
    }

    public function testCustomerClearOnlyHidesFromCustomer(): void
    {
        $this->chat->send(2, $this->budi, 'pertanyaan');
        $this->chat->send(2, $this->admin, 'jawaban');
        self::assertSame(1, $this->chat->unread(2, 'customer'));

        self::assertSame(2, $this->chat->clearForCustomer(2));
        self::assertSame([], $this->chat->messages(2, 'customer')['messages'], 'pelanggan tidak melihatnya lagi');
        self::assertSame(0, $this->chat->unread(2, 'customer'), 'pesan tersembunyi tidak dihitung belum dibaca');
        self::assertCount(2, $this->chat->messages(2, 'admin')['messages'], 'admin tetap menyimpan catatan');

        $this->chat->send(2, $this->budi, 'pesan baru');
        self::assertSame(['pesan baru'], array_column($this->chat->messages(2, 'customer')['messages'], 'body'));
        self::assertSame(0, $this->chat->clearForCustomer(3), 'tidak menyentuh pelanggan lain');
    }
}
