<?php

declare(strict_types=1);

use App\Controllers\AuthController;
use App\Controllers\BillingController;
use App\Controllers\ChatController;
use App\Controllers\CustomerController;
use App\Controllers\DatabaseController;
use App\Controllers\DnsController;
use App\Controllers\DomainController;
use App\Controllers\FileController;
use App\Controllers\FtpController;
use App\Controllers\GoogleAuthController;
use App\Controllers\HealthController;
use App\Controllers\LogController;
use App\Controllers\NotificationController;
use App\Controllers\PlanController;
use App\Controllers\ReportController;
use App\Controllers\ServerController;
use App\Controllers\ServiceController;
use App\Controllers\TenantController;
use App\Router;

/*
 * Daftar endpoint API v1. Tambahkan endpoint fitur baru di sini.
 * Opsi: 'auth' => false (publik), 'role' => 'admin', 'tenant' => 'id' (cek hak akses tenant).
 * Lihat CLAUDE.md bagian 5.
 */
$r = new Router();
$v1 = '/api/v1';
$t = "$v1/tenants/{id}";
$own = ['tenant' => 'id'];   // admin, atau customer pemilik tenant

$r->add('GET', "$v1/health", [HealthController::class, 'show'], ['auth' => false]);
$r->add('GET', "$v1/server", [ServerController::class, 'show'], ['role' => 'admin']);
$r->add('GET', "$v1/plans", [PlanController::class, 'index'], ['auth' => false]);

// Auth
$r->add('POST', "$v1/auth/login", [AuthController::class, 'login'], ['auth' => false]);
$r->add('POST', "$v1/auth/forgot", [AuthController::class, 'forgot'], ['auth' => false]);
$r->add('POST', "$v1/auth/reset", [AuthController::class, 'reset'], ['auth' => false]);
$r->add('GET', "$v1/auth/providers", [GoogleAuthController::class, 'providers'], ['auth' => false]);
$r->add('GET', "$v1/auth/google/start", [GoogleAuthController::class, 'start'], ['auth' => false]);
$r->add('GET', "$v1/auth/google/callback", [GoogleAuthController::class, 'callback'], ['auth' => false]);
$r->add('POST', "$v1/auth/google/exchange", [GoogleAuthController::class, 'exchange'], ['auth' => false]);
$r->add('POST', "$v1/auth/google/link", [GoogleAuthController::class, 'link']);
$r->add('POST', "$v1/auth/register", [AuthController::class, 'register'], ['auth' => false]);
$r->add('PATCH', "$v1/auth/me", [AuthController::class, 'updateProfile']);
$r->add('POST', "$v1/auth/password", [AuthController::class, 'changePassword']);
$r->add('POST', "$v1/auth/logout", [AuthController::class, 'logout']);
$r->add('GET', "$v1/auth/me", [AuthController::class, 'me']);

// Chat dukungan (pelanggan ↔ admin)
$r->add('GET', "$v1/chat/unread", [ChatController::class, 'unread']);
$r->add('GET', "$v1/chat/conversations", [ChatController::class, 'conversations'], ['role' => 'admin']);
$r->add('GET', "$v1/chat/templates", [ChatController::class, 'templates'], ['role' => 'admin']);
$r->add('PUT', "$v1/chat/templates/{event}", [ChatController::class, 'saveTemplate'], ['role' => 'admin']);
$r->add('DELETE', "$v1/chat/templates/{event}", [ChatController::class, 'resetTemplate'], ['role' => 'admin']);
$r->add('GET', "$v1/chat/messages", [ChatController::class, 'messages']);
$r->add('POST', "$v1/chat/messages", [ChatController::class, 'send']);
$r->add('DELETE', "$v1/chat/messages", [ChatController::class, 'clearMine']);
$r->add('DELETE', "$v1/chat/messages/{id}", [ChatController::class, 'destroyMessage'], ['role' => 'admin']);
$r->add('DELETE', "$v1/chat/conversations/{customer}", [ChatController::class, 'destroyConversation'], ['role' => 'admin']);

