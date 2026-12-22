<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Database;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Services\AccountService;
use App\Services\ChatAuto;
use App\Services\PasswordResetService;
use App\Support\ProvisioningLogger;
use App\Support\Validator;

final class AuthController
{
    /** POST /auth/login  { "username": "...", "password": "..." } — username atau email. */
    public function login(Request $request): Response
    {
        $identifier = Validator::string($request->input('username'), 'username', 1, 190);
        $password = Validator::string($request->input('password'), 'password', 1, 200);

        $pdo = Database::connection();
        $user = (new AccountService($pdo))->authenticate($identifier, $password, $request->clientIp());

        $issued = (new AccountService($pdo))->issueToken((int) $user['id']);

        return Response::json(['token' => $issued['token'], 'expires_at' => $issued['expires_at'], 'user' => $user]);
    }

    /** POST /auth/register (publik)  {username, full_name, email, phone, password} */
    public function register(Request $request): Response
    {
        $data = [
            'username' => Validator::slug($request->input('username'), 'username'),
            'full_name' => Validator::string($request->input('full_name'), 'full_name', 3, 100),
            'email' => AccountService::validateEmail($request->input('email')),
            'phone' => AccountService::validatePhone($request->input('phone')),
            'password' => AccountService::validatePassword($request->input('password')),
        ];
        $pdo = Database::connection();
        $user = (new AccountService($pdo))->register($data, $request->clientIp());
        (new ChatAuto($pdo))->trigger('register', (int) $user['id']);
        return Response::json(['data' => $user], 201);
    }

    /** POST /auth/logout */
    public function logout(Request $request): Response
    {
        Database::connection()->prepare('DELETE FROM api_tokens WHERE token_hash = ?')
            ->execute([hash('sha256', (string) $request->bearerToken())]);
        return Response::noContent();
    }

    /** GET /auth/me */
    /**
     * POST /auth/forgot {username} — publik. Kode 6 digit dikirim ke WhatsApp terdaftar (bila aktif),
     * kalau tidak permintaan masuk antrean admin. Respons selalu sama.
     */
    public function forgot(Request $request): Response
    {
        $identifier = Validator::string($request->input('username'), 'username', 1, 190);
        $pdo = Database::connection();
        (new PasswordResetService($pdo, new ProvisioningLogger($pdo)))->request($identifier, $request->clientIp());
        return Response::json(['message' => 'Permintaan diterima. Jika akun ditemukan, kode 6 digit dikirim ke WhatsApp yang terdaftar (atau admin akan menghubungi Anda bila WhatsApp tidak tersedia).'], 202);
    }

    /** POST /auth/reset {username, code, new_password} — publik. Kode benar → password baru, semua sesi lama dicabut. */
    public function reset(Request $request): Response
    {
        $pdo = Database::connection();
        (new PasswordResetService($pdo, new ProvisioningLogger($pdo)))->confirm(
            Validator::string($request->input('username'), 'username', 1, 190),
            Validator::string($request->input('code'), 'code', 1, 20),
            AccountService::validatePassword($request->input('new_password'), 'new_password'),
        );
        return Response::json(['message' => 'Password berhasil diganti. Silakan masuk dengan password baru.']);
    }

    public function me(Request $request): Response
    {
        return Response::json(['user' => $request->user]);
    }

    /** PATCH /auth/me  {full_name, email, phone} */
    public function updateProfile(Request $request): Response
    {
        self::refuseWhenImpersonating($request);
        $user = (new AccountService(Database::connection()))->updateProfile(
            (int) $request->user['id'],
            Validator::string($request->input('full_name'), 'full_name', 3, 100),
            AccountService::validateEmail($request->input('email')),
            AccountService::validatePhone($request->input('phone')),
        );
        return Response::json(['user' => $user]);
    }

    /** POST /auth/password  {current_password, new_password} */
    public function changePassword(Request $request): Response
    {
        self::refuseWhenImpersonating($request);
        (new AccountService(Database::connection()))->changePassword(
            (int) $request->user['id'],
            Validator::string($request->input('current_password'), 'current_password', 1, 200),
            AccountService::validatePassword($request->input('new_password'), 'new_password'),
            hash('sha256', (string) $request->bearerToken()),
        );
        return Response::noContent();
    }

    /** Admin yang sedang "masuk sebagai" pelanggan tidak boleh mengubah profil / password pelanggan itu. */
    private static function refuseWhenImpersonating(Request $request): void
    {
        if (($request->user['impersonated_by'] ?? null) !== null) {
            throw new HttpException(403, 'IMPERSONATING', 'Tidak diizinkan saat masuk sebagai pelanggan. Kembali ke akun admin dulu.');
        }
    }
}
