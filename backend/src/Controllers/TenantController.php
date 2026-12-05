<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Database;
use App\Http\Request;
use App\Http\Response;
use App\Provisioners\ProvisionerFactory;
use App\Services\TenantService;
use App\Support\ProvisioningLogger;
use App\Support\Validator;

final class TenantController
{
    private TenantService $tenants;

    public function __construct()
    {
        $pdo = Database::connection();
        $this->tenants = new TenantService(
            $pdo,
            ProvisionerFactory::tenants(),
            new ProvisioningLogger($pdo),
            ProvisionerFactory::databases(),
            ProvisionerFactory::dns(),
        );
    }

    /** GET /tenants — admin: semua, customer: miliknya saja. */
    public function index(Request $request): Response
    {
        $only = $request->user['role'] === 'admin' ? null : (int) ($request->user['tenant_id'] ?? 0);
        return Response::json(['data' => $this->tenants->all($only)]);
    }

    /** GET /tenants/{id} */
    public function show(Request $request): Response
    {
        return Response::json(['data' => $this->tenants->find($request->intParam('id'))]);
    }

    /** POST /tenants (admin) */
    public function store(Request $request): Response
    {
        $data = [
            'name' => Validator::string($request->input('name'), 'name', 3, 100),
            'slug' => Validator::slug($request->input('slug')),
            'cpu_percent' => Validator::intRange($request->input('cpu_percent'), 'cpu_percent', 10, 400, 150),
            'mem_mb' => Validator::intRange($request->input('mem_mb'), 'mem_mb', 128, 16384, 2048),
            'disk_mb' => Validator::intRange($request->input('disk_mb'), 'disk_mb', 100, 1048576, 10240),
        ];
        $tenant = $this->tenants->create((int) $request->user['id'], $data);
        return Response::json(['data' => $tenant], 201);
    }

    /** DELETE /tenants/{id} (admin) */
    public function destroy(Request $request): Response
    {
        $this->tenants->delete((int) $request->user['id'], $request->intParam('id'));
        return Response::noContent();
    }
}
