<?php

declare(strict_types=1);

namespace Tests;

use PDO;

/** Database SQLite in-memory dengan skema ringkas yang cukup untuk menguji service (tanpa MariaDB). */
final class TestDatabase
{
    public static function create(): PDO
    {
        date_default_timezone_set('UTC');
        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->sqliteCreateFunction('NOW', static fn (): string => date('Y-m-d H:i:s'), 0);
        $now = "DEFAULT (datetime('now'))";
        $pdo->exec("CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT UNIQUE, full_name TEXT, email TEXT UNIQUE, google_sub TEXT UNIQUE, phone TEXT,
            password_hash TEXT, password_set INT DEFAULT 1, role TEXT DEFAULT 'customer', tenant_id INT, created_ip TEXT, admin_note TEXT, created_at TEXT $now)");
        $pdo->exec("CREATE TABLE api_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, token_hash TEXT, expires_at TEXT, impersonated_by INT)");
        $pdo->exec("CREATE TABLE tenants (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, slug TEXT UNIQUE, owner_id INT, plan TEXT, php_version TEXT DEFAULT '8.3', disk_mb INT,
            max_domains INT, max_databases INT, max_ftp INT, addon_databases INT DEFAULT 0, addon_domains INT DEFAULT 0, addon_disk_gb INT DEFAULT 0, status TEXT, internal INT DEFAULT 0, expires_at TEXT, created_at TEXT $now)");
        $pdo->exec("CREATE TABLE domains (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INT, name TEXT UNIQUE, document_root TEXT, ssl_enabled INT DEFAULT 0, created_at TEXT $now)");
        $pdo->exec('CREATE TABLE tenant_databases (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INT, db_name TEXT UNIQUE, db_user TEXT UNIQUE, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
        $pdo->exec('CREATE TABLE ftp_accounts (id INTEGER PRIMARY KEY, tenant_id INT)');
        $pdo->exec("CREATE TABLE dns_records (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INT, domain_id INT, cf_record_id TEXT, type TEXT, name TEXT,
            content TEXT, ttl INT, proxied INT, priority INT, source TEXT, created_at TEXT $now)");
        $pdo->exec("CREATE TABLE provisioning_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, tenant_id INT, action TEXT, target TEXT,
            status TEXT, message TEXT, created_at TEXT $now, updated_at TEXT)");
        $pdo->exec("CREATE TABLE orders (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, name TEXT, email TEXT, phone TEXT, plan TEXT, period_months INT DEFAULT 1,
            slug TEXT, note TEXT, status TEXT DEFAULT 'pending', tenant_id INT, handled_by INT, ip TEXT, created_at TEXT $now, handled_at TEXT)");
        $pdo->exec("CREATE TABLE invoices (id INTEGER PRIMARY KEY AUTOINCREMENT, number TEXT UNIQUE, user_id INT, order_id INT, tenant_id INT, kind TEXT,
            description TEXT, plan TEXT, period_months INT, addon_kind TEXT, addon_qty INT, amount INT, status TEXT DEFAULT 'unpaid', due_date TEXT, payer_name TEXT, payment_method TEXT,
            payment_note TEXT, proof_file TEXT, admin_note TEXT, paid_at TEXT, handled_by INT, created_at TEXT $now)");
        $pdo->exec("CREATE TABLE password_resets (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, ip TEXT, status TEXT DEFAULT 'pending', created_at TEXT $now, handled_at TEXT)");
        $pdo->exec("CREATE TABLE chat_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, customer_id INT, sender_id INT, sender_role TEXT, body TEXT, read_at TEXT, notified_at TEXT, hidden_customer INT DEFAULT 0, created_at TEXT $now)");
        $pdo->exec("CREATE TABLE password_reset_codes (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INT, code_hash TEXT, attempts INT DEFAULT 0, expires_at TEXT, used_at TEXT, created_at TEXT $now)");
        $pdo->exec("CREATE TABLE chat_templates (event TEXT PRIMARY KEY, enabled INT DEFAULT 1, body TEXT, updated_at TEXT $now)");
        $pdo->exec("CREATE TABLE oauth_flows (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT, token_hash TEXT, verifier TEXT, nonce TEXT, mode TEXT, user_id INT,
            expires_at TEXT, created_at TEXT $now, UNIQUE (kind, token_hash))");
        $pdo->exec("CREATE TABLE login_attempts (id INTEGER PRIMARY KEY AUTOINCREMENT, ip TEXT, created_at TEXT $now)");
        $pdo->exec("INSERT INTO users (id, username, full_name, email, phone, password_hash, role) VALUES (1, 'admin', 'Admin', 'admin@example.com', '081200000000', 'x', 'admin')");
        $pdo->exec("INSERT INTO users (id, username, full_name, email, phone, password_hash, role) VALUES (2, 'budi', 'Budi Santoso', 'budi@example.com', '081234567890', 'x', 'customer')");
        $pdo->exec("INSERT INTO users (id, username, full_name, email, phone, password_hash, role) VALUES (3, 'sari', 'Sari Lestari', 'sari@example.com', '081298765432', 'x', 'customer')");
        return $pdo;
    }

    /** Gambar PNG 1x1 minimal (lolos pengecekan tipe file). */
    public static function pngFile(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'proof');
        file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
        return $path;
    }
}
