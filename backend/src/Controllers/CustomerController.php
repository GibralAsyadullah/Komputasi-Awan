<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Database;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Services\AccountService;
use App\Support\ProvisioningLogger;

/** Daftar pelanggan dan reset password login (khusus admin). */
final class CustomerController
{
    /** GET /customers */
    public function index(Request $request): Response
    {
        return Response::json(['data' => (new AccountService(Database::connection()))->customers()]);
    }

    /** GET /password-resets — permintaan lupa password yang menunggu admin. */
    public function resets(Request $request): Response
    {
        return Response::json(['data' => (new AccountService(Database::connection()))->pendingResets()]);
    }

    /** PATCH /customers/{id}  {admin_note} — catatan internal (tidak terlihat pelanggan). */
    public function update(Request $request): Response
    {
        $note = $request->input('admin_note');
        if ($note !== null && (!is_string($note) || mb_strlen($note) > 500)) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Catatan maksimal 500 karakter', ['field' => 'admin_note']);
        }
        (new AccountService(Database::connection()))->setAdminNote($request->intParam('id'), $note);
        return Response::json(['data' => ['saved' => true]]);
    }

    /** POST /customers/{id}/reset-password — password acak tampil sekali; semua sesi login pelanggan dicabut. */
    public function resetPassword(Request $request): Response
    {
        $pdo = Database::connection();
        $result = (new AccountService($pdo))->adminReset($request->intParam('id'));
        $logger = new ProvisioningLogger($pdo);
        $logId = $logger->start((int) $request->user['id'], null, 'customer.reset_password', $result['username']);
        $logger->success($logId, 'password login CatPanel direset admin');
        return Response::json(['data' => $result]);
    }

    /** POST /customers/{id}/impersonate — admin masuk sebagai pelanggan (token 2 jam, dicatat di log). */
    public function impersonate(Request $request): Response
    {
        $pdo = Database::connection();
        $result = (new AccountService($pdo))->impersonate((int) $request->user['id'], $request->intParam('id'));
        $logger = new ProvisioningLogger($pdo);
        $logId = $logger->start((int) $request->user['id'], null, 'customer.impersonate', (string) $result['user']['username']);
        $logger->success($logId, 'admin masuk sebagai pelanggan (token ' . AccountService::IMPERSONATE_MINUTES . ' menit)');
        return Response::json($result);
    }

    /** DELETE /customers/{id} — hapus pelanggan yang sudah tidak punya akun hosting (beserta tagihan & bukti bayarnya). */
    public function destroy(Request $request): Response
    {
        $pdo = Database::connection();
        $accounts = new AccountService($pdo);
        $user = $accounts->assertDeletableCustomer($request->intParam('id'));
        $logger = new ProvisioningLogger($pdo);
        $logId = $logger->start((int) $request->user['id'], null, 'customer.delete', (string) $user['username']);
        try {
            BillingController::makeService()->purgeCustomer((int) $user['id']);
            $accounts->deleteCustomer((int) $user['id']);
        } catch (\Throwable $e) {
            $logger->fail($logId, $e->getMessage());
            throw $e;
        }
        $logger->success($logId, 'pelanggan, tagihan, dan bukti pembayarannya dihapus');
        return Response::noContent();
    }
}
