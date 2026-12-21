<?php

declare(strict_types=1);

namespace App\Services;

use App\Config;
use App\Support\ProvisioningLogger;
use App\Support\WhatsApp;
use PDO;

/**
 * Notifikasi WhatsApp untuk chat dukungan.
 *
 * - Pelanggan menulis  → admin dikabari (nomor WA_ADMIN_NUMBER), dengan cuplikan pesan (bisa dimatikan).
 * - Admin membalas     → pelanggan dikabari tanpa isi pesan (hanya bila WA_NOTIFY_CUSTOMERS=1 dan driver mendukung).
 *
 * Jeda (WA_COOLDOWN_MIN, bawaan 10 menit): selama pihak yang sama sudah dikabari dan lawan bicaranya belum
 * membalas, pesan berikutnya tidak memicu notifikasi lagi, supaya WhatsApp tidak kebanjiran.
 * Kegagalan notifikasi tidak pernah menggagalkan chat; hasilnya dicatat di Provisioning Logs (chat.notify).
 */
final class ChatNotifier
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly ProvisioningLogger $logger,
        private readonly ?WhatsApp $wa = null,
    ) {
    }

    /** @param array<string, mixed> $message hasil ChatService::send ('id', 'body') */
    public function afterMessage(int $customerId, string $senderRole, ?int $senderId, array $message): void
    {
        if (!WhatsApp::isEnabled()) {
            return;
        }
        try {
            $senderRole === 'customer'
                ? $this->notifyAdmin($customerId, $senderId, $message)
                : $this->notifyCustomer($customerId, $senderId, $message);
        } catch (\Throwable $e) {
            error_log('ChatNotifier: ' . $e->getMessage());
        }
    }

    /** @param array<string, mixed> $message */
    private function notifyAdmin(int $customerId, ?int $senderId, array $message): void
    {
        if ($this->coolingDown($customerId, 'customer', 'admin')) {
            return;
        }
        $customer = $this->user($customerId);
        $name = (string) ($customer['full_name'] ?: $customer['username']);
        $text = "💬 Chat baru dari $name (@{$customer['username']})";
        $text .= Config::bool('WA_INCLUDE_PREVIEW', true)
            ? ":\n\"" . $this->preview((string) $message['body']) . '"'
            : "\n(isi pesan dibuka di panel)";
        $text .= $this->panelLink() !== '' ? "\n\nBalas di sini: " . $this->panelLink() . '#chat' : '';

        $this->deliver($senderId, (string) Config::get('WA_ADMIN_NUMBER', ''), $text, 'admin', (int) $message['id']);
    }

    /** @param array<string, mixed> $message */
    private function notifyCustomer(int $customerId, ?int $senderId, array $message): void
    {
        if (!Config::bool('WA_NOTIFY_CUSTOMERS') || !WhatsApp::canMessageCustomers() || $this->coolingDown($customerId, 'admin', 'customer')) {
            return;
        }
        $customer = $this->user($customerId);
        $phone = (string) ($customer['phone'] ?? '');
        if (WhatsApp::normalize($phone) === null) {
            return;
        }
        $first = explode(' ', trim((string) ($customer['full_name'] ?: $customer['username'])))[0];
        $text = "Halo $first, ada balasan baru dari tim Cat-Server untuk Anda di panel." . ($this->panelLink() !== '' ? "\nBuka: " . $this->panelLink() . '#chat' : '');

        $this->deliver($senderId, $phone, $text, (string) $customer['username'], (int) $message['id']);
    }

    private function deliver(?int $userId, string $to, string $text, string $target, int $messageId): void
    {
        $logId = $this->logger->start($userId, null, 'chat.notify', $target);
        try {
            ($this->wa ?? new WhatsApp())->send($to, $text);
        } catch (\Throwable $e) {
            $this->logger->fail($logId, $e->getMessage());
            return;
        }
        $this->pdo->prepare('UPDATE chat_messages SET notified_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), $messageId]);
        $this->logger->success($logId, 'notifikasi WhatsApp terkirim ke ' . WhatsApp::mask((string) WhatsApp::normalize($to)));
    }

    /**
     * Masih dalam jeda bila pesan $from terakhir yang sudah dikabari belum lewat WA_COOLDOWN_MIN
     * dan lawan bicara ($to) belum membalas setelahnya.
     */
    private function coolingDown(int $customerId, string $from, string $to): bool
    {
        $limit = date('Y-m-d H:i:s', time() - max(0, Config::int('WA_COOLDOWN_MIN', 10)) * 60);
        $stmt = $this->pdo->prepare('SELECT MAX(id) FROM chat_messages WHERE customer_id = ? AND sender_role = ? AND notified_at IS NOT NULL AND notified_at >= ?');
        $stmt->execute([$customerId, $from, $limit]);
        $lastNotified = $stmt->fetchColumn();
        if ($lastNotified === false || $lastNotified === null) {
            return false;
        }
        $reply = $this->pdo->prepare('SELECT 1 FROM chat_messages WHERE customer_id = ? AND sender_role = ? AND id > ? LIMIT 1');
        $reply->execute([$customerId, $to, (int) $lastNotified]);
        return $reply->fetchColumn() === false;
    }

    /** @return array<string, mixed> */
    private function user(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT id, username, full_name, phone FROM users WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: ['id' => $id, 'username' => '?', 'full_name' => '', 'phone' => ''];
    }

    private function preview(string $body): string
    {
        $flat = trim((string) preg_replace('/\s+/u', ' ', $body));
        return mb_strlen($flat) > 140 ? mb_substr($flat, 0, 140) . '…' : $flat;
    }

    /** Alamat panel untuk tautan di pesan, mis. https://panel.cat-server.my.id/ (kosong bila tidak diketahui). */
    private function panelLink(): string
    {
        $url = (string) Config::get('WA_PANEL_URL', '');
        if ($url === '') {
            $base = (string) Config::get('ORDER_BASE_DOMAIN', '');
            $url = $base === '' ? '' : "https://panel.$base";
        }
        return $url === '' ? '' : rtrim($url, '/') . '/';
    }
}
