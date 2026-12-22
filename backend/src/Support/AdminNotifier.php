<?php

declare(strict_types=1);

namespace App\Support;

use App\Config;

/** Kirim pesan ke WhatsApp admin lewat gateway yang sama dengan notifikasi chat (WA_*). */
final class AdminNotifier
{
    public function __construct(private readonly ?WhatsApp $wa = null)
    {
    }

    /** @return bool true bila terkirim; false bila WhatsApp belum aktif atau gagal (galat tidak dilempar) */
    public function send(string $text): bool
    {
        if (!WhatsApp::isEnabled()) {
            return false;
        }
        try {
            ($this->wa ?? new WhatsApp())->send((string) Config::get('WA_ADMIN_NUMBER', ''), '[CatPanel] ' . $text);
            return true;
        } catch (\Throwable $e) {
            error_log('AdminNotifier: ' . $e->getMessage());
            return false;
        }
    }
}
