<?php

declare(strict_types=1);

namespace Tests;

use App\Config;
use App\Services\ChatNotifier;
use App\Services\ChatService;
use App\Support\ProvisioningLogger;
use App\Support\WhatsApp;
use PDO;
use PHPUnit\Framework\TestCase;

final class ChatNotifierTest extends TestCase
{
    private PDO $pdo;
    private ChatService $chat;
    /** @var list<array{to: string, text: string}> */
    private array $sent = [];
    private bool $fail = false;

    protected function tearDown(): void
    {
        foreach (['WA_NOTIFY', 'WA_NOTIFY_CUSTOMERS'] as $k) {
            Config::set($k, '0');
        }
    }

    protected function setUp(): void
    {
        foreach (['WA_NOTIFY' => '1', 'WA_PROVIDER' => 'fonnte', 'WA_TOKEN' => 'tok', 'WA_ADMIN_NUMBER' => '081200000000', 'WA_NOTIFY_CUSTOMERS' => '0',
            'WA_INCLUDE_PREVIEW' => '1', 'WA_COOLDOWN_MIN' => '10', 'WA_PANEL_URL' => 'https://panel.contoh.id'] as $k => $v) {
            Config::set($k, $v);
        }
        $this->pdo = TestDatabase::create();
        $this->chat = new ChatService($this->pdo);
        $this->sent = [];
        $this->fail = false;
    }

    private function notifier(): ChatNotifier
    {
        $wa = new WhatsApp(function (string $m, string $url, array $h, ?string $body): array {
            if ($this->fail) {
                return ['status' => 200, 'body' => '{"status":false,"reason":"device disconnect"}'];
            }
            parse_str((string) $body, $form);
            $this->sent[] = ['to' => (string) $form['target'], 'text' => (string) $form['message']];
            return ['status' => 200, 'body' => '{"status":true}'];
        });
        return new ChatNotifier($this->pdo, new ProvisioningLogger($this->pdo), $wa);
    }

    /** Kirim pesan lewat service lalu picu notifier, seperti ChatController. */
    private function say(int $senderId, string $role, string $body): void
    {
        $sender = ['id' => $senderId, 'role' => $role];
        $customerId = $role === 'customer' ? $senderId : 2;
        $message = $this->chat->send($customerId, $sender, $body);
        $this->notifier()->afterMessage($customerId, $role, $senderId, $message);
    }

    public function testCustomerMessageNotifiesAdminWithPreview(): void
    {
        $this->say(2, 'customer', "Website saya\nerror 500 sejak tadi pagi");
        self::assertCount(1, $this->sent);
        self::assertSame('6281200000000', $this->sent[0]['to']);
        self::assertStringContainsString('Budi Santoso', $this->sent[0]['text']);
        self::assertStringContainsString('Website saya error 500', $this->sent[0]['text']);
        self::assertStringContainsString('https://panel.contoh.id/#chat', $this->sent[0]['text']);
        self::assertSame('success', $this->pdo->query("SELECT status FROM provisioning_logs WHERE action = 'chat.notify'")->fetchColumn());
    }

    public function testPreviewCanBeHidden(): void
    {
        Config::set('WA_INCLUDE_PREVIEW', '0');
        $this->say(2, 'customer', 'rahasia pelanggan');
        self::assertStringNotContainsString('rahasia pelanggan', $this->sent[0]['text']);
    }

    public function testCooldownSuppressesRepeatedNotifications(): void
    {
        $this->say(2, 'customer', 'satu');
        $this->say(2, 'customer', 'dua');
        $this->say(2, 'customer', 'tiga');
        self::assertCount(1, $this->sent, 'hanya pesan pertama yang memicu notifikasi');
    }

    public function testAdminReplyResetsCooldown(): void
    {
        $this->say(2, 'customer', 'satu');
        $this->say(1, 'admin', 'balasan admin');
        $this->say(2, 'customer', 'dua setelah dibalas');
        self::assertCount(2, $this->sent);
    }

    public function testCooldownExpires(): void
    {
        $this->say(2, 'customer', 'satu');
        $this->pdo->exec("UPDATE chat_messages SET notified_at = datetime('now', '-30 minutes')");
        $this->say(2, 'customer', 'dua');
        self::assertCount(2, $this->sent);
    }

    public function testOtherCustomersAreIndependent(): void
    {
        $this->say(2, 'customer', 'dari budi');
        $this->say(3, 'customer', 'dari sari');
        self::assertCount(2, $this->sent);
    }

    public function testFailureIsLoggedAndNeverThrows(): void
    {
        $this->fail = true;
        $this->say(2, 'customer', 'halo');
        self::assertSame([], $this->sent);
        $row = $this->pdo->query("SELECT status, message FROM provisioning_logs WHERE action = 'chat.notify'")->fetch();
        self::assertSame('failed', $row['status']);
        self::assertStringContainsString('device disconnect', $row['message']);
        self::assertNull($this->pdo->query('SELECT notified_at FROM chat_messages')->fetchColumn(), 'gagal tidak menandai terkirim');
    }

    public function testDisabledSendsNothing(): void
    {
        Config::set('WA_NOTIFY', '0');
        $this->say(2, 'customer', 'halo');
        self::assertSame([], $this->sent);
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM provisioning_logs WHERE action = 'chat.notify'")->fetchColumn());
    }

    public function testCustomerNotifiedOnlyWhenEnabledAndWithoutContent(): void
    {
        $this->say(1, 'admin', 'balasan pertama');
        self::assertSame([], $this->sent, 'bawaan: pelanggan tidak dikabari');

        Config::set('WA_NOTIFY_CUSTOMERS', '1');
        $this->say(1, 'admin', 'isi rahasia balasan');
        self::assertCount(1, $this->sent);
        self::assertSame('6281234567890', $this->sent[0]['to']);
        self::assertStringContainsString('Halo Budi', $this->sent[0]['text']);
        self::assertStringNotContainsString('isi rahasia', $this->sent[0]['text']);
    }

    public function testCustomerNotificationUnsupportedByCallMeBot(): void
    {
        Config::set('WA_NOTIFY_CUSTOMERS', '1');
        Config::set('WA_PROVIDER', 'callmebot');
        $this->say(1, 'admin', 'balasan');
        self::assertSame([], $this->sent);
    }
}
