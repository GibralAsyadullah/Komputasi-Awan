<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Database;
use App\Http\Request;
use App\Http\Response;
use App\Provisioners\ProvisionerFactory;
use App\Services\DnsService;
use App\Services\TenantService;
use App\Support\ProvisioningLogger;

final class DnsController
{
    private function service(): DnsService
    {
        $pdo = Database::connection();
        return new DnsService($pdo, ProvisionerFactory::dns(), new ProvisioningLogger($pdo));
    }

    /** GET /tenants/{id}/dns-records */
    public function index(Request $request): Response
    {
        $dns = ProvisionerFactory::dns();
        return Response::json([
            'data' => $this->service()->all($request->intParam('id')),
            'meta' => [
                'configured' => $dns->isConfigured(),
                'zone' => $dns->zoneName(),
                'tunnel_target' => $dns->tunnelTarget(),
                'mode' => ProvisionerFactory::mode(),
            ],
        ]);
    }

    /** POST /tenants/{id}/dns-records  {type, name, content, ttl?, proxied?, priority?} */
    public function store(Request $request): Response
    {
        $tenant = TenantService::findById(Database::connection(), $request->intParam('id'));
        $data = $this->service()->createManual((int) $request->user['id'], $tenant, $request->json());
        return Response::json(['data' => $data], 201);
    }

    /** DELETE /tenants/{id}/dns-records/{item} */
    public function destroy(Request $request): Response
    {
        $tenant = TenantService::findById(Database::connection(), $request->intParam('id'));
        $this->service()->delete((int) $request->user['id'], $tenant, $request->intParam('item'));
        return Response::noContent();
    }
}
