<?php
// Halaman uji tahap 1: membuktikan PHP native + MariaDB jalan di container tenant.
declare(strict_types=1);

$tenant = getenv('TENANT_NAME') ?: 'tenant';
$h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

try {
    $pdo = new PDO(
        sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', getenv('DB_HOST'), getenv('DB_NAME')),
        (string) getenv('DB_USER'),
        (string) getenv('DB_PASS'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $pdo->exec('CREATE TABLE IF NOT EXISTS kunjungan (id INT AUTO_INCREMENT PRIMARY KEY, waktu DATETIME NOT NULL)');
    $pdo->exec('INSERT INTO kunjungan (waktu) VALUES (NOW())');
    $jumlah = (int) $pdo->query('SELECT COUNT(*) FROM kunjungan')->fetchColumn();
    $db = "Terhubung ke database " . getenv('DB_NAME') . " — kunjungan ke-$jumlah";
} catch (PDOException $e) {
    $db = 'Gagal terhubung ke database: ' . $e->getMessage();
}

// Uji isolasi: script tenant tidak boleh keluar dari folder website-nya.
$bisaBacaPasswd = @is_readable('/etc/passwd') ? 'BISA (bahaya!)' : 'tidak bisa (aman)';
$bisaExec = function_exists('shell_exec') && is_callable('shell_exec') ? 'aktif (bahaya!)' : 'dinonaktifkan (aman)';
?>
<!doctype html>
<html lang="id">
<head><meta charset="utf-8"><title><?= $h($tenant) ?></title></head>
<body style="font-family: system-ui, sans-serif; max-width: 640px; margin: 40px auto; line-height: 1.6">
  <h1>Halo dari <?= $h($tenant) ?></h1>
  <ul>
    <li>PHP versi: <?= $h(PHP_VERSION) ?></li>
    <li><?= $h($db) ?></li>
    <li>Baca file di luar folder website (<code>/etc/passwd</code>): <?= $h($bisaBacaPasswd) ?></li>
    <li>Fungsi <code>shell_exec</code>: <?= $h($bisaExec) ?></li>
  </ul>
</body>
</html>
