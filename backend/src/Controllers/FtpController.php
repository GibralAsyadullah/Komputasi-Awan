<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Database;
use App\Http\Request;
use App\Http\Response;
use App\Provisioners\ProvisionerFactory;
use App\Services\FtpService;
use App\Services\TenantService;
use App\Support\ProvisioningLogger;

final class FtpController
{
    private function service(): FtpService
    {
        $pdo = Database::connection();
        return new FtpService($pdo, ProvisionerFactory::ftp(), new ProvisioningLogger($pdo));
    }

    /** GET /tenants/{id}/ftp-accounts */
    public function index(Request $request): Response
    {
        return Response::json(['data' => $this->service()->all($request->intParam('id'))]);
    }

    /** POST /tenants/{id}/ftp-accounts  {username, folder?, password?} */
    public function store(Request $request): Response
    {
        $tenant = TenantService::findById(Database::connection(), $request->intParam('id'));
        $data = $this->service()->create(
            (int) $request->user['id'],
            $tenant,
            $request->input('username'),
            $request->input('folder'),
            $request->input('password'),
        );
        return Response::json(['data' => $data], 201);
    }

    /** POST /tenants/{id}/ftp-accounts/{item}/reset-password  {password?} */
    public function resetPassword(Request $request): Response
    {
        $tenant = TenantService::findById(Database::connection(), $request->intParam('id'));
        $data = $this->service()->resetPassword((int) $request->user['id'], $tenant, $request->intParam('item'), $request->input('password'));
        return Response::json(['data' => $data]);
    }

    /** DELETE /tenants/{id}/ftp-accounts/{item} */
    public function destroy(Request $request): Response
    {
        $tenant = TenantService::findById(Database::connection(), $request->intParam('id'));
        $this->service()->delete((int) $request->user['id'], $tenant, $request->intParam('item'));
        return Response::noContent();
    }
}
