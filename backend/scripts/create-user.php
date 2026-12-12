<?php

declare(strict_types=1);

/*
 * Membuat user panel.
 * Pemakaian:
 *   php scripts/create-user.php admin admin
 *   php scripts/create-user.php budi customer tenant1     (customer milik tenant1)
 * Password ditanyakan setelah perintah dijalankan (tidak ditulis di argumen).
 */

use App\Support\Validator;

require dirname(__DIR__) . '/src/bootstrap.php';

[$script, $username, $role, $tenantSlug] = $argv + [null, null, null, null];
if ($username === null || !in_array($role, ['admin', 'customer'], true)) {
    fwrite(STDERR, "Pemakaian: php scripts/create-user.php <username> <admin|customer> [slug_tenant]\n");
    exit(1);
}

try {
    Validator::string($username, 'username', 3, 50);
    $pdo = App\Database::connection();

    $tenantId = null;
    if ($role === 'customer') {
        if ($tenantSlug === null) {
            throw new RuntimeException('customer wajib punya slug tenant');
        }
        $stmt = $pdo->prepare('SELECT id FROM tenants WHERE slug = ?');
        $stmt->execute([Validator::slug($tenantSlug)]);
        $tenantId = $stmt->fetchColumn();
        if ($tenantId === false) {
            throw new RuntimeException("tenant '$tenantSlug' belum ada, buat dulu lewat API");
        }
    }

    fwrite(STDOUT, 'Password (min 8 karakter, akan terlihat saat diketik): ');
    $password = trim((string) fgets(STDIN));
    if (strlen($password) < 8) {
        throw new RuntimeException('password minimal 8 karakter');
    }

    $pdo->prepare('INSERT INTO users (username, password_hash, role, tenant_id) VALUES (?, ?, ?, ?)')
        ->execute([$username, password_hash($password, PASSWORD_DEFAULT), $role, $tenantId]);
    echo "User '$username' ($role) berhasil dibuat.\n";
} catch (App\Http\HttpException $e) {
    fwrite(STDERR, 'Gagal: ' . $e->getMessage() . "\n");
    exit(1);
} catch (Throwable $e) {
    fwrite(STDERR, 'Gagal: ' . $e->getMessage() . "\n");
    exit(1);
}
