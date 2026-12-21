<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\HttpException;
use PDO;

/**
 * Chat dukungan: satu percakapan per pelanggan, dua peran (pelanggan dan admin).
 * Tanpa WebSocket: frontend melakukan polling ringan; pesan hanya teks (ditampilkan lewat textContent).
 */
final class ChatService
{
    public const MAX_LENGTH = 1000;
    public const PER_MINUTE = 20;
    public const PAGE = 100;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Pesan percakapan: PAGE terakhir, atau yang lebih baru dari $afterId.
     *
     * @return array{messages: list<array<string, mixed>>, peer_read_id: int}
     */
    public function messages(int $customerId, string $viewerRole, int $afterId = 0): array
    {
        $this->assertCustomer($customerId);
        // Pelanggan tidak melihat pesan yang sudah ia bersihkan dari riwayatnya; admin tetap melihat semuanya.
        $visible = $viewerRole === 'customer' ? ' AND hidden_customer = 0' : '';
        $stmt = $this->pdo->prepare(
            "SELECT id, sender_role, body, read_at, created_at, (sender_id = 0) AS auto FROM chat_messages
             WHERE customer_id = ? AND id > ?$visible ORDER BY id DESC LIMIT " . self::PAGE
        );
        $stmt->execute([$customerId, max(0, $afterId)]);
        $messages = array_reverse($stmt->fetchAll());
        foreach ($messages as &$m) {
            $m['id'] = (int) $m['id'];
            $m['mine'] = $m['sender_role'] === $viewerRole;
            $m['auto'] = (int) $m['auto'] === 1;
        }
        unset($m);

        // Pesan terakhir milik penonton yang sudah dibaca lawan bicara (untuk tanda "Dibaca").
        $read = $this->pdo->prepare('SELECT MAX(id) FROM chat_messages WHERE customer_id = ? AND sender_role = ? AND read_at IS NOT NULL');
        $read->execute([$customerId, $viewerRole]);
        return ['messages' => $messages, 'peer_read_id' => (int) $read->fetchColumn()];
    }

    /** Tandai pesan lawan bicara sebagai sudah dibaca. */
    public function markRead(int $customerId, string $readerRole): void
    {
        $peer = $readerRole === 'admin' ? 'customer' : 'admin';
        $this->pdo->prepare('UPDATE chat_messages SET read_at = NOW() WHERE customer_id = ? AND sender_role = ? AND read_at IS NULL')
            ->execute([$customerId, $peer]);
    }

    /**
     * @param array<string, mixed> $sender baris user pengirim
     * @return array<string, mixed>
     */
    public function send(int $customerId, array $sender, string $body): array
    {
        $this->assertCustomer($customerId);
        $role = (string) $sender['role'] === 'admin' ? 'admin' : 'customer';
        if ($role === 'customer' && (int) $sender['id'] !== $customerId) {
            throw new HttpException(403, 'FORBIDDEN', 'Anda hanya bisa mengirim pesan di percakapan Anda sendiri');
        }
        $body = self::cleanBody($body);

        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM chat_messages WHERE sender_id = ? AND created_at >= ?');
        $stmt->execute([(int) $sender['id'], date('Y-m-d H:i:s', time() - 60)]);
        if ((int) $stmt->fetchColumn() >= self::PER_MINUTE) {
            throw new HttpException(429, 'RATE_LIMITED', 'Terlalu banyak pesan dalam semenit. Tunggu sebentar lalu coba lagi.');
        }

        $this->pdo->prepare('INSERT INTO chat_messages (customer_id, sender_id, sender_role, body) VALUES (?, ?, ?, ?)')
            ->execute([$customerId, (int) $sender['id'], $role, $body]);
        $id = (int) $this->pdo->lastInsertId();
        $row = $this->pdo->prepare('SELECT id, sender_role, body, read_at, created_at FROM chat_messages WHERE id = ?');
        $row->execute([$id]);
        $message = $row->fetch();
        $message['id'] = (int) $message['id'];
        $message['mine'] = true;
        return $message;
    }

    /** Hapus permanen satu pesan (admin). @return int id pelanggan pemilik percakapan */
    public function deleteMessage(int $messageId): int
    {
        $stmt = $this->pdo->prepare('SELECT customer_id FROM chat_messages WHERE id = ?');
        $stmt->execute([$messageId]);
        $customerId = $stmt->fetchColumn();
        if ($customerId === false) {
            throw new HttpException(404, 'NOT_FOUND', 'Pesan tidak ditemukan');
        }
        $this->pdo->prepare('DELETE FROM chat_messages WHERE id = ?')->execute([$messageId]);
        return (int) $customerId;
    }

