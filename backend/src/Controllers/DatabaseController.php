<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Database;
use App\Http\Request;
use App\Http\Response;
use App\Provisioners\ProvisionerFactory;
use App\Services\DatabaseService;
use App\Services\TenantService;
use App\Support\ProvisioningLogger;

final class DatabaseController
{
    private function service(): DatabaseService
    {
        $pdo = Database::connection();
        return new DatabaseService($pdo, ProvisionerFactory::databases(), new ProvisioningLogger($pdo));
    }

    /** GET /tenants/{id}/databases */
    public function index(Request $request): Response
    {
        return Response::json(['data' => $this->service()->all($request->intParam('id'))]);
    }

    /** POST /tenants/{id}/databases  {name} */
    public function store(Request $request): Response
    {
        $tenant = TenantService::findById(Database::connection(), $request->intParam('id'));
        $data = $this->service()->create((int) $request->user['id'], $tenant, (string) $request->input('name', ''), self::password($request));
        return Response::json(['data' => $data], 201);
    }

    /** POST /tenants/{id}/databases/{item}/reset-password */
    public function resetPassword(Request $request): Response
    {
        $tenant = TenantService::findById(Database::connection(), $request->intParam('id'));
        $data = $this->service()->resetPassword((int) $request->user['id'], $tenant, $request->intParam('item'), self::password($request));
        return Response::json(['data' => $data]);
    }

    /** DELETE /tenants/{id}/databases/{item} */
    public function destroy(Request $request): Response
    {
        $tenant = TenantService::findById(Database::connection(), $request->intParam('id'));
        $this->service()->delete((int) $request->user['id'], $tenant, $request->intParam('item'));
        return Response::noContent();
    }

    /** Password pilihan pelanggan (opsional); string kosong dianggap tidak diisi. */
    private static function password(Request $request): ?string
    {
        $value = $request->input('password');
        return is_string($value) && $value !== '' ? $value : null;
    }
}
