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

/** Akun hosting (tenant): user Linux di grup hostingusers + paket hosting. */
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

    /** POST /tenants (admin)  {name, slug, plan} — password Linux dikembalikan sekali. */
    public function store(Request $request): Response
    {
        $data = [
            'name' => Validator::string($request->input('name'), 'name', 3, 100),
            'slug' => Validator::slug($request->input('slug')),
            'plan' => (string) $request->input('plan', 'starter'),
        ];
        return Response::json(['data' => $this->tenants->create((int) $request->user['id'], $data)], 201);
    }

    /** PATCH /tenants/{id} (admin)  {plan} */
    public function update(Request $request): Response
    {
        $tenant = $this->tenants->changePlan((int) $request->user['id'], $request->intParam('id'), (string) $request->input('plan', ''));
        return Response::json(['data' => $tenant]);
    }

    /** POST /tenants/{id}/reset-password — password Linux baru untuk Web Terminal. */
    public function resetPassword(Request $request): Response
    {
        return Response::json(['data' => $this->tenants->resetPassword((int) $request->user['id'], $request->intParam('id'))]);
    }

    /** GET /tenants/{id}/usage — disk, proses, dan pemakaian kuota paket. */
    public function usage(Request $request): Response
    {
        return Response::json(['data' => $this->tenants->usage($request->intParam('id'))]);
    }

    /** DELETE /tenants/{id} (admin) */
    public function destroy(Request $request): Response
    {
        $this->tenants->delete((int) $request->user['id'], $request->intParam('id'));
        return Response::noContent();
    }
}