    /** Hapus permanen seluruh percakapan dengan seorang pelanggan (admin). @return int jumlah pesan terhapus */
    public function deleteConversation(int $customerId): int
    {
        $this->assertCustomer($customerId);
        $stmt = $this->pdo->prepare('DELETE FROM chat_messages WHERE customer_id = ?');
        $stmt->execute([$customerId]);
        return $stmt->rowCount();
    }

    /** Pelanggan membersihkan riwayatnya: hanya disembunyikan dari tampilannya. @return int jumlah pesan disembunyikan */
    public function clearForCustomer(int $customerId): int
    {
        $this->assertCustomer($customerId);
        $stmt = $this->pdo->prepare('UPDATE chat_messages SET hidden_customer = 1 WHERE customer_id = ? AND hidden_customer = 0');
        $stmt->execute([$customerId]);
        return $stmt->rowCount();
    }

    /**
     * Pesan otomatis dari sistem (sender_id = 0, tampil sebagai Tim CatPanel). Tidak kena pembatas kecepatan.
     *
     * @return array<string, mixed>
     */
    public function system(int $customerId, string $body): array
    {
        $this->assertCustomer($customerId);
        $this->pdo->prepare("INSERT INTO chat_messages (customer_id, sender_id, sender_role, body) VALUES (?, 0, 'admin', ?)")
            ->execute([$customerId, self::cleanBody($body)]);
        $id = (int) $this->pdo->lastInsertId();
        $row = $this->pdo->prepare('SELECT id, sender_role, body, read_at, created_at FROM chat_messages WHERE id = ?');
        $row->execute([$id]);
        $message = $row->fetch();
        $message['id'] = (int) $message['id'];
        $message['mine'] = false;
        $message['auto'] = true;
        return $message;
    }

    /** Jumlah pesan belum dibaca untuk pengguna (admin: semua pelanggan; pelanggan: percakapannya). */
    public function unread(int $userId, string $role): int
    {
        if ($role === 'admin') {
            return (int) $this->pdo->query("SELECT COUNT(*) FROM chat_messages WHERE sender_role = 'customer' AND read_at IS NULL")->fetchColumn();
        }
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM chat_messages WHERE customer_id = ? AND sender_role = 'admin' AND read_at IS NULL AND hidden_customer = 0");
        $stmt->execute([$userId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Daftar percakapan untuk admin, yang terbaru di atas.
     *
     * @return list<array<string, mixed>>
     */
    public function conversations(): array
    {
        $rows = $this->pdo->query(
            "SELECT u.id, u.username, u.full_name,
                    (SELECT COUNT(*) FROM chat_messages m WHERE m.customer_id = u.id AND m.sender_role = 'customer' AND m.read_at IS NULL) AS unread,
                    (SELECT MAX(m.id) FROM chat_messages m WHERE m.customer_id = u.id) AS last_id
             FROM users u WHERE u.role = 'customer' AND EXISTS (SELECT 1 FROM chat_messages m WHERE m.customer_id = u.id)
             ORDER BY last_id DESC"
        )->fetchAll();
        $last = $this->pdo->prepare('SELECT body, sender_role, created_at FROM chat_messages WHERE id = ?');
        foreach ($rows as &$row) {
            $last->execute([(int) $row['last_id']]);
            $m = $last->fetch() ?: ['body' => '', 'sender_role' => 'customer', 'created_at' => null];
            $row['unread'] = (int) $row['unread'];
            $row['last_body'] = mb_substr((string) $m['body'], 0, 80);
            $row['last_from'] = $m['sender_role'];
            $row['last_at'] = $m['created_at'];
            unset($row['last_id']);
        }
        unset($row);
        return $rows;
    }

    /** Info singkat pelanggan pemilik percakapan (untuk judul chat admin). @return array<string, mixed> */
    public function customer(int $customerId): array
    {
        return $this->assertCustomer($customerId);
    }

    public static function cleanBody(string $body): string
    {
        $body = trim(str_replace("\r\n", "\n", $body));
        $body = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $body) ?? '';
        $body = preg_replace("/\n{3,}/", "\n\n", $body) ?? $body;
        if ($body === '') {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Pesan tidak boleh kosong', ['field' => 'body']);
        }
        if (mb_strlen($body) > self::MAX_LENGTH) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Pesan maksimal ' . self::MAX_LENGTH . ' karakter', ['field' => 'body']);
        }
        return $body;
    }

    /** @return array<string, mixed> */
    private function assertCustomer(int $customerId): array
    {
        $stmt = $this->pdo->prepare("SELECT id, username, full_name FROM users WHERE id = ? AND role = 'customer'");
        $stmt->execute([$customerId]);
        return $stmt->fetch() ?: throw new HttpException(404, 'NOT_FOUND', 'Pelanggan tidak ditemukan');
    }
}
