<?php

declare(strict_types=1);

namespace App\Support;

use App\Http\HttpException;

/**
 * Paket hosting (sesuai price list di Web Official, slide Pilar 4).
 * Batas paket disalin ke baris tenant saat dibuat, jadi mengubah daftar ini
 * tidak mengubah pelanggan lama.
 */
final class Plans
{
    /** @var array<string, array{label: string, price_month: int, disk_mb: int, max_domains: int, max_databases: int, max_ftp: int}> */
    public const ALL = [
        'starter' => ['label' => 'Starter Mahasiswa', 'price_month' => 20000, 'disk_mb' => 1024, 'max_domains' => 1, 'max_databases' => 2, 'max_ftp' => 1],
        'bisnis' => ['label' => 'Bisnis UMKM', 'price_month' => 45000, 'disk_mb' => 5120, 'max_domains' => 3, 'max_databases' => 5, 'max_ftp' => 3],
        'utama' => ['label' => 'Akun Utama (base domain)', 'price_month' => 0, 'disk_mb' => 20480, 'max_domains' => 10, 'max_databases' => 10, 'max_ftp' => 10],
    ];

    /** @return array{label: string, price_month: int, disk_mb: int, max_domains: int, max_databases: int, max_ftp: int} */
    /**
     * Topping (add-on) berbayar, ditagih per bulan per unit dan mengikuti masa aktif layanan.
     * Nama kolom berasal dari konstanta ini (bukan input pengguna), jadi aman dipakai di SQL.
     *
     * `limit` = kolom batas di tenants (sama dengan kunci di paket); `step` = tambahan batas per 1 unit topping
     * (disk: 1 GB = 1024 MB); `table` = tabel pemakaian untuk mencegah pengurangan di bawah yang terpakai (null = tidak ada).
     *
     * @var array<string, array{label: string, unit: string, price_month: int, max_qty: int, column: string, limit: string, step: int, table: ?string}>
     */
    public const ADDONS = [
        'database' => ['label' => 'Database tambahan', 'unit' => 'database', 'price_month' => 5000, 'max_qty' => 10,
            'column' => 'addon_databases', 'limit' => 'max_databases', 'step' => 1, 'table' => 'tenant_databases'],
        'domain' => ['label' => 'Alamat tambahan', 'unit' => 'alamat', 'price_month' => 5000, 'max_qty' => 10,
            'column' => 'addon_domains', 'limit' => 'max_domains', 'step' => 1, 'table' => 'domains'],
        'disk' => ['label' => 'Disk tambahan', 'unit' => 'GB disk', 'price_month' => 3000, 'max_qty' => 10,
            'column' => 'addon_disk_gb', 'limit' => 'disk_mb', 'step' => 1024, 'table' => null],
    ];

    /** @return array{label: string, unit: string, price_month: int, max_qty: int, column: string, limit: string, step: int, table: ?string} */
    public static function addon(mixed $kind): array
    {
        if (!is_string($kind) || !isset(self::ADDONS[$kind])) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Topping harus salah satu dari: ' . implode(', ', array_keys(self::ADDONS)), ['field' => 'kind']);
        }
        return self::ADDONS[$kind];
    }

    /** Biaya membeli $qty unit topping sekarang: harga/bulan × qty × sisa hari / 30, dibulatkan ke atas ke Rp1.000. */
    public static function addonAmount(string $kind, int $qty, int $daysLeft): int
    {
        if ($qty < 1 || $daysLeft < 1) {
            throw new HttpException(422, 'NOT_ADDABLE', 'Jumlah topping dan sisa masa aktif harus lebih dari nol');
        }
        return (int) (ceil(self::addon($kind)['price_month'] * $qty * $daysLeft / 30 / 1000) * 1000);
    }

    /**
     * Biaya topping yang sedang aktif untuk $months bulan (ikut tagihan perpanjangan; 12 bulan bayar 10 bulan).
     *
     * @param array<string, mixed> $tenant baris tenants (memuat kolom addon_*)
     */
    public static function addonsAmount(array $tenant, int $months): int
    {
        $total = 0;
        foreach (self::ADDONS as $a) {
            $total += (int) ($tenant[$a['column']] ?? 0) * $a['price_month'] * ($months === 12 ? 10 : $months);
        }
        return $total;
    }

    /** Ringkasan topping aktif untuk deskripsi tagihan, mis. " + 2 database tambahan"; kosong bila tidak ada. @param array<string, mixed> $tenant */
    public static function addonsLabel(array $tenant): string
    {
        $parts = [];
        foreach (self::ADDONS as $a) {
            $qty = (int) ($tenant[$a['column']] ?? 0);
            if ($qty > 0) {
                $parts[] = "$qty {$a['unit']} tambahan";
            }
        }
        return $parts === [] ? '' : ' + ' . implode(', ', $parts);
    }

    /** Paket yang boleh dipesan pelanggan lewat Web Official (paket "utama" hanya untuk base domain). */
    public const ORDERABLE = ['starter', 'bisnis'];

    /** Lama berlangganan yang boleh dipilih (bulan). Paket 12 bulan: bayar 10 bulan (gratis 2 bulan). */
    public const PERIODS = [1, 3, 6, 12];

    public static function period(mixed $months): int
    {
        if (is_string($months) && ctype_digit($months)) {
            $months = (int) $months;
        }
        if (!is_int($months) || !in_array($months, self::PERIODS, true)) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Lama berlangganan harus ' . implode(', ', self::PERIODS) . ' bulan', ['field' => 'period_months']);
        }
        return $months;
    }

    /** Paket yang lebih mahal dari $from dan boleh dipilih pelanggan (untuk upgrade). @return list<string> */
    public static function upgradeTargets(string $from): array
    {
        $price = self::get($from)['price_month'];
        return array_values(array_filter(self::ORDERABLE, static fn (string $p): bool => self::ALL[$p]['price_month'] > $price));
    }

    /** Biaya upgrade: selisih harga per bulan × sisa hari / 30, dibulatkan ke atas ke Rp1.000. */
    public static function upgradeAmount(string $from, string $to, int $daysLeft): int
    {
        $diff = self::get($to)['price_month'] - self::get($from)['price_month'];
        if ($diff <= 0 || $daysLeft < 1) {
            throw new HttpException(422, 'NOT_UPGRADABLE', 'Paket tujuan harus lebih tinggi dan masa aktif masih ada');
        }
        return (int) (ceil($diff * $daysLeft / 30 / 1000) * 1000);
    }

    /** Total tagihan (rupiah) untuk paket dan lama berlangganan. */
    public static function amount(string $planKey, int $months): int
    {
        $price = self::get($planKey)['price_month'];
        return $price * ($months === 12 ? 10 : $months);
    }

    public static function get(mixed $plan): array
    {
        if (!is_string($plan) || !isset(self::ALL[$plan])) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Paket harus salah satu dari: ' . implode(', ', array_keys(self::ALL)), ['field' => 'plan']);
        }
        return self::ALL[$plan];
    }

    /** Lempar 409 jika jumlah yang sudah ada mencapai batas paket. */
    public static function assertBelow(int $current, int $max, string $what, string $hint = 'Upgrade paket untuk menambah.'): void
    {
        if ($current >= $max) {
            throw new HttpException(409, 'PLAN_LIMIT', "Batas paket tercapai: maksimal $max $what. $hint");
        }
    }
}