// Notifikasi WhatsApp (admin)
$r->add('GET', "$v1/notifications/whatsapp", [NotificationController::class, 'status'], ['role' => 'admin']);
$r->add('POST', "$v1/notifications/whatsapp/test", [NotificationController::class, 'test'], ['role' => 'admin']);

// Tenant
$r->add('GET', "$v1/tenants", [TenantController::class, 'index']);
$r->add('POST', "$v1/tenants", [TenantController::class, 'store'], ['role' => 'admin']);
$r->add('GET', $t, [TenantController::class, 'show'], $own);
$r->add('PATCH', $t, [TenantController::class, 'update'], $own);   // nama: pemilik/admin; paket: admin (dicek di controller)
$r->add('DELETE', $t, [TenantController::class, 'destroy'], ['role' => 'admin']);
$r->add('POST', "$t/reset-password", [TenantController::class, 'resetPassword'], $own);
$r->add('POST', "$t/suspend", [TenantController::class, 'suspend'], ['role' => 'admin']);
$r->add('POST', "$t/unsuspend", [TenantController::class, 'unsuspend'], ['role' => 'admin']);
$r->add('POST', "$t/renew", [BillingController::class, 'renew'], $own);
$r->add('GET', "$t/upgrade-quote", [BillingController::class, 'upgradeQuote'], $own);
$r->add('POST', "$t/upgrade", [BillingController::class, 'upgrade'], $own);
$r->add('GET', "$t/addons", [BillingController::class, 'addons'], $own);
$r->add('POST', "$t/addons", [BillingController::class, 'buyAddon'], $own);
$r->add('PATCH', "$t/addons/{kind}", [BillingController::class, 'reduceAddon'], $own);
$r->add('GET', "$t/usage", [TenantController::class, 'usage'], $own);

// Files
$r->add('GET', "$t/files", [FileController::class, 'index'], $own);
$r->add('GET', "$t/files/download", [FileController::class, 'download'], $own);
$r->add('GET', "$t/files/backup", [FileController::class, 'backup'], $own);
$r->add('POST', "$t/files/upload", [FileController::class, 'upload'], $own);
$r->add('GET', "$t/files/content", [FileController::class, 'content'], $own);
$r->add('PUT', "$t/files/content", [FileController::class, 'saveContent'], $own);
$r->add('POST', "$t/files/extract", [FileController::class, 'extract'], $own);
$r->add('POST', "$t/files/mkdir", [FileController::class, 'mkdir'], $own);
$r->add('POST', "$t/files/rename", [FileController::class, 'rename'], $own);
$r->add('DELETE', "$t/files", [FileController::class, 'destroy'], $own);
$r->add('GET', "$t/trash", [FileController::class, 'trash'], $own);
$r->add('POST', "$t/trash/{item}/restore", [FileController::class, 'restore'], $own);
$r->add('DELETE', "$t/trash/{item}", [FileController::class, 'purge'], $own);
$r->add('DELETE', "$t/trash", [FileController::class, 'emptyTrash'], $own);

// Domain
$r->add('GET', "$t/domains", [DomainController::class, 'index'], $own);
$r->add('POST', "$t/domains", [DomainController::class, 'store'], $own);
$r->add('GET', "$t/domains/{item}/log", [DomainController::class, 'log'], $own);
$r->add('GET', "$t/domains/{item}/check", [DomainController::class, 'check'], $own);
$r->add('DELETE', "$t/domains/{item}", [DomainController::class, 'destroy'], $own);

// Database
$r->add('GET', "$t/databases", [DatabaseController::class, 'index'], $own);
$r->add('POST', "$t/databases", [DatabaseController::class, 'store'], $own);
$r->add('POST', "$t/databases/{item}/reset-password", [DatabaseController::class, 'resetPassword'], $own);
$r->add('DELETE', "$t/databases/{item}", [DatabaseController::class, 'destroy'], $own);

