<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Database;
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
