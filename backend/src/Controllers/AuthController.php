<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Config;
use App\Database;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Services\AccountService;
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

        $token = bin2hex(random_bytes(32));
        $minutes = Config::int('TOKEN_EXPIRE_MINUTES', 60);
        $expiresAt = date('Y-m-d H:i:s', time() + $minutes * 60);
        $pdo->prepare('INSERT INTO api_tokens (user_id, token_hash, expires_at) VALUES (?, ?, ?)')
            ->execute([$user['id'], hash('sha256', $token), $expiresAt]);
        $pdo->prepare('DELETE FROM api_tokens WHERE expires_at < NOW()')->execute();

        return Response::json(['token' => $token, 'expires_at' => $expiresAt, 'user' => $user]);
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
        $user = (new AccountService(Database::connection()))->register($data, $request->clientIp());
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
    /** POST /auth/forgot {username} — publik. Admin menerima permintaan lalu menghubungi pelanggan lewat WhatsApp. */
    public function forgot(Request $request): Response
    {
        $identifier = Validator::string($request->input('username'), 'username', 1, 190);
        (new AccountService(Database::connection()))->requestPasswordReset($identifier, $request->clientIp());
        return Response::json(['message' => 'Permintaan diterima. Jika akun ditemukan, admin akan menghubungi Anda lewat WhatsApp untuk mengatur ulang password.'], 202);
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
