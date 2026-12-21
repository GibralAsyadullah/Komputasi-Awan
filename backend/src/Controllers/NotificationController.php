<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Config;
use App\Database;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Support\ProvisioningLogger;
use App\Support\WhatsApp;

/** Pengaturan notifikasi WhatsApp (khusus admin; nilai rahasia tetap hanya di .env). */
final class NotificationController
{
    /** GET /notifications/whatsapp */
    public function status(Request $request): Response
    {
        $admin = WhatsApp::normalize((string) Config::get('WA_ADMIN_NUMBER', ''));
        return Response::json(['data' => [
            'enabled' => WhatsApp::isEnabled(),
            'requested' => Config::bool('WA_NOTIFY'),
            'provider' => WhatsApp::provider(),
            'admin_number' => $admin === null ? null : WhatsApp::mask($admin),
            'notify_customers' => Config::bool('WA_NOTIFY_CUSTOMERS') && WhatsApp::canMessageCustomers(),
            'include_preview' => Config::bool('WA_INCLUDE_PREVIEW', true),
            'cooldown_min' => max(0, Config::int('WA_COOLDOWN_MIN', 10)),
        ]]);
    }

    /** POST /notifications/whatsapp/test — kirim pesan tes ke nomor admin (sinkron, supaya galatnya terlihat). */
    public function test(Request $request): Response
    {
        if (!WhatsApp::isEnabled()) {
            throw new HttpException(409, 'WA_DISABLED', 'Notifikasi WhatsApp belum aktif. Isi WA_NOTIFY, WA_PROVIDER, WA_TOKEN, dan WA_ADMIN_NUMBER di .env (lihat docs/notifikasi-wa.md).');
        }
        $pdo = Database::connection();
        $logger = new ProvisioningLogger($pdo);
        $logId = $logger->start((int) $request->user['id'], null, 'notify.test', WhatsApp::provider());
        try {
            (new WhatsApp())->send((string) Config::get('WA_ADMIN_NUMBER', ''), "✅ Tes notifikasi CatPanel\nBila pesan ini sampai, notifikasi chat ke WhatsApp sudah berfungsi.");
        } catch (\Throwable $e) {
            $logger->fail($logId, $e->getMessage());
            throw new HttpException(502, 'WA_FAILED', $e->getMessage());
        }
        $logger->success($logId, 'pesan tes terkirim');
        return Response::json(['data' => ['sent' => true]]);
    }
}