// Service Stack (service di hosting-server; restart khusus admin)
$r->add('GET', "$v1/services", [ServiceController::class, 'index']);
$r->add('POST', "$v1/services/{name}/restart", [ServiceController::class, 'restart'], ['role' => 'admin']);

// FTP
$r->add('GET', "$t/ftp-accounts", [FtpController::class, 'index'], $own);
$r->add('POST', "$t/ftp-accounts", [FtpController::class, 'store'], $own);
$r->add('POST', "$t/ftp-accounts/{item}/reset-password", [FtpController::class, 'resetPassword'], $own);
$r->add('DELETE', "$t/ftp-accounts/{item}", [FtpController::class, 'destroy'], $own);

// DNS
$r->add('GET', "$t/dns-records", [DnsController::class, 'index'], $own);
$r->add('POST', "$t/dns-records", [DnsController::class, 'store'], $own);
$r->add('DELETE', "$t/dns-records/{item}", [DnsController::class, 'destroy'], $own);

// Area Klien: pesanan, tagihan, pembayaran manual
$r->add('GET', "$v1/billing/info", [BillingController::class, 'info']);
$r->add('GET', "$v1/billing/qris", [BillingController::class, 'qris']);
$r->add('POST', "$v1/billing/qris", [BillingController::class, 'saveQris'], ['role' => 'admin']);
$r->add('DELETE', "$v1/billing/qris", [BillingController::class, 'deleteQris'], ['role' => 'admin']);
$r->add('GET', "$v1/reports/revenue", [BillingController::class, 'revenue'], ['role' => 'admin']);
$r->add('GET', "$v1/reports/overview", [ReportController::class, 'overview'], ['role' => 'admin']);
$r->add('GET', "$v1/invoices/export", [BillingController::class, 'export'], ['role' => 'admin']);
$r->add('GET', "$v1/subscriptions", [BillingController::class, 'subscriptions'], ['role' => 'admin']);
$r->add('GET', "$v1/client/summary", [BillingController::class, 'summary'], ['role' => 'customer']);
$r->add('POST', "$v1/orders", [BillingController::class, 'order'], ['role' => 'customer']);
$r->add('GET', "$v1/invoices", [BillingController::class, 'index']);
$r->add('POST', "$v1/invoices/{id}/payment", [BillingController::class, 'pay'], ['role' => 'customer']);
$r->add('POST', "$v1/invoices/{id}/cancel", [BillingController::class, 'cancel'], ['role' => 'customer']);
$r->add('GET', "$v1/invoices/{id}/proof", [BillingController::class, 'proof']);
$r->add('POST', "$v1/invoices/{id}/confirm", [BillingController::class, 'confirm'], ['role' => 'admin']);
$r->add('POST', "$v1/invoices/{id}/reject", [BillingController::class, 'reject'], ['role' => 'admin']);
$r->add('POST', "$v1/invoices/{id}/void", [BillingController::class, 'void'], ['role' => 'admin']);

// Pelanggan (admin)
$r->add('GET', "$v1/customers", [CustomerController::class, 'index'], ['role' => 'admin']);
$r->add('GET', "$v1/password-resets", [CustomerController::class, 'resets'], ['role' => 'admin']);
$r->add('PATCH', "$v1/customers/{id}", [CustomerController::class, 'update'], ['role' => 'admin']);
$r->add('POST', "$v1/customers/{id}/impersonate", [CustomerController::class, 'impersonate'], ['role' => 'admin']);
$r->add('DELETE', "$v1/customers/{id}", [CustomerController::class, 'destroy'], ['role' => 'admin']);
$r->add('POST', "$v1/customers/{id}/reset-password", [CustomerController::class, 'resetPassword'], ['role' => 'admin']);

// Provisioning Logs
$r->add('GET', "$v1/logs", [LogController::class, 'index']);

return $r;
