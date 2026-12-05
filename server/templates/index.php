<?php
// Halaman awal tenant baru: bukti PHP native jalan + uji isolasi.
declare(strict_types=1);

$h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$user = function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? '?') : get_current_user();
$bacaPasswd = @is_readable('/etc/passwd') ? 'BISA (bahaya!)' : 'tidak bisa (aman)';
$shell = function_exists('shell_exec') ? 'aktif (bahaya!)' : 'dinonaktifkan (aman)';
?>
<!doctype html>
<html lang="id">
<head><meta charset="utf-8"><title>Website {{SLUG}}</title></head>
<body style="font-family: system-ui, sans-serif; max-width: 640px; margin: 40px auto; line-height: 1.6">
  <h1>Website {{SLUG}} sudah aktif</h1>
  <p>Unggah file website Anda ke folder <code>public_html</code> lewat FTP atau menu Files.</p>
  <ul>
    <li>PHP versi: <?= $h(PHP_VERSION) ?></li>
    <li>PHP berjalan sebagai user: <code><?= $h($user) ?></code></li>
    <li>Baca file di luar folder website (<code>/etc/passwd</code>): <?= $h($bacaPasswd) ?></li>
    <li>Fungsi <code>shell_exec</code>: <?= $h($shell) ?></li>
  </ul>
</body>
</html>
