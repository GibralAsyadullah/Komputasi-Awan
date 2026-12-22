<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Pemeriksa kesehatan server (dijalankan cron tiap 5 menit di container) dan logika peringatannya.
 *
 * Probe berupa fungsi yang mengembalikan [ok, keterangan] sehingga mudah diuji tanpa server sungguhan.
 * Peringatan hanya dikirim saat status BERUBAH (normal → bermasalah, pulih) atau diulang tiap $repeatHours
 * selama masalah belum selesai, agar WhatsApp tidak kebanjiran.
 *
 * Catatan: pemeriksa di dalam server tidak bisa mengabari bila SELURUH PC mati; untuk itu pakai pemantau
 * dari luar (mis. UptimeRobot), lihat docs/panduan-admin.md.
 */
final class HealthCheck
{
    /** @param array<string, callable(): array{0: bool, 1: string}> $probes */
    public function __construct(private readonly array $probes)
    {
    }

    /** @return array<string, array{ok: bool, detail: string}> */
    public function run(): array
    {
        $out = [];
        foreach ($this->probes as $name => $probe) {
            try {
                [$ok, $detail] = $probe();
            } catch (\Throwable $e) {
                [$ok, $detail] = [false, 'pemeriksaan gagal: ' . mb_substr($e->getMessage(), 0, 100)];
            }
            $out[$name] = ['ok' => $ok, 'detail' => $detail];
        }
        return $out;
    }

    /**
     * Bandingkan hasil sekarang dengan keadaan sebelumnya.
     *
     * @param array<string, array{ok: bool, detail: string}> $now
     * @param array<string, array{ok: bool, since: int, alerted: int}> $prev keadaan tersimpan per pemeriksaan
     * @return array{messages: list<string>, state: array<string, array{ok: bool, since: int, alerted: int}>}
     */
    public static function evaluate(array $now, array $prev, int $time, int $repeatHours = 6): array
    {
        $messages = [];
        $state = [];
        foreach ($now as $name => $r) {
            $before = $prev[$name] ?? ['ok' => true, 'since' => $time, 'alerted' => 0];
            if ($r['ok']) {
                if (!$before['ok'] && $before['alerted'] > 0) {
                    $messages[] = "✅ Pulih: $name ({$r['detail']}), sempat bermasalah " . self::duration($time - $before['since']);
                }
                $state[$name] = ['ok' => true, 'since' => $before['ok'] ? $before['since'] : $time, 'alerted' => 0];
                continue;
            }
            $since = $before['ok'] ? $time : $before['since'];
            $alerted = $before['ok'] ? 0 : $before['alerted'];
            if ($alerted === 0 || $time - $alerted >= $repeatHours * 3600) {
                $messages[] = ($alerted === 0 ? '⚠️ Masalah: ' : '⚠️ Masih bermasalah: ') . "$name: {$r['detail']}";
                $alerted = $time;
            }
            $state[$name] = ['ok' => false, 'since' => $since, 'alerted' => $alerted];
        }
        return ['messages' => $messages, 'state' => $state];
    }

    private static function duration(int $seconds): string
    {
        return match (true) {
            $seconds < 90 => 'kurang dari semenit',
            $seconds < 5400 => round($seconds / 60) . ' menit',
            default => round($seconds / 3600, 1) . ' jam',
        };
    }
}
