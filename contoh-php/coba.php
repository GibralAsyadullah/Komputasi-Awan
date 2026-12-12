<?php

declare(strict_types=1);

/*
 * Contoh PHP sederhana untuk uji coba akun hosting (mis. user1).
 * - Menampilkan info server & user Linux yang menjalankan PHP (SuEXEC).
 * - Buku tamu: data disimpan di /home/<akun>/data/bukutamu.json (DI LUAR public_html),
 *   membuktikan PHP berjalan sebagai pemilik akun dan bisa menulis di foldernya sendiri.
 * Pasang: install -o user1 -g nogroup -m 640 contoh-php/coba.php /home/user1/public_html/coba.php
 */

date_default_timezone_set('Asia/Jakarta');

$home = dirname(__DIR__);                 // /home/<akun>
$dataDir = $home . '/data';
$file = $dataDir . '/bukutamu.json';
$owner = function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? '?') : get_current_user();

$entries = [];
if (is_file($file)) {
    $entries = json_decode((string) file_get_contents($file), true) ?: [];
}

$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $nama = trim((string) ($_POST['nama'] ?? ''));
    $pesan = trim((string) ($_POST['pesan'] ?? ''));
    if ($nama === '' || $pesan === '' || mb_strlen($nama) > 40 || mb_strlen($pesan) > 200) {
        $error = 'Nama (maks 40) dan pesan (maks 200 karakter) wajib diisi.';
    } else {
        if (!is_dir($dataDir)) {
            mkdir($dataDir, 0750, true);
        }
        array_unshift($entries, ['nama' => $nama, 'pesan' => $pesan, 'waktu' => date('d-m-Y H:i')]);
        $entries = array_slice($entries, 0, 20);   // simpan 20 pesan terbaru saja
        file_put_contents($file, json_encode($entries, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
        header('Location: ' . strtok($_SERVER['REQUEST_URI'] ?? '/', '?'), true, 303);
        exit;
    }
}

function e(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

?>
<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Coba PHP — <?= e($_SERVER['HTTP_HOST'] ?? 'hosting') ?></title>
  <style>
    body { font-family: system-ui, sans-serif; max-width: 720px; margin: 40px auto; padding: 0 18px; color: #0f172a; line-height: 1.6; }
    .card { border: 1px solid #cbd5e1; border-radius: 12px; padding: 20px 22px; background: #f8fafc; margin-bottom: 18px; }
    h1 { margin-top: 0; }
    code { background: #e2e8f0; padding: 1px 6px; border-radius: 5px; }
    input, textarea { width: 100%; padding: 9px; border: 1px solid #94a3b8; border-radius: 8px; font: inherit; box-sizing: border-box; }
    textarea { min-height: 70px; }
    button { margin-top: 10px; background: #2563eb; color: #fff; border: 0; padding: 10px 18px; border-radius: 8px; font-weight: 600; cursor: pointer; }
    .err { color: #b91c1c; font-weight: 600; }
    .msg { border-top: 1px solid #e2e8f0; padding: 10px 0; }
    .msg small { color: #64748b; }
  </style>
</head>
<body>
  <div class="card">
    <h1>Halo dari PHP 👋</h1>
    <ul>
      <li>Domain: <code><?= e($_SERVER['HTTP_HOST'] ?? '-') ?></code></li>
      <li>Versi PHP: <code><?= e(PHP_VERSION) ?></code></li>
      <li>Dijalankan sebagai user Linux: <code><?= e($owner) ?></code></li>
      <li>Waktu server: <code><?= e(date('d-m-Y H:i:s')) ?> WIB</code></li>
      <li>Data buku tamu: <code><?= e($file) ?></code></li>
    </ul>
  </div>

  <div class="card">
    <h2>Buku Tamu</h2>
    <?php if ($error !== ''): ?><p class="err"><?= e($error) ?></p><?php endif; ?>
    <form method="post">
      <label>Nama<br><input name="nama" maxlength="40" required></label><br><br>
      <label>Pesan<br><textarea name="pesan" maxlength="200" required></textarea></label>
      <button type="submit">Kirim</button>
    </form>
    <?php foreach ($entries as $m): ?>
      <div class="msg"><b><?= e((string) $m['nama']) ?></b> <small><?= e((string) $m['waktu']) ?></small><br><?= e((string) $m['pesan']) ?></div>
    <?php endforeach; ?>
    <?php if ($entries === []): ?><p><small>Belum ada pesan. Jadilah yang pertama!</small></p><?php endif; ?>
  </div>
</body>
</html>
