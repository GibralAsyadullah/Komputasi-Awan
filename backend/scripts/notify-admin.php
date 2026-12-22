<?php

declare(strict_types=1);

/*
 * Kirim satu pesan ke WhatsApp admin (dipakai skrip backup di host lewat `lxc exec`).
 * Pemakaian: php scripts/notify-admin.php "teks pesan"
 * Keluar 0 bila terkirim, 2 bila WhatsApp belum aktif/gagal.
 */

use App\Support\AdminNotifier;

require dirname(__DIR__) . '/src/bootstrap.php';

$text = trim(implode(' ', array_slice($argv, 1)));
if ($text === '') {
    fwrite(STDERR, "pemakaian: php scripts/notify-admin.php \"teks\"\n");
    exit(1);
}
exit((new AdminNotifier())->send(mb_substr($text, 0, 800)) ? 0 : 2);
