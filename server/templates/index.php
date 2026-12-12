<?php
// Halaman awal akun hosting baru (dibuat panel). Bukti PHP SuEXEC + isolasi.
$h = static fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$user = function_exists('posix_getpwuid') ? posix_getpwuid(posix_geteuid())['name'] : get_current_user();
$spy = @file_get_contents('/etc/passwd') === false ? 'AMAN — akses di luar folder ditolak' : 'BAHAYA — bocor!';
?>
<!doctype html>
<html lang="id">
<head><meta charset="utf-8"><title>Website {{USER}}</title></head>
<body style="font-family: system-ui, sans-serif; max-width: 640px; margin: 48px auto; line-height: 1.6">
  <h1>Website akun <code>{{USER}}</code> sudah aktif</h1>
  <p>Unggah file website ke folder <code>public_html</code> lewat panel (Files) atau FTP.</p>
  <ul>
    <li>Web server: <?= $h($_SERVER['SERVER_SOFTWARE'] ?? 'OpenLiteSpeed') ?></li>
    <li>PHP <?= $h(PHP_VERSION) ?> berjalan sebagai user: <code><?= $h($user) ?></code></li>
    <li>open_basedir: <code><?= $h(ini_get('open_basedir')) ?></code></li>
    <li>Uji isolasi: <?= $h($spy) ?></li>
  </ul>
</body>
</html>
