<?php

declare(strict_types=1);

namespace App\Services;

use App\Config;
use App\Http\HttpException;
use App\Support\Plans;
use App\Support\ProvisioningLogger;
use PDO;

/**
 * Pemesanan, tagihan (invoice), dan pembayaran manual.
 *
 * Alur pesanan baru:  pelanggan pesan → invoice "unpaid" → bayar/unggah bukti ("verifying")
 *                     → admin konfirmasi ("paid") → akun hosting dibuat + subdomain otomatis.
 * Alur perpanjangan:  pelanggan klik Perpanjang → invoice → ... → admin konfirmasi → masa aktif bertambah,
 *                     layanan yang ditangguhkan aktif lagi.
 */
final class BillingService
{
    public const MAX_OPEN_INVOICES = 5;
    public const DUE_DAYS = 3;
    public const PROOF_MAX_BYTES = 2097152;
    private const PROOF_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly TenantService $tenants,
        private readonly ProvisioningLogger $logger,
        private readonly ?DomainService $domains = null,
        private readonly ?string $baseDomain = null,
        private readonly ?string $proofDir = null,
    ) {
    }

    // ------------------------------------------------------------------ pelanggan

    /**
     * Pesan layanan baru: membuat pesanan + invoice.
     * @param array{plan: string, slug: string, period_months: int, note: ?string} $data
     * @return array<string, mixed> invoice
     */
    public function placeOrder(array $user, array $data): array
    {
        if (trim((string) ($user['email'] ?? '')) === '' || trim((string) ($user['phone'] ?? '')) === '') {
            throw new HttpException(422, 'PROFILE_INCOMPLETE', 'Lengkapi email dan nomor WhatsApp di menu Profil sebelum memesan.');
        }
        $this->assertOpenLimit((int) $user['id']);
        $this->assertSlugFree($data['slug']);
        $plan = Plans::get($data['plan']);
        $amount = Plans::amount($data['plan'], $data['period_months']);

        $this->pdo->prepare(
            'INSERT INTO orders (user_id, name, email, phone, plan, period_months, slug, note) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$user['id'], $user['full_name'] ?: $user['username'], $user['email'], $user['phone'], $data['plan'],
            $data['period_months'], $data['slug'], $data['note']]);
        $orderId = (int) $this->pdo->lastInsertId();

        $invoice = $this->createInvoice((int) $user['id'], $orderId, null, 'new', $data['plan'], $data['period_months'], $amount,
            sprintf('Hosting %s · %s · %d bulan', $plan['label'], $data['slug'], $data['period_months']));
        (new ChatAuto($this->pdo))->trigger('order_created', (int) $user['id'], [
            'layanan' => sprintf('%s · %s · %d bulan', $plan['label'], $data['slug'], $data['period_months']),
            'invoice' => (string) $invoice['number'], 'jumlah' => ChatAuto::idr($amount), 'tanggal' => ChatAuto::day((string) $invoice['due_date']),
        ]);
        return $invoice;
    }

    /** @return array<string, mixed> invoice perpanjangan */
    public function renew(array $user, array $tenant, int $months): array
    {
        if (!in_array($tenant['plan'], Plans::ORDERABLE, true)) {
            throw new HttpException(422, 'NOT_RENEWABLE', 'Paket ini tidak memerlukan perpanjangan');
        }
        $stmt = $this->pdo->prepare("SELECT 1 FROM invoices WHERE tenant_id = ? AND kind = 'renewal' AND status IN ('unpaid', 'verifying')");
        $stmt->execute([$tenant['id']]);
        if ($stmt->fetchColumn() !== false) {
            throw new HttpException(409, 'INVOICE_OPEN', 'Masih ada tagihan perpanjangan yang belum selesai untuk layanan ini');
        }
        $this->assertOpenLimit((int) $user['id']);
        $plan = Plans::get($tenant['plan']);
        return $this->createInvoice((int) $user['id'], null, (int) $tenant['id'], 'renewal', $tenant['plan'], $months,
            Plans::amount($tenant['plan'], $months) + Plans::addonsAmount($tenant, $months),
            sprintf('Perpanjangan %s%s · %s · %d bulan', $plan['label'], Plans::addonsLabel($tenant), $tenant['slug'], $months));
    }

    /**
     * Topping yang tersedia untuk layanan beserta harga prorata sisa masa aktif.
     * Topping hanya untuk layanan aktif, berlangganan, dan bukan akun utama (sama seperti upgrade).
     *
     * @return array{available: bool, reason: ?string, days_left: ?int, expires_at: ?string, open_invoice: ?array<string, mixed>, items: list<array<string, mixed>>}
     */
    public function addonOptions(array $tenant): array
    {
        $left = $tenant['expires_at'] === null ? null
            : (int) (new \DateTimeImmutable('today'))->diff(new \DateTimeImmutable((string) $tenant['expires_at']))->format('%r%a');
        $reason = match (true) {
            $tenant['status'] !== 'active' => 'Layanan harus aktif',
            !in_array($tenant['plan'], Plans::ORDERABLE, true) || $left === null => 'Akun ini tidak berlangganan sehingga tidak memakai topping',
            $left < 1 => 'Masa aktif habis hari ini. Perpanjang dulu sebelum membeli topping.',
            default => null,
        };
        $items = [];
        foreach (Plans::ADDONS as $kind => $a) {
            $qty = (int) $tenant[$a['column']];
            $items[] = [
                'kind' => $kind, 'label' => $a['label'], 'unit' => $a['unit'], 'price_month' => $a['price_month'],
                'quantity' => $qty, 'max_quantity' => $a['max_qty'], 'can_add' => max(0, $a['max_qty'] - $qty),
                'used' => $a['table'] === null ? null : TenantService::countOf($this->pdo, $a['table'], (int) $tenant['id']),
                'limit' => intdiv((int) $tenant[$a['limit']], $a['step']),
            ];
        }
        $open = $this->pdo->prepare("SELECT id, number, amount, status, description FROM invoices WHERE tenant_id = ? AND kind = 'addon' AND status IN ('unpaid', 'verifying') ORDER BY id DESC LIMIT 1");
        $open->execute([$tenant['id']]);
        $openInvoice = $open->fetch() ?: null;
        if ($openInvoice !== null) {
            $openInvoice['id'] = (int) $openInvoice['id'];
            $openInvoice['amount'] = (int) $openInvoice['amount'];
        }
        return ['available' => $reason === null, 'reason' => $reason, 'days_left' => $left, 'expires_at' => $tenant['expires_at'],
            'open_invoice' => $openInvoice, 'items' => $items];
    }

    /** Kurangi topping (tanpa pengembalian dana). @return array<string, mixed> opsi topping terbaru */
    public function reduceAddon(array $user, array $tenant, string $kind, int $newQty): array
    {
        return $this->addonOptions($this->tenants->reduceAddon((int) $user['id'], (int) $tenant['id'], $kind, $newQty));
    }

    /** @return array<string, mixed> invoice topping; batas bertambah setelah admin mengonfirmasi pembayaran */
    public function buyAddon(array $user, array $tenant, string $kind, int $qty): array
    {
        $options = $this->addonOptions($tenant);
        if (!$options['available']) {
            throw new HttpException(422, 'NOT_ADDABLE', (string) $options['reason']);
        }
        $addon = Plans::addon($kind);
        $current = (int) $tenant[$addon['column']];
        if ($qty < 1 || $current + $qty > $addon['max_qty']) {
            throw new HttpException(409, 'ADDON_LIMIT', "Topping {$addon['label']} maksimal {$addon['max_qty']} per layanan (sekarang $current)");
        }
        $stmt = $this->pdo->prepare("SELECT 1 FROM invoices WHERE tenant_id = ? AND kind = 'addon' AND status IN ('unpaid', 'verifying')");
        $stmt->execute([$tenant['id']]);
        if ($stmt->fetchColumn() !== false) {
            throw new HttpException(409, 'INVOICE_OPEN', 'Masih ada tagihan topping yang belum selesai untuk layanan ini');
        }
        $this->assertOpenLimit((int) $user['id']);
        $invoice = $this->createInvoice((int) $user['id'], null, (int) $tenant['id'], 'addon', (string) $tenant['plan'], 0,
            Plans::addonAmount($kind, $qty, (int) $options['days_left']),
            sprintf('Topping +%d %s · %s · sisa %d hari', $qty, $addon['unit'], $tenant['slug'], $options['days_left']));
        $this->pdo->prepare('UPDATE invoices SET addon_kind = ?, addon_qty = ? WHERE id = ?')->execute([$kind, $qty, $invoice['id']]);
        return $this->invoice((int) $invoice['id']);
    }

    /**
     * Opsi upgrade paket untuk layanan: biaya = selisih harga × sisa masa aktif.
     * @return array{days_left: int, expires_at: string, options: list<array<string, mixed>>}
     */
    public function upgradeQuote(array $tenant): array
    {
        if ($tenant['status'] !== 'active' || $tenant['expires_at'] === null || !in_array($tenant['plan'], Plans::ORDERABLE, true)) {
            throw new HttpException(422, 'NOT_UPGRADABLE', 'Layanan ini tidak bisa di-upgrade (harus aktif, berlangganan, dan bukan akun utama)');
        }
        $left = (int) (new \DateTimeImmutable('today'))->diff(new \DateTimeImmutable((string) $tenant['expires_at']))->format('%r%a');
        if ($left < 1) {
            throw new HttpException(422, 'NOT_UPGRADABLE', 'Masa aktif habis hari ini. Perpanjang dulu sebelum upgrade.');
        }
        $targets = Plans::upgradeTargets((string) $tenant['plan']);
        if ($targets === []) {
            throw new HttpException(422, 'NOT_UPGRADABLE', 'Layanan sudah di paket tertinggi');
        }
        return [
            'days_left' => $left,
            'expires_at' => (string) $tenant['expires_at'],
            'options' => array_map(static fn (string $p): array => [
                'plan' => $p, 'label' => Plans::ALL[$p]['label'], 'price_month' => Plans::ALL[$p]['price_month'],
                'disk_mb' => Plans::ALL[$p]['disk_mb'], 'max_domains' => Plans::ALL[$p]['max_domains'],
                'max_databases' => Plans::ALL[$p]['max_databases'], 'max_ftp' => Plans::ALL[$p]['max_ftp'],
                'amount' => Plans::upgradeAmount((string) $tenant['plan'], $p, $left),
            ], $targets),
        ];
    }

    /** @return array<string, mixed> invoice upgrade; paket berubah setelah admin mengonfirmasi pembayaran */
    public function upgrade(array $user, array $tenant, string $plan): array
    {
        $quote = $this->upgradeQuote($tenant);
        $option = null;
        foreach ($quote['options'] as $o) {
            if ($o['plan'] === $plan) {
                $option = $o;
            }
        }
        if ($option === null) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Paket tujuan tidak tersedia untuk upgrade', ['field' => 'plan']);
        }
        $stmt = $this->pdo->prepare("SELECT 1 FROM invoices WHERE tenant_id = ? AND kind = 'upgrade' AND status IN ('unpaid', 'verifying')");
        $stmt->execute([$tenant['id']]);
        if ($stmt->fetchColumn() !== false) {
            throw new HttpException(409, 'INVOICE_OPEN', 'Masih ada tagihan upgrade yang belum selesai untuk layanan ini');
        }
        $this->assertOpenLimit((int) $user['id']);
        return $this->createInvoice((int) $user['id'], null, (int) $tenant['id'], 'upgrade', $plan, 0, (int) $option['amount'],
            sprintf('Upgrade %s ke %s · %s · sisa %d hari', Plans::ALL[$tenant['plan']]['label'], $option['label'], $tenant['slug'], $quote['days_left']));
    }

    /**
     * Kirim data pembayaran (dan bukti transfer) → status "verifying".
     * @param array{payer_name: string, payment_method: string, payment_note: ?string} $data
     * @param array<string, mixed>|null $file entri $_FILES (opsional)
     */
    public function submitPayment(int $userId, int $invoiceId, array $data, ?array $file): array
    {
        $invoice = $this->ownedInvoice($userId, $invoiceId);
        if (!in_array($invoice['status'], ['unpaid', 'verifying'], true)) {
            throw new HttpException(409, 'INVOICE_CLOSED', 'Tagihan ini sudah ' . ($invoice['status'] === 'paid' ? 'lunas' : 'dibatalkan'));
        }
        $proof = $file !== null ? $this->storeProof($invoiceId, $file) : null;
        if ($proof !== null && $invoice['proof_file'] !== null) {
            $this->deleteProof((string) $invoice['proof_file']);
        }
        $this->pdo->prepare("UPDATE invoices SET status = 'verifying', payer_name = ?, payment_method = ?, payment_note = ?, proof_file = COALESCE(?, proof_file), admin_note = NULL WHERE id = ?")
            ->execute([$data['payer_name'], $data['payment_method'], $data['payment_note'], $proof, $invoiceId]);
        if ($invoice['status'] === 'unpaid') {   // hanya kiriman pertama; unggah ulang tidak memicu pesan lagi
            (new ChatAuto($this->pdo))->trigger('payment_submitted', $userId, ['invoice' => (string) $invoice['number'], 'jumlah' => ChatAuto::idr($invoice['amount'])]);
        }
        return $this->invoice($invoiceId);
    }

    public function cancel(int $userId, int $invoiceId): array
    {
        $invoice = $this->ownedInvoice($userId, $invoiceId);
        if ($invoice['status'] !== 'unpaid') {
            throw new HttpException(409, 'INVOICE_CLOSED', 'Hanya tagihan yang belum dibayar yang bisa dibatalkan');
        }
        return $this->close($invoice, 'cancelled', null);
    }

    /** @return array<string, mixed> ringkasan Area Klien */
    public function summary(int $userId, ?int $legacyTenantId): array
    {
        $services = $this->tenants->forUser($userId, $legacyTenantId);
        $today = new \DateTimeImmutable('today');
        $expiring = [];
        $active = 0;
        $suspended = 0;
        $domains = 0;
        foreach ($services as $t) {
            $t['status'] === 'suspended' ? $suspended++ : $active++;
            $domains += (int) $t['used_domains'];
            if ($t['expires_at'] !== null && $t['plan'] !== 'utama') {
                $left = (int) $today->diff(new \DateTimeImmutable((string) $t['expires_at']))->format('%r%a');
                if ($left <= 14) {
                    $expiring[] = ['id' => (int) $t['id'], 'slug' => $t['slug'], 'name' => $t['name'], 'expires_at' => $t['expires_at'], 'days_left' => $left, 'status' => $t['status']];
                }
            }
        }
        $stmt = $this->pdo->prepare("SELECT COUNT(*), COALESCE(SUM(amount), 0) FROM invoices WHERE user_id = ? AND status = 'unpaid'");
        $stmt->execute([$userId]);
        [$unpaidCount, $unpaidTotal] = $stmt->fetch(PDO::FETCH_NUM);
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM invoices WHERE user_id = ? AND status = 'verifying'");
        $stmt->execute([$userId]);

        usort($expiring, static fn (array $a, array $b): int => $a['days_left'] <=> $b['days_left']);
        return [
            'services' => ['total' => count($services), 'active' => $active, 'suspended' => $suspended],
            'domains' => $domains,
            'expiring' => $expiring,
            'unpaid' => ['count' => (int) $unpaidCount, 'total' => (int) $unpaidTotal],
            'verifying' => (int) $stmt->fetchColumn(),
        ];
    }

    /** Info rekening untuk halaman pembayaran (dari .env). @return array<string, string|null> */
    public static function paymentInfo(): array
    {
        $get = static function (string $key): ?string {
            $v = Config::get($key);
            return $v === null || $v === '' || str_starts_with($v, 'isi_') ? null : $v;
        };
        return [
            'bank' => $get('BILLING_BANK'),
            'account_no' => $get('BILLING_ACCOUNT_NO'),
            'account_name' => $get('BILLING_ACCOUNT_NAME'),
            'note' => $get('BILLING_NOTE'),
            'qris' => self::findQris(self::defaultProofDir()) !== null,
        ];
    }

    private static function defaultProofDir(): string
    {
        return dirname(__DIR__, 2) . '/storage/proofs';
    }

    /** @return string|null path gambar QRIS yang diunggah admin */
    private static function findQris(string $dir): ?string
    {
        foreach (array_values(self::PROOF_TYPES) as $ext) {
            if (is_file("$dir/qris.$ext")) {
                return "$dir/qris.$ext";
            }
        }
        return null;
    }

    // ------------------------------------------------------------------ daftar & detail

    /** @return list<array<string, mixed>> */
    public function invoices(?int $userId, ?string $status = null): array
    {
        $where = [];
        $params = [];
        if ($userId !== null) {
            $where[] = 'i.user_id = ?';
            $params[] = $userId;
        }
        if ($status !== null) {
            $where[] = 'i.status = ?';
            $params[] = $status;
        }
        $sql = self::SELECT . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where)) . ' ORDER BY i.id DESC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return array_map([self::class, 'present'], $stmt->fetchAll());
    }

    /** @return array<string, mixed> */
    public function invoice(int $invoiceId): array
    {
        $stmt = $this->pdo->prepare(self::SELECT . ' WHERE i.id = ?');
        $stmt->execute([$invoiceId]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw new HttpException(404, 'INVOICE_NOT_FOUND', 'Tagihan tidak ditemukan');
        }
        return self::present($row);
    }

    /** Path file bukti transfer (hanya pemilik atau admin). @return array{path: string, name: string} */
    public function proof(array $user, int $invoiceId): array
    {
        $invoice = $this->invoice($invoiceId);
        if ($user['role'] !== 'admin' && (int) $invoice['user_id'] !== (int) $user['id']) {
            throw new HttpException(404, 'INVOICE_NOT_FOUND', 'Tagihan tidak ditemukan');
        }
        $stmt = $this->pdo->prepare('SELECT proof_file FROM invoices WHERE id = ?');
        $stmt->execute([$invoiceId]);
        $file = (string) $stmt->fetchColumn();
        $path = $this->proofRoot() . '/' . basename($file);
        if ($file === '' || !is_file($path)) {
            throw new HttpException(404, 'PROOF_NOT_FOUND', 'Bukti pembayaran belum diunggah');
        }
        return ['path' => $path, 'name' => $file];
    }

    // ------------------------------------------------------------------ admin

    /**
     * Konfirmasi pembayaran: invoice lunas lalu layanan dibuat / diperpanjang.
     * @return array<string, mixed> invoice + hasil (tenant, website)
     */
    public function confirm(int $adminId, int $invoiceId, ?string $note): array
    {
        $row = $this->invoiceRow($invoiceId);
        if (!in_array($row['status'], ['unpaid', 'verifying'], true)) {
            throw new HttpException(409, 'INVOICE_CLOSED', 'Tagihan ini sudah ' . ($row['status'] === 'paid' ? 'lunas' : 'dibatalkan'));
        }
        $result = ['website' => null, 'website_note' => null];
        $tenantId = $row['tenant_id'] !== null ? (int) $row['tenant_id'] : null;
        $months = (int) $row['period_months'];

        if ($row['kind'] === 'new') {
            $order = $this->orderRow((int) $row['order_id']);
            // Percobaan pembuatan sebelumnya yang gagal meninggalkan baris 'failed'; bersihkan agar bisa diulang.
            $this->pdo->prepare("DELETE FROM tenants WHERE slug = ? AND status = 'failed'")->execute([$order['slug']]);
            $this->assertSlugFree($order['slug'], (int) $order['id']);
            $expires = (new \DateTimeImmutable('today'))->modify("+$months months")->format('Y-m-d');
            $tenant = $this->tenants->create($adminId, [
                'name' => $order['name'], 'slug' => $order['slug'], 'plan' => $order['plan'],
                'owner_id' => (int) $row['user_id'], 'expires_at' => $expires,
            ]);
            $tenantId = (int) $tenant['id'];
            $this->pdo->prepare("UPDATE orders SET status = 'approved', tenant_id = ?, handled_by = ?, handled_at = ? WHERE id = ?")
                ->execute([$tenantId, $adminId, date('Y-m-d H:i:s'), $order['id']]);
            [$result['website'], $result['website_note']] = $this->createSubdomain($adminId, $tenantId, $order['slug']);
        } elseif ($row['kind'] === 'addon') {
            $this->tenants->applyAddon($adminId, (int) $tenantId, (string) $row['addon_kind'], (int) $row['addon_qty']);
        } elseif ($row['kind'] === 'upgrade') {
            $current = $this->tenants->find((int) $tenantId);
            if ($current['plan'] !== $row['plan']) {
                $this->tenants->changePlan($adminId, (int) $tenantId, (string) $row['plan']);
            }
        } else {
            $this->tenants->extend($adminId, (int) $tenantId, $months);
        }

        $this->pdo->prepare("UPDATE invoices SET status = 'paid', paid_at = ?, handled_by = ?, tenant_id = ?, admin_note = ? WHERE id = ?")
            ->execute([date('Y-m-d H:i:s'), $adminId, $tenantId, $note, $invoiceId]);
        $logId = $this->logger->start($adminId, $tenantId, 'invoice.confirm', (string) ($row['number'] ?? "#$invoiceId"));
        $this->logger->success($logId, $row['description'] . ' — lunas');
        $name = $tenantId !== null ? (string) ($this->tenants->find($tenantId)['name'] ?? '') : '';
        (new ChatAuto($this->pdo))->trigger('payment_confirmed', (int) $row['user_id'], [
            'invoice' => (string) ($row['number'] ?? "#$invoiceId"), 'layanan' => $name !== '' ? $name : 'Layanan Anda',
            'alamat' => $result['website'] !== null ? 'Alamat website: ' . $result['website'] : '',
        ]);
        return $this->invoice($invoiceId) + $result;
    }

    /** Tolak bukti pembayaran: tagihan kembali "unpaid" dengan catatan untuk pelanggan. */
    public function rejectPayment(int $adminId, int $invoiceId, string $note): array
    {
        $row = $this->invoiceRow($invoiceId);
        if ($row['status'] !== 'verifying') {
            throw new HttpException(409, 'INVOICE_NOT_VERIFYING', 'Hanya pembayaran yang sedang diverifikasi yang bisa ditolak');
        }
        $this->pdo->prepare("UPDATE invoices SET status = 'unpaid', admin_note = ?, handled_by = ? WHERE id = ?")->execute([$note, $adminId, $invoiceId]);
        $logId = $this->logger->start($adminId, $row['tenant_id'] !== null ? (int) $row['tenant_id'] : null, 'invoice.reject', (string) ($row['number'] ?? "#$invoiceId"));
        $this->logger->success($logId, $note);
        (new ChatAuto($this->pdo))->trigger('payment_rejected', (int) $row['user_id'], ['invoice' => (string) ($row['number'] ?? "#$invoiceId"), 'catatan' => $note]);
        return $this->invoice($invoiceId);
    }

    /** Batalkan tagihan (admin), mis. pesanan palsu. */
    public function adminCancel(int $adminId, int $invoiceId, ?string $note): array
    {
        $row = $this->invoiceRow($invoiceId);
        if (!in_array($row['status'], ['unpaid', 'verifying'], true)) {
            throw new HttpException(409, 'INVOICE_CLOSED', 'Tagihan ini sudah ' . ($row['status'] === 'paid' ? 'lunas' : 'dibatalkan'));
        }
        return $this->close($row, 'cancelled', $note, $adminId);
    }

    // ------------------------------------------------------------------ laporan (admin)

    /**
     * Pendapatan per bulan (tagihan lunas) untuk $months bulan terakhir, bulan ini terakhir.
     * @return array{months: list<array<string, mixed>>, summary: array<string, int>}
     */
    public function revenueReport(int $months): array
    {
        $months = max(1, min(24, $months));
        $first = (new \DateTimeImmutable('first day of this month'))->modify('-' . ($months - 1) . ' months');
        $buckets = [];
        for ($i = 0; $i < $months; $i++) {
            $key = $first->modify("+$i months")->format('Y-m');
            $buckets[$key] = ['month' => $key, 'paid_count' => 0, 'total' => 0, 'new' => 0, 'renewal' => 0, 'upgrade' => 0, 'addon' => 0];
        }
        $stmt = $this->pdo->prepare("SELECT paid_at, amount, kind FROM invoices WHERE status = 'paid' AND paid_at >= ?");
        $stmt->execute([$first->format('Y-m-d 00:00:00')]);
        foreach ($stmt->fetchAll() as $row) {
            $key = substr((string) $row['paid_at'], 0, 7);
            if (!isset($buckets[$key])) {
                continue;
            }
            $buckets[$key]['paid_count']++;
            $buckets[$key]['total'] += (int) $row['amount'];
            $buckets[$key][in_array($row['kind'], ['renewal', 'upgrade', 'addon'], true) ? $row['kind'] : 'new'] += (int) $row['amount'];
        }
        $list = array_values($buckets);
        $all = $this->pdo->query("SELECT COUNT(*), COALESCE(SUM(amount), 0) FROM invoices WHERE status = 'paid'")->fetch(PDO::FETCH_NUM);
        $summary = [
            'this_month' => $list[count($list) - 1]['total'],
            'last_month' => count($list) > 1 ? $list[count($list) - 2]['total'] : 0,
            'period_total' => array_sum(array_column($list, 'total')),
            'all_time_total' => (int) $all[1],
            'all_time_count' => (int) $all[0],
        ];
        return ['months' => $list, 'summary' => $summary];
    }

    /**
     * Ekspor tagihan ke CSV (Excel). Sel yang diawali = + - @ diberi tanda kutip agar tidak dieksekusi sebagai rumus.
     */
    public function exportCsv(?string $status, ?string $from, ?string $to): string
    {
        $where = [];
        $params = [];
        if ($status !== null) {
            $where[] = 'i.status = ?';
            $params[] = $status;
        }
        if ($from !== null) {
            $where[] = 'i.created_at >= ?';
            $params[] = "$from 00:00:00";
        }
        if ($to !== null) {
            $where[] = 'i.created_at <= ?';
            $params[] = "$to 23:59:59";
        }
        $stmt = $this->pdo->prepare(self::SELECT . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where)) . ' ORDER BY i.id');
        $stmt->execute($params);
        $safe = static fn (mixed $v): string => preg_match('/^[=+\-@\t\r]/', (string) $v) === 1 ? "'" . $v : (string) $v;
        $labels = ['unpaid' => 'Belum dibayar', 'verifying' => 'Diverifikasi', 'paid' => 'Lunas', 'cancelled' => 'Dibatalkan'];

        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['Nomor', 'Dibuat', 'Pelanggan', 'Username', 'Email', 'WhatsApp', 'Deskripsi', 'Jenis', 'Paket', 'Lama (bulan)',
            'Jumlah (Rp)', 'Status', 'Jatuh tempo', 'Tanggal bayar', 'Metode', 'Nama pengirim'], ',', '"', '');
        foreach ($stmt->fetchAll() as $r) {
            fputcsv($out, array_map($safe, [
                $r['number'], $r['created_at'], $r['customer_name'] ?? '', $r['customer_username'], $r['customer_email'] ?? '', $r['customer_phone'] ?? '',
                $r['description'], ['renewal' => 'Perpanjangan', 'upgrade' => 'Upgrade', 'addon' => 'Topping'][$r['kind']] ?? 'Baru', $r['plan'], $r['period_months'],
                $r['amount'], $labels[$r['status']] ?? $r['status'], $r['due_date'] ?? '', $r['paid_at'] ?? '', $r['payment_method'] ?? '', $r['payer_name'] ?? '',
            ]), ',', '"', '');
        }
        rewind($out);
        return (string) stream_get_contents($out);
    }

    // ------------------------------------------------------------------ langganan bulanan

    /**
     * Tagihan perpanjangan otomatis (jadwal harian): layanan yang masa aktifnya habis dalam $remindDays hari
     * (atau sudah lewat) dibuatkan invoice 1 bulan, jatuh tempo pada tanggal berakhir. Satu tagihan per siklus:
     * bila pelanggan membatalkannya, tagihan tidak dibuat ulang. Yang tidak dibayar ditangguhkan oleh
     * TenantService::suspendExpired setelah masa tenggang.
     * @return list<string> nomor invoice yang dibuat
     */
    public function generateRenewalInvoices(int $remindDays): array
    {
        $today = new \DateTimeImmutable('today');
        $stmt = $this->pdo->prepare(
            "SELECT id, name, slug, plan, owner_id, expires_at, addon_databases FROM tenants
              WHERE owner_id IS NOT NULL AND expires_at IS NOT NULL AND status IN ('active', 'suspended')
                AND plan IN ('" . implode("','", Plans::ORDERABLE) . "') AND expires_at <= ?"
        );
        $stmt->execute([$today->modify("+$remindDays days")->format('Y-m-d')]);
        $created = [];
        foreach ($stmt->fetchAll() as $t) {
            $expires = new \DateTimeImmutable((string) $t['expires_at']);
            $windowStart = $expires->modify("-$remindDays days")->format('Y-m-d 00:00:00');
            $has = $this->pdo->prepare(
                "SELECT 1 FROM invoices WHERE tenant_id = ? AND kind = 'renewal'
                   AND (status IN ('unpaid', 'verifying') OR created_at >= ?) LIMIT 1"
            );
            $has->execute([$t['id'], $windowStart]);
            if ($has->fetchColumn() !== false) {
                continue;
            }
            $plan = Plans::get($t['plan']);
            $due = max($expires, $today)->format('Y-m-d');
            $monthly = Plans::amount($t['plan'], 1) + Plans::addonsAmount($t, 1);
            $invoice = $this->createInvoice((int) $t['owner_id'], null, (int) $t['id'], 'renewal', $t['plan'], 1, $monthly,
                sprintf('Perpanjangan bulanan %s%s · %s · 1 bulan (otomatis)', $plan['label'], Plans::addonsLabel($t), $t['slug']), $due);
            $logId = $this->logger->start(null, (int) $t['id'], 'invoice.auto', (string) $invoice['number']);
            $this->logger->success($logId, 'tagihan perpanjangan otomatis, jatuh tempo ' . $due);
            (new ChatAuto($this->pdo))->trigger('renewal_invoice', (int) $t['owner_id'], [
                'layanan' => (string) $t['name'], 'invoice' => (string) $invoice['number'],
                'jumlah' => ChatAuto::idr($monthly), 'tanggal' => ChatAuto::day((string) $t['expires_at']),
            ]);
            $created[] = (string) $invoice['number'];
        }
        return $created;
    }

    /**
     * Daftar langganan semua layanan + ringkasan untuk Dashboard admin.
     * Status: active | expiring (<= $remindDays hari) | overdue (lewat, masih masa tenggang) | suspended | no_expiry.
     * @return array{summary: array<string, mixed>, items: list<array<string, mixed>>}
     */
    public function subscriptions(int $remindDays, int $graceDays): array
    {
        $today = new \DateTimeImmutable('today');
        $open = [];
        foreach ($this->pdo->query(
            "SELECT id, number, tenant_id, status, amount, due_date FROM invoices
              WHERE tenant_id IS NOT NULL AND kind = 'renewal' AND status IN ('unpaid', 'verifying') ORDER BY id"
        )->fetchAll() as $inv) {
            $open[(int) $inv['tenant_id']] = $inv;
        }
        $rows = $this->pdo->query(
            "SELECT t.id, t.name, t.slug, t.plan, t.status, t.internal, t.expires_at, t.created_at, t.addon_databases,
                    COALESCE(u.full_name, u.username) AS owner_name, u.phone AS owner_phone
               FROM tenants t LEFT JOIN users u ON u.id = t.owner_id
              WHERE t.status IN ('active', 'suspended') ORDER BY t.expires_at IS NULL, t.expires_at, t.id"
        )->fetchAll();

        $items = [];
        $sum = ['total' => 0, 'active' => 0, 'expiring' => 0, 'overdue' => 0, 'suspended' => 0, 'no_expiry' => 0, 'monthly_revenue' => 0, 'internal' => 0];
        foreach ($rows as $t) {
            $left = $t['expires_at'] === null ? null : (int) $today->diff(new \DateTimeImmutable((string) $t['expires_at']))->format('%r%a');
            $state = match (true) {
                $t['status'] === 'suspended' => 'suspended',
                $left === null => 'no_expiry',
                $left < 0 => 'overdue',
                $left <= $remindDays => 'expiring',
                default => 'active',
            };
            $price = (Plans::ALL[$t['plan']]['price_month'] ?? 0) + Plans::addonsAmount($t, 1);
            // Akun internal/demo (termasuk paket utama) tampil di daftar tetapi tidak dihitung sebagai langganan/pendapatan pelanggan.
            $internal = (int) $t['internal'] === 1 || $t['plan'] === 'utama';
            if ($internal) {
                $sum['internal']++;
            } else {
                $sum['total']++;
                $sum[$state]++;
                if ($state !== 'suspended') {
                    $sum['monthly_revenue'] += $price;
                }
            }
            $inv = $open[(int) $t['id']] ?? null;
            $items[] = [
                'id' => (int) $t['id'], 'name' => $t['name'], 'slug' => $t['slug'], 'plan' => $t['plan'], 'internal' => $internal,
                'plan_label' => Plans::ALL[$t['plan']]['label'] ?? $t['plan'], 'price_month' => $price,
                'owner_name' => $t['owner_name'], 'owner_phone' => $t['owner_phone'],
                'expires_at' => $t['expires_at'], 'days_left' => $left, 'state' => $state,
                'suspend_on' => $t['expires_at'] === null ? null
                    : (new \DateTimeImmutable((string) $t['expires_at']))->modify('+' . ($graceDays + 1) . ' days')->format('Y-m-d'),
                'open_invoice' => $inv === null ? null : [
                    'id' => (int) $inv['id'], 'number' => $inv['number'], 'status' => $inv['status'],
                    'amount' => (int) $inv['amount'], 'due_date' => $inv['due_date'],
                ],
            ];
        }
        $unpaid = $this->pdo->query("SELECT COUNT(*), COALESCE(SUM(amount), 0) FROM invoices WHERE status = 'unpaid'")->fetch(PDO::FETCH_NUM);
        $sum['unpaid_count'] = (int) $unpaid[0];
        $sum['unpaid_total'] = (int) $unpaid[1];
        $sum['remind_days'] = $remindDays;
        $sum['grace_days'] = $graceDays;
        $sum['auto_invoice'] = Config::bool('BILLING_AUTO_INVOICE', true);
        return ['summary' => $sum, 'items' => $items];
    }

    // ------------------------------------------------------------------ internal

    private const SELECT = "SELECT i.id, i.number, i.user_id, i.order_id, i.tenant_id, i.kind, i.description, i.plan, i.period_months, i.addon_kind, i.addon_qty, i.amount,
            i.status, i.due_date, i.payer_name, i.payment_method, i.payment_note, i.proof_file, i.admin_note, i.paid_at, i.created_at,
            u.username AS customer_username, u.full_name AS customer_name, u.email AS customer_email, u.phone AS customer_phone,
            t.slug AS tenant_slug
         FROM invoices i
         JOIN users u ON u.id = i.user_id
         LEFT JOIN tenants t ON t.id = i.tenant_id";

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private static function present(array $row): array
    {
        $row['has_proof'] = $row['proof_file'] !== null;
        unset($row['proof_file']);
        foreach (['id', 'user_id', 'amount', 'period_months'] as $key) {
            $row[$key] = (int) $row[$key];
        }
        foreach (['order_id', 'tenant_id', 'addon_qty'] as $key) {
            $row[$key] = $row[$key] !== null ? (int) $row[$key] : null;
        }
        return $row;
    }

    /** @return array<string, mixed> */
    private function createInvoice(int $userId, ?int $orderId, ?int $tenantId, string $kind, string $plan, int $months, int $amount, string $description, ?string $due = null): array
    {
        $due ??= (new \DateTimeImmutable('today'))->modify('+' . self::DUE_DAYS . ' days')->format('Y-m-d');
        $this->pdo->prepare(
            'INSERT INTO invoices (user_id, order_id, tenant_id, kind, description, plan, period_months, amount, due_date) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$userId, $orderId, $tenantId, $kind, $description, $plan, $months, $amount, $due]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('UPDATE invoices SET number = ? WHERE id = ?')->execute([sprintf('INV-%s-%04d', date('Ym'), $id), $id]);
        return $this->invoice($id);
    }

    /** @param array<string, mixed> $invoice */
    private function close(array $invoice, string $status, ?string $note, ?int $adminId = null): array
    {
        $this->pdo->prepare('UPDATE invoices SET status = ?, admin_note = ?, handled_by = ? WHERE id = ?')->execute([$status, $note, $adminId, $invoice['id']]);
        if ($invoice['order_id'] !== null) {
            $this->pdo->prepare("UPDATE orders SET status = 'cancelled' WHERE id = ? AND status = 'pending'")->execute([$invoice['order_id']]);
        }
        if ($invoice['proof_file'] !== null) {
            $this->deleteProof((string) $invoice['proof_file']);
        }
        return $this->invoice((int) $invoice['id']);
    }

    /** @return array<string, mixed> baris mentah invoice (termasuk proof_file) */
    private function invoiceRow(int $invoiceId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM invoices WHERE id = ?');
        $stmt->execute([$invoiceId]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw new HttpException(404, 'INVOICE_NOT_FOUND', 'Tagihan tidak ditemukan');
        }
        return $row;
    }

    /** @return array<string, mixed> */
    private function ownedInvoice(int $userId, int $invoiceId): array
    {
        $row = $this->invoiceRow($invoiceId);
        if ((int) $row['user_id'] !== $userId) {
            throw new HttpException(404, 'INVOICE_NOT_FOUND', 'Tagihan tidak ditemukan');
        }
        return $row;
    }

    /** @return array<string, mixed> */
    private function orderRow(int $orderId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM orders WHERE id = ?');
        $stmt->execute([$orderId]);
        $order = $stmt->fetch();
        if ($order === false || $order['status'] !== 'pending') {
            throw new HttpException(409, 'ORDER_HANDLED', 'Pesanan sudah diproses atau tidak ditemukan');
        }
        return $order;
    }

    private function assertOpenLimit(int $userId): void
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM invoices WHERE user_id = ? AND status IN ('unpaid', 'verifying')");
        $stmt->execute([$userId]);
        if ((int) $stmt->fetchColumn() >= self::MAX_OPEN_INVOICES) {
            throw new HttpException(409, 'TOO_MANY_OPEN', 'Selesaikan atau batalkan tagihan yang belum dibayar sebelum membuat pesanan baru');
        }
    }

    /** Username hosting tidak boleh dipakai layanan, login, atau pesanan lain yang menunggu. */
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
                throw new HttpException(409, 'SLUG_TAKEN', "Username hosting '$slug' sudah dipakai, pilih yang lain", ['field' => 'slug']);
            }
        }
    }

    /** @return array{0: ?string, 1: ?string} [alamat website, catatan galat] */
    private function createSubdomain(int $adminId, int $tenantId, string $slug): array
    {
        if ($this->domains === null || $this->baseDomain === null || $this->baseDomain === '') {
            return [null, null];
        }
        $domain = $slug . '.' . $this->baseDomain;
        try {
            $this->domains->create($adminId, $this->tenants->find($tenantId), $domain, '');
            return ["https://$domain", null];
        } catch (HttpException $e) {
            return [null, "Subdomain $domain gagal dibuat: " . $e->getMessage()];
        }
    }

    private function proofRoot(): string
    {
        $dir = $this->proofDir ?? self::defaultProofDir();
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new HttpException(500, 'STORAGE_ERROR', 'Folder penyimpanan bukti pembayaran tidak bisa dibuat');
        }
        return $dir;
    }

    /** @param array<string, mixed> $file @return string nama file tersimpan */
    /**
     * Periksa unggahan gambar (JPG/PNG/WEBP, maks 2 MB, dicek dari isi file).
     * @return array{0: string, 1: string} [path tmp, ekstensi]
     */
    private function checkImage(array $file, string $field): array
    {
        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($error !== UPLOAD_ERR_OK) {
            $message = match ($error) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Gambar terlalu besar (maksimal 2 MB)',
                default => 'Upload gagal (kode ' . (string) $error . ')',
            };
            throw new HttpException(422, 'UPLOAD_FAILED', $message, ['field' => $field]);
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        $size = (int) ($file['size'] ?? 0);
        if ($size < 1 || $size > self::PROOF_MAX_BYTES) {
            throw new HttpException(422, 'UPLOAD_FAILED', 'Gambar harus berukuran maksimal 2 MB', ['field' => $field]);
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if (!isset(self::PROOF_TYPES[$mime])) {
            throw new HttpException(422, 'UPLOAD_FAILED', 'File harus berupa gambar JPG, PNG, atau WEBP', ['field' => $field]);
        }
        return [$tmp, self::PROOF_TYPES[$mime]];
    }

    private function storeProof(int $invoiceId, array $file): string
    {
        [$tmp, $ext] = $this->checkImage($file, 'proof');
        $name = sprintf('inv%d_%s.%s', $invoiceId, bin2hex(random_bytes(8)), $ext);
        if (!copy($tmp, $this->proofRoot() . '/' . $name)) {
            throw new HttpException(500, 'STORAGE_ERROR', 'Bukti pembayaran gagal disimpan');
        }
        return $name;
    }

    /** Hapus semua tagihan, pesanan, dan bukti pembayaran milik pelanggan (saat pelanggan dihapus admin). */
    public function purgeCustomer(int $userId): void
    {
        $stmt = $this->pdo->prepare('SELECT proof_file FROM invoices WHERE user_id = ? AND proof_file IS NOT NULL');
        $stmt->execute([$userId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $file) {
            $this->deleteProof((string) $file);
        }
        $this->pdo->prepare('DELETE FROM invoices WHERE user_id = ?')->execute([$userId]);
        $this->pdo->prepare('DELETE FROM orders WHERE user_id = ?')->execute([$userId]);
    }

    // ------------------------------------------------------------------ QRIS (gambar dari admin)

    /** Simpan / ganti gambar QRIS pembayaran (admin). */
    public function saveQris(int $adminId, array $file): void
    {
        [$tmp, $ext] = $this->checkImage($file, 'qris');
        $dir = $this->proofRoot();
        $target = "$dir/qris.$ext";
        if (!copy($tmp, $target)) {
            throw new HttpException(500, 'STORAGE_ERROR', 'Gambar QRIS gagal disimpan');
        }
        @chmod($target, 0660);
        $this->removeQrisExcept($dir, $target);
        $logId = $this->logger->start($adminId, null, 'billing.qris', 'qris.' . $ext);
        $this->logger->success($logId, 'gambar QRIS diperbarui');
    }

    public function deleteQris(int $adminId): void
    {
        $this->removeQrisExcept($this->proofRoot(), null);
        $logId = $this->logger->start($adminId, null, 'billing.qris', 'hapus');
        $this->logger->success($logId, 'gambar QRIS dihapus');
    }

    /** @return array{path: string, name: string} */
    public function qris(): array
    {
        $path = self::findQris($this->proofRoot());
        if ($path === null) {
            throw new HttpException(404, 'QRIS_NOT_FOUND', 'QRIS belum diatur admin');
        }
        return ['path' => $path, 'name' => basename($path)];
    }

    private function removeQrisExcept(string $dir, ?string $keep): void
    {
        foreach (array_values(self::PROOF_TYPES) as $ext) {
            $f = "$dir/qris.$ext";
            if ($f !== $keep && is_file($f)) {
                unlink($f);
            }
        }
    }

    private function deleteProof(string $file): void
    {
        $path = $this->proofRoot() . '/' . basename($file);
        if (is_file($path)) {
            unlink($path);
        }
    }
}
