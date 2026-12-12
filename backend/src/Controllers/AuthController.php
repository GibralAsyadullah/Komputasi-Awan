<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Config;
use App\Database;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Support\Validator;

final class AuthController
{
    /** POST /auth/login  { "username": "...", "password": "..." } */
    public function login(Request $request): Response
    {
        $username = Validator::string($request->input('username'), 'username', 1, 50);
        $password = Validator::string($request->input('password'), 'password', 1, 200);

        $pdo = Database::connection();
        $stmt = $pdo->prepare('SELECT id, username, email, role, tenant_id, password_hash FROM users WHERE username = ?');
        $stmt->execute([$username]);
        $user = $stmt->fetch();

        // Pesan sama untuk user tidak ada / password salah supaya username tidak bisa ditebak.
        if ($user === false || !password_verify($password, $user['password_hash'])) {
            throw new HttpException(401, 'INVALID_CREDENTIALS', 'Username atau password salah');
        }

        $token = bin2hex(random_bytes(32));
        $minutes = Config::int('TOKEN_EXPIRE_MINUTES', 60);
        $expiresAt = date('Y-m-d H:i:s', time() + $minutes * 60);
        $pdo->prepare('INSERT INTO api_tokens (user_id, token_hash, expires_at) VALUES (?, ?, ?)')
            ->execute([$user['id'], hash('sha256', $token), $expiresAt]);
        $pdo->prepare('DELETE FROM api_tokens WHERE expires_at < NOW()')->execute();

        unset($user['password_hash']);
        return Response::json(['token' => $token, 'expires_at' => $expiresAt, 'user' => $user]);
    }

    /** POST /auth/logout */
    public function logout(Request $request): Response
    {
        Database::connection()->prepare('DELETE FROM api_tokens WHERE token_hash = ?')
            ->execute([hash('sha256', (string) $request->bearerToken())]);
        return Response::noContent();
    }

    /** GET /auth/me */
    public function me(Request $request): Response
    {
        return Response::json(['user' => $request->user]);
    }
}
