<?php

declare(strict_types=1);

namespace App\Services;

use App\Config;
use App\Http\HttpException;
use App\Http\Response;
use App\Support\ProvisioningLogger;
use PDO;

/**
 * Pesan chat otomatis dari "Tim CatPanel" saat terjadi peristiwa penting (daftar, pesan, bayar, dst).
 *
 * Isi pesan memakai template yang bisa diedit admin (tabel chat_templates; bila belum diubah dipakai
 * template bawaan di bawah). Placeholder berbentuk {nama}. Pemicu tidak pernah menggagalkan aksi utama:
 * semua galat ditelan dan dicatat ke error_log.
 */
final class ChatAuto
{
    /** Placeholder umum untuk semua peristiwa. */
    private const COMMON = ['nama' => 'Nama depan pelanggan', 'username' => 'Username', 'panel' => 'Alamat panel'];

    /**
     * @var array<string, array{label: string, when: string, vars: array<string, string>, sample: array<string, string>, body: string}>
     */
    public const EVENTS = [
        'register' => [
            'label' => 'Pelanggan baru mendaftar',
            'when' => 'Segera setelah pendaftaran (password atau Google).',
            'vars' => [],
            'sample' => [],
            'body' => "Halo {nama}, selamat datang di Cat-Server Hosting! 🎉\n\nAkun Anda sudah aktif. Langkah berikutnya:\n1. Lengkapi nomor WhatsApp di menu Profil.\n2. Pilih paket di menu Pesan Layanan.\n3. Bayar lewat transfer atau QRIS, lalu unggah bukti pembayaran.\n\nAda pertanyaan? Balas pesan ini kapan saja.",
        ],
        'order_created' => [
            'label' => 'Pesanan dibuat',
            'when' => 'Setelah pelanggan memesan layanan baru (tagihan dibuat).',
            'vars' => ['layanan' => 'Paket dan nama layanan', 'invoice' => 'Nomor tagihan', 'jumlah' => 'Total tagihan', 'tanggal' => 'Jatuh tempo'],
            'sample' => ['layanan' => 'Bisnis UMKM · tokobudi · 3 bulan', 'invoice' => 'INV-202612-0007', 'jumlah' => 'Rp135.000', 'tanggal' => '28 Des 2026'],
            'body' => "Terima kasih {nama}! Pesanan {layanan} sudah dibuat.\n\nTagihan {invoice} sebesar {jumlah}, jatuh tempo {tanggal}.\nBuka menu Tagihan untuk melihat rekening/QRIS, lalu unggah bukti pembayaran. Layanan aktif setelah pembayaran kami verifikasi.",
        ],
        'payment_submitted' => [
            'label' => 'Bukti pembayaran dikirim',
            'when' => 'Saat pelanggan pertama kali mengirim bukti untuk sebuah tagihan.',
            'vars' => ['invoice' => 'Nomor tagihan', 'jumlah' => 'Total tagihan'],
            'sample' => ['invoice' => 'INV-202612-0007', 'jumlah' => 'Rp135.000'],
            'body' => 'Bukti pembayaran untuk tagihan {invoice} ({jumlah}) sudah kami terima, terima kasih {nama}. Kami verifikasi secepatnya, biasanya dalam 1 hari kerja. Kabar berikutnya kami kirim di sini.',
        ],
        'payment_confirmed' => [
            'label' => 'Pembayaran dikonfirmasi',
            'when' => 'Saat admin mengonfirmasi pembayaran (layanan dibuat/diperpanjang/di-upgrade).',
            'vars' => ['invoice' => 'Nomor tagihan', 'layanan' => 'Nama layanan', 'alamat' => 'Alamat website (kosong bila tidak ada)'],
            'sample' => ['invoice' => 'INV-202612-0007', 'layanan' => 'Toko Budi Jaya', 'alamat' => 'Alamat website: https://tokobudi.cat-server.my.id'],
            'body' => "Pembayaran {invoice} sudah kami konfirmasi, terima kasih {nama}! ✅\n\n{layanan} sekarang aktif.\n{alamat}\n\nBuka Layanan Saya lalu klik Kelola untuk mengunggah website.",
        ],
        'payment_rejected' => [
            'label' => 'Bukti pembayaran ditolak',
            'when' => 'Saat admin menolak bukti pembayaran.',
            'vars' => ['invoice' => 'Nomor tagihan', 'catatan' => 'Catatan dari admin'],
            'sample' => ['invoice' => 'INV-202612-0007', 'catatan' => 'Nominal transfer kurang Rp5.000'],
            'body' => "Maaf {nama}, bukti pembayaran {invoice} belum bisa kami verifikasi.\nCatatan: {catatan}\n\nSilakan unggah ulang bukti yang jelas di menu Tagihan, atau balas pesan ini jika ada kendala.",
        ],
        'renewal_invoice' => [
            'label' => 'Tagihan perpanjangan otomatis',
            'when' => 'Saat tagihan perpanjangan dibuat otomatis (menjelang masa aktif berakhir).',
            'vars' => ['layanan' => 'Nama layanan', 'invoice' => 'Nomor tagihan', 'jumlah' => 'Total tagihan', 'tanggal' => 'Tanggal masa aktif berakhir'],
            'sample' => ['layanan' => 'Toko Budi Jaya', 'invoice' => 'INV-202701-0012', 'jumlah' => 'Rp45.000', 'tanggal' => '3 Jan 2027'],
            'body' => 'Halo {nama}, layanan {layanan} akan berakhir pada {tanggal}. Tagihan perpanjangan {invoice} ({jumlah}) sudah dibuat. Bayar sebelum jatuh tempo agar website tetap aktif: buka menu Tagihan.',
        ],
        'service_suspended' => [
            'label' => 'Layanan ditangguhkan',
            'when' => 'Saat layanan ditangguhkan otomatis karena melewati masa tenggang.',
            'vars' => ['layanan' => 'Nama layanan'],
            'sample' => ['layanan' => 'Toko Budi Jaya'],
            'body' => 'Halo {nama}, layanan {layanan} kami tangguhkan karena masa aktif habis dan tagihan belum dibayar. Data Anda tetap aman. Perpanjang lewat menu Tagihan; layanan aktif kembali setelah pembayaran dikonfirmasi.',
        ],
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return list<array<string, mixed>> semua peristiwa beserta template yang berlaku (untuk editor admin) */
    public function templates(): array
    {
        $rows = [];
        foreach ($this->pdo->query('SELECT event, enabled, body FROM chat_templates')->fetchAll() as $r) {
            $rows[$r['event']] = $r;
        }
        $out = [];
        foreach (self::EVENTS as $event => $def) {
            $custom = $rows[$event] ?? null;
            $out[] = [
                'event' => $event,
                'label' => $def['label'],
                'when' => $def['when'],
                'enabled' => $custom === null ? true : (int) $custom['enabled'] === 1,
                'body' => $custom === null ? $def['body'] : (string) $custom['body'],
                'is_default' => $custom === null,
                'default_body' => $def['body'],
                'placeholders' => self::COMMON + $def['vars'],
                'sample' => ['nama' => 'Budi', 'username' => 'budi', 'panel' => 'https://panel.cat-server.my.id/'] + $def['sample'],
            ];
        }
        return $out;
    }

    public function save(string $event, bool $enabled, string $body): void
    {
        self::assertEvent($event);
        $body = ChatService::cleanBody($body);
        $this->pdo->prepare('DELETE FROM chat_templates WHERE event = ?')->execute([$event]);
        $this->pdo->prepare('INSERT INTO chat_templates (event, enabled, body) VALUES (?, ?, ?)')->execute([$event, $enabled ? 1 : 0, $body]);
    }

    /** Kembalikan ke template bawaan. */
    public function reset(string $event): void
    {
        self::assertEvent($event);
        $this->pdo->prepare('DELETE FROM chat_templates WHERE event = ?')->execute([$event]);
    }

    /**
     * Kirim pesan otomatis (bila peristiwa aktif). Tidak pernah melempar galat.
     *
     * @param array<string, string|int> $vars nilai untuk placeholder khusus peristiwa
     */
    public function trigger(string $event, int $customerId, array $vars = []): void
    {
        try {
            $template = null;
            foreach ($this->templates() as $t) {
                if ($t['event'] === $event) {
                    $template = $t;
                }
            }
            if ($template === null || $template['enabled'] !== true) {
                return;
            }
            $user = $this->pdo->prepare("SELECT username, full_name FROM users WHERE id = ? AND role = 'customer'");
            $user->execute([$customerId]);
            $u = $user->fetch();
            if ($u === false) {
                return;
            }
            $first = explode(' ', trim((string) ($u['full_name'] ?: $u['username'])))[0];
            $panel = (string) Config::get('WA_PANEL_URL', '');
            if ($panel === '' && (string) Config::get('ORDER_BASE_DOMAIN', '') !== '') {
                $panel = 'https://panel.' . Config::get('ORDER_BASE_DOMAIN');
            }
            $values = ['nama' => $first, 'username' => (string) $u['username'], 'panel' => $panel === '' ? '' : rtrim($panel, '/') . '/'] + array_map('strval', $vars);

            $text = ChatService::cleanBody(self::render((string) $template['body'], $values));
            $message = (new ChatService($this->pdo))->system($customerId, $text);

            // Kabari lewat WhatsApp bila diaktifkan (WA_NOTIFY_CUSTOMERS); di web dikirim setelah respons, di cron langsung.
            $notify = function () use ($customerId, $message): void {
                (new ChatNotifier($this->pdo, new ProvisioningLogger($this->pdo)))->afterMessage($customerId, 'admin', null, $message);
            };
            PHP_SAPI === 'cli' ? $notify() : Response::afterSend($notify);
        } catch (\Throwable $e) {
            error_log('ChatAuto[' . $event . ']: ' . $e->getMessage());
        }
    }

    public static function idr(int|string $n): string
    {
        return 'Rp' . number_format((int) $n, 0, ',', '.');
    }

    /** 2026-12-28 → 28 Des 2026 */
    public static function day(?string $date): string
    {
        $t = $date === null ? false : strtotime($date);
        if ($t === false) {
            return '-';
        }
        return date('j', $t) . ' ' . ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'][(int) date('n', $t) - 1] . ' ' . date('Y', $t);
    }

    /** Ganti {placeholder} dengan nilainya; placeholder tak dikenal dibiarkan. @param array<string, string> $values */
    public static function render(string $body, array $values): string
    {
        return (string) preg_replace_callback('/\{([a-z_]+)\}/', static function (array $m) use ($values): string {
            return isset($values[$m[1]]) ? (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $values[$m[1]]) : $m[0];
        }, $body);
    }

    private static function assertEvent(string $event): void
    {
        if (!isset(self::EVENTS[$event])) {
            throw new HttpException(404, 'NOT_FOUND', 'Peristiwa tidak dikenal');
        }
    }
}
