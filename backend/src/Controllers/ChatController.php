<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Database;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Services\ChatAuto;
use App\Services\ChatNotifier;
use App\Services\ChatService;
use App\Support\ProvisioningLogger;
use App\Support\Validator;

/** Chat dukungan pelanggan ↔ admin. */
final class ChatController
{
    /** GET /chat/unread — jumlah pesan belum dibaca (untuk lencana menu). */
    public function unread(Request $request): Response
    {
        $role = (string) $request->user['role'];
        return Response::json(['data' => ['count' => (new ChatService(Database::connection()))->unread((int) $request->user['id'], $role)]]);
    }

    /** GET /chat/templates (admin) — template pesan otomatis beserta peristiwa dan placeholder. */
    public function templates(Request $request): Response
    {
        return Response::json(['data' => (new ChatAuto(Database::connection()))->templates()]);
    }

    /** PUT /chat/templates/{event} (admin)  {enabled, body} */
    public function saveTemplate(Request $request): Response
    {
        $body = $request->input('body');
        if (!is_string($body)) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Isi template tidak boleh kosong', ['field' => 'body']);
        }
        $auto = new ChatAuto(Database::connection());
        $auto->save($request->param('event'), Validator::bool($request->input('enabled'), true), $body);
        return Response::json(['data' => ['saved' => true]]);
    }

    /** DELETE /chat/templates/{event} (admin) — kembalikan ke template bawaan. */
    public function resetTemplate(Request $request): Response
    {
        (new ChatAuto(Database::connection()))->reset($request->param('event'));
        return Response::noContent();
    }

    /** GET /chat/conversations (admin) */
    public function conversations(Request $request): Response
    {
        return Response::json(['data' => (new ChatService(Database::connection()))->conversations()]);
    }

    /** GET /chat/messages?customer_id=&after=&read=1 */
    public function messages(Request $request): Response
    {
        $role = (string) $request->user['role'];
        $customerId = $this->customerId($request, $request->query['customer_id'] ?? null);
        $chat = new ChatService(Database::connection());
        $data = $chat->messages($customerId, $role, (int) ($request->query['after'] ?? 0));
        // Melihat percakapan = membaca. Dilewati bila admin sedang "masuk sebagai" (bukan pelanggan sebenarnya).
        if (($request->query['read'] ?? '') === '1' && ($request->user['impersonated_by'] ?? null) === null) {
            $chat->markRead($customerId, $role);
        }
        if ($role === 'admin') {
            $data['customer'] = $chat->customer($customerId);
        }
        return Response::json(['data' => $data]);
    }

    /** POST /chat/messages  {body, customer_id? (admin)} */
    public function send(Request $request): Response
    {
        if (($request->user['impersonated_by'] ?? null) !== null) {
            throw new HttpException(403, 'IMPERSONATING', 'Tidak diizinkan saat masuk sebagai pelanggan. Kembali ke akun admin dulu.');
        }
        $customerId = $this->customerId($request, $request->input('customer_id'));
        $body = $request->input('body');
        if (!is_string($body)) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Pesan tidak boleh kosong', ['field' => 'body']);
        }
        $pdo = Database::connection();
        $message = (new ChatService($pdo))->send($customerId, $request->user, $body);
        // Notifikasi WhatsApp dikirim setelah respons terkirim, jadi tidak memperlambat chat dan tidak bisa menggagalkannya.
        $role = (string) $request->user['role'] === 'admin' ? 'admin' : 'customer';
        $senderId = (int) $request->user['id'];
        Response::afterSend(static function () use ($pdo, $customerId, $role, $senderId, $message): void {
            (new ChatNotifier($pdo, new ProvisioningLogger($pdo)))->afterMessage($customerId, $role, $senderId, $message);
        });
        return Response::json(['data' => $message], 201);
    }

    /** Pelanggan: percakapannya sendiri. Admin: wajib menyebut customer_id. */
    private function customerId(Request $request, mixed $given): int
    {
        if ($request->user['role'] !== 'admin') {
            return (int) $request->user['id'];
        }
        if (!is_numeric($given) || (int) $given < 1) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'customer_id wajib diisi', ['field' => 'customer_id']);
        }
        return (int) $given;
    }
}
