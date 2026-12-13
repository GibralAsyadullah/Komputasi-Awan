<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\HttpException;
use App\Support\ProvisioningLogger;
use PDO;

/**
 * Pemesanan hosting dari Web Official.
 * Pelanggan mengisi form (publik) → status pending → admin Setujui:
 * akun hosting dibuat lewat TenantService + login CatPanel role customer
 * (username = slug, password = password Linux yang sama, ditampilkan sekali ke admin).
 * Bila ORDER_BASE_DOMAIN diatur, subdomain <slug>.<base> langsung dibuat (rute wildcard tunnel).
 */
final class OrderService
{
    /** Batas pesanan per alamat IP per jam (anti spam). */
    public const MAX_PER_HOUR = 5;

    public function __construct(
        private readonly PDO $pdo,
        private readonly TenantService $tenants,
        private readonly ProvisioningLogger $logger,
        private readonly ?DomainService $domains = null,
        private readonly ?string $baseDomain = null,
    ) {
    }

    /**
     * @param array{name: string, email: string, phone: string, plan: string, slug: string, note: ?string} $data
     * @return array<string, mixed>
     */
    public function submit(array $data, ?string $ip): array
    {
        if ($ip !== null) {
            $since = date('Y-m-d H:i:s', time() - 3600);
            $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM orders WHERE ip = ? AND created_at >= ?');
            $stmt->execute([$ip, $since]);
            if ((int) $stmt->fetchColumn() >= self::MAX_PER_HOUR) {
                throw new HttpException(429, 'TOO_MANY_REQUESTS', 'Terlalu banyak pesanan dari jaringan Anda. Coba lagi nanti atau hubungi call center.');
            }
        }
        $this->assertSlugFree($data['slug']);

        $stmt = $this->pdo->prepare(
            'INSERT INTO orders (name, email, phone, plan, slug, note, ip) VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$data['name'], $data['email'], $data['phone'], $data['plan'], $data['slug'], $data['note'], $ip]);
        $id = (int) $this->pdo->lastInsertId();
        return ['id' => $id, 'slug' => $data['slug'], 'plan' => $data['plan'], 'status' => 'pending'];
    }

    /** @return list<array<string, mixed>> */
    public function all(?string $status = null): array
    {
        $sql = 'SELECT o.id, o.name, o.email, o.phone, o.plan, o.slug, o.note, o.status, o.tenant_id,
                       o.created_at, o.handled_at, u.username AS handled_by_name
                FROM orders o LEFT JOIN users u ON u.id = o.handled_by';
        if ($status !== null) {
            $stmt = $this->pdo->prepare("$sql WHERE o.status = ? ORDER BY o.id DESC");
            $stmt->execute([$status]);
            return $stmt->fetchAll();
        }
        return $this->pdo->query("$sql ORDER BY o.id DESC")->fetchAll();
    }

    /**
     * Setujui pesanan: buat akun hosting + login CatPanel.
     * @return array<string, mixed> data login (password tampil sekali)
     */
    public function approve(int $adminId, int $orderId): array
    {
        $order = $this->pending($orderId);
        $this->assertSlugFree($order['slug'], $orderId);

        $tenant = $this->tenants->create($adminId, [
            'name' => $order['name'],
            'slug' => $order['slug'],
            'plan' => $order['plan'],
        ]);
        $tenantId = (int) $tenant['id'];

        $this->pdo->prepare("INSERT INTO users (username, email, password_hash, role, tenant_id) VALUES (?, ?, ?, 'customer', ?)")
            ->execute([$order['slug'], $this->emailIfFree($order['email']), password_hash($tenant['password'], PASSWORD_DEFAULT), $tenantId]);

        $this->pdo->prepare("UPDATE orders SET status = 'approved', tenant_id = ?, handled_by = ?, handled_at = ? WHERE id = ?")
            ->execute([$tenantId, $adminId, date('Y-m-d H:i:s'), $orderId]);
        $logId = $this->logger->start($adminId, $tenantId, 'order.approve', $order['slug']);
        $this->logger->success($logId, "pesanan #$orderId ({$order['plan']}) disetujui, login customer dibuat");

        // Subdomain otomatis. Gagal di sini tidak membatalkan akun: admin bisa menambah domain manual.
        $website = null;
        $websiteNote = null;
        if ($this->domains !== null && $this->baseDomain !== null && $this->baseDomain !== '') {
            $domain = $order['slug'] . '.' . $this->baseDomain;
            try {
                $this->domains->create($adminId, $this->tenants->find($tenantId), $domain, '');
                $website = "https://$domain";
            } catch (HttpException $e) {
                $websiteNote = "Subdomain $domain gagal dibuat: " . $e->getMessage();
            }
        }

        return [
            'order_id' => $orderId,
            'tenant_id' => $tenantId,
            'name' => $order['name'],
            'phone' => $order['phone'],
            'email' => $order['email'],
            'username' => $order['slug'],
            'password' => $tenant['password'],
            'website' => $website,
            'website_note' => $websiteNote,
        ];
    }

    public function reject(int $adminId, int $orderId): void
    {
        $order = $this->pending($orderId);
        $this->pdo->prepare("UPDATE orders SET status = 'rejected', handled_by = ?, handled_at = ? WHERE id = ?")
            ->execute([$adminId, date('Y-m-d H:i:s'), $orderId]);
        $logId = $this->logger->start($adminId, null, 'order.reject', $order['slug']);
        $this->logger->success($logId, "pesanan #$orderId ditolak");
    }

    /** @return array<string, mixed> */
    private function pending(int $orderId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM orders WHERE id = ?');
        $stmt->execute([$orderId]);
        $order = $stmt->fetch();
        if ($order === false) {
            throw new HttpException(404, 'ORDER_NOT_FOUND', 'Pesanan tidak ditemukan');
        }
        if ($order['status'] !== 'pending') {
            throw new HttpException(409, 'ORDER_HANDLED', 'Pesanan sudah diproses (' . $order['status'] . ')');
        }
        return $order;
    }

    /** Username tidak boleh dipakai akun hosting, login panel, atau pesanan lain yang masih menunggu. */
    private function assertSlugFree(string $slug, ?int $exceptOrderId = null): void
    {
        $checks = [
            'SELECT 1 FROM tenants WHERE slug = ?' => [$slug],
            'SELECT 1 FROM users WHERE username = ?' => [$slug],
            "SELECT 1 FROM orders WHERE slug = ? AND status = 'pending' AND id <> ?" => [$slug, $exceptOrderId ?? 0],
        ];
        foreach ($checks as $sql => $params) {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            if ($stmt->fetchColumn() !== false) {
                throw new HttpException(409, 'SLUG_TAKEN', "Username '$slug' sudah dipakai, pilih yang lain", ['field' => 'slug']);
            }
        }
    }

    /** Kolom users.email UNIQUE: email yang sudah terdaftar tidak disimpan ulang. */
    private function emailIfFree(string $email): ?string
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM users WHERE email = ?');
        $stmt->execute([$email]);
        return $stmt->fetchColumn() === false ? $email : null;
    }
}
