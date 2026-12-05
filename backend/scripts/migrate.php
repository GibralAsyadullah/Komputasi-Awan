<?php

declare(strict_types=1);

/*
 * Menjalankan file migrations/*.sql yang belum pernah dijalankan (urut nama file).
 * Pemakaian: php scripts/migrate.php
 */

require dirname(__DIR__) . '/src/bootstrap.php';

$pdo = App\Database::connection();
$pdo->exec(
    'CREATE TABLE IF NOT EXISTS migrations (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        filename VARCHAR(255) NOT NULL UNIQUE,
        applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
);

$applied = $pdo->query('SELECT filename FROM migrations')->fetchAll(PDO::FETCH_COLUMN);
$files = glob(dirname(__DIR__) . '/migrations/*.sql') ?: [];
sort($files);

$count = 0;
foreach ($files as $file) {
    $name = basename($file);
    if (in_array($name, $applied, true)) {
        continue;
    }
    echo "Menjalankan $name ... ";
    // Pisahkan per pernyataan SQL (diakhiri ; di akhir baris).
    $statements = preg_split('/;\s*(\r?\n|$)/', (string) file_get_contents($file)) ?: [];
    foreach ($statements as $sql) {
        $sql = trim(preg_replace('/^\s*--.*$/m', '', $sql) ?? '');
        if ($sql !== '') {
            $pdo->exec($sql);
        }
    }
    $pdo->prepare('INSERT INTO migrations (filename) VALUES (?)')->execute([$name]);
    echo "selesai\n";
    $count++;
}

echo $count === 0 ? "Tidak ada migrasi baru.\n" : "$count migrasi dijalankan.\n";
