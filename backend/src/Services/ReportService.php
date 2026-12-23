<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Plans;
use PDO;

/** Data ringkasan untuk halaman Laporan admin (grafik). Dikelompokkan di PHP agar sama di MariaDB dan SQLite (tes). */
final class ReportService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return array{
     *   growth: list<array{month: string, customers: int, tenants: int}>,
     *   plans: list<array{plan: string, label: string, count: int}>,
     *   tenant_status: array<string, int>,
     *   invoice_status: list<array{status: string, count: int, amount: int}>,
     *   activity: list<array{date: string, success: int, failed: int}>,
     *   totals: array<string, int>
     * }
     */
    public function overview(int $months = 12, ?\DateTimeImmutable $today = null): array
    {
        $months = max(3, min(24, $months));
        $today ??= new \DateTimeImmutable('today');
        $first = $today->modify('first day of this month')->modify('-' . ($months - 1) . ' months');

        // pertumbuhan: pelanggan baru dan layanan baru per bulan (akun internal/demo tidak dihitung)
        $growth = [];
        for ($i = 0; $i < $months; $i++) {
            $key = $first->modify("+$i months")->format('Y-m');
            $growth[$key] = ['month' => $key, 'customers' => 0, 'tenants' => 0];
        }
        $stmt = $this->pdo->prepare("SELECT created_at FROM users WHERE role = 'customer' AND created_at >= ?");
        $stmt->execute([$first->format('Y-m-d 00:00:00')]);
        foreach ($stmt->fetchAll() as $row) {
            $k = substr((string) $row['created_at'], 0, 7);
            if (isset($growth[$k])) {
                $growth[$k]['customers']++;
            }
        }
        $stmt = $this->pdo->prepare('SELECT created_at FROM tenants WHERE internal = 0 AND created_at >= ?');
        $stmt->execute([$first->format('Y-m-d 00:00:00')]);
        foreach ($stmt->fetchAll() as $row) {
            $k = substr((string) $row['created_at'], 0, 7);
            if (isset($growth[$k])) {
                $growth[$k]['tenants']++;
            }
        }

        // komposisi paket dan status layanan (hanya layanan pelanggan)
        $plans = [];
        foreach (Plans::ALL as $key => $p) {
            $plans[$key] = ['plan' => $key, 'label' => $p['label'], 'count' => 0];
        }
        $tenantStatus = ['active' => 0, 'suspended' => 0, 'provisioning' => 0, 'failed' => 0];
        foreach ($this->pdo->query('SELECT plan, status FROM tenants WHERE internal = 0')->fetchAll() as $row) {
            if (isset($plans[$row['plan']]) && in_array($row['status'], ['active', 'suspended'], true)) {
                $plans[$row['plan']]['count']++;
            }
            if (isset($tenantStatus[$row['status']])) {
                $tenantStatus[$row['status']]++;
            }
        }

        // tagihan menurut status
        $inv = ['unpaid' => [0, 0], 'verifying' => [0, 0], 'paid' => [0, 0], 'cancelled' => [0, 0]];
        foreach ($this->pdo->query('SELECT status, COUNT(*) AS n, COALESCE(SUM(amount), 0) AS total FROM invoices GROUP BY status')->fetchAll() as $row) {
            if (isset($inv[$row['status']])) {
                $inv[$row['status']] = [(int) $row['n'], (int) $row['total']];
            }
        }
        $invoiceStatus = [];
        foreach ($inv as $status => [$n, $total]) {
            $invoiceStatus[] = ['status' => $status, 'count' => $n, 'amount' => $total];
        }

        // aktivitas provisioning 14 hari terakhir
        $activity = [];
        for ($i = 13; $i >= 0; $i--) {
            $d = $today->modify("-$i days")->format('Y-m-d');
            $activity[$d] = ['date' => $d, 'success' => 0, 'failed' => 0];
        }
        $stmt = $this->pdo->prepare("SELECT created_at, status FROM provisioning_logs WHERE created_at >= ? AND status IN ('success', 'failed')");
        $stmt->execute([$today->modify('-13 days')->format('Y-m-d 00:00:00')]);
        foreach ($stmt->fetchAll() as $row) {
            $d = substr((string) $row['created_at'], 0, 10);
            if (isset($activity[$d])) {
                $activity[$d][$row['status']]++;
            }
        }

        $totals = [
            'customers' => (int) $this->pdo->query("SELECT COUNT(*) FROM users WHERE role = 'customer'")->fetchColumn(),
            'tenants_active' => $tenantStatus['active'],
            'tenants_internal' => (int) $this->pdo->query('SELECT COUNT(*) FROM tenants WHERE internal = 1')->fetchColumn(),
            'open_invoices' => $inv['unpaid'][0] + $inv['verifying'][0],
        ];

        return [
            'growth' => array_values($growth),
            'plans' => array_values($plans),
            'tenant_status' => $tenantStatus,
            'invoice_status' => $invoiceStatus,
            'activity' => array_values($activity),
            'totals' => $totals,
        ];
    }
}
