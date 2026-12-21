<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Database;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Services\GoogleLoginService;
use App\Support\GoogleOAuth;
use App\Support\Validator;

/** Masuk / daftar / hubungkan akun dengan Google (OAuth 2.0 authorization code + PKCE). */
final class GoogleAuthController
{
    /** GET /auth/providers (publik) — tombol Google hanya tampil bila sudah dikonfigurasi. */
    public function providers(Request $request): Response
    {
        return Response::json(['google' => GoogleOAuth::isEnabled()]);
    }

    /** GET /auth/google/start (publik) — arahkan ke halaman masuk Google. */
    public function start(Request $request): Response
    {
        if (!GoogleOAuth::isEnabled()) {
            return Response::redirect(GoogleOAuth::panelBase() . '#google_error=GOOGLE_DISABLED');
        }
        return Response::redirect((new GoogleLoginService(Database::connection()))->start('login', null));
    }

    /** GET /auth/google/callback (publik) — Google mengembalikan pengguna ke sini. */
    public function callback(Request $request): Response
    {
        $base = GoogleOAuth::panelBase();
        try {
            if (!GoogleOAuth::isEnabled()) {
                throw new HttpException(409, 'GOOGLE_DISABLED', 'Masuk dengan Google belum diaktifkan');
            }
            if (isset($request->query['error'])) {
                throw new HttpException(400, 'GOOGLE_DENIED', 'Izin Google ditolak');
            }
            $state = $request->query['state'] ?? null;
            $code = $request->query['code'] ?? null;
            if (!is_string($state) || !is_string($code) || $state === '' || $code === '') {
                throw new HttpException(400, 'GOOGLE_STATE', 'Permintaan tidak lengkap');
            }
            $result = (new GoogleLoginService(Database::connection()))->finish($state, $code, $request->clientIp());
            return Response::redirect($result['mode'] === 'link' ? $base . '#profile?google=linked' : $base . '#google=' . $result['code']);
        } catch (HttpException $e) {
            return Response::redirect($base . '#google_error=' . rawurlencode($e->errorCode));
        } catch (\Throwable $e) {
            error_log('Google login: ' . $e->getMessage());
            return Response::redirect($base . '#google_error=GOOGLE_FAILED');
        }
    }

    /** POST /auth/google/exchange (publik) {code} — tukar kode sekali pakai dengan token login. */
    public function exchange(Request $request): Response
    {
        $code = Validator::string($request->input('code'), 'code', 20, 200);
        return Response::json((new GoogleLoginService(Database::connection()))->exchange($code));
    }

    /** POST /auth/google/link (login) — mulai menghubungkan akun ini dengan Google; mengembalikan alamat tujuan. */
    public function link(Request $request): Response
    {
        if (($request->user['impersonated_by'] ?? null) !== null) {
            throw new HttpException(403, 'IMPERSONATING', 'Tidak diizinkan saat masuk sebagai pelanggan. Kembali ke akun admin dulu.');
        }
        if ($request->user['role'] !== 'customer') {
            throw new HttpException(403, 'GOOGLE_NOT_ALLOWED', 'Hanya akun pelanggan yang bisa dihubungkan dengan Google');
        }
        if (!GoogleOAuth::isEnabled()) {
            throw new HttpException(409, 'GOOGLE_DISABLED', 'Masuk dengan Google belum diaktifkan oleh admin');
        }
        $url = (new GoogleLoginService(Database::connection()))->start('link', (int) $request->user['id']);
        return Response::json(['data' => ['url' => $url]]);
    }
}
