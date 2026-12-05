<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Database;
use App\Http\Request;
use App\Http\Response;
use App\Provisioners\ProvisionerFactory;
use App\Services\ServiceControlService;
use App\Services\TenantService;
use App\Support\ProvisioningLogger;
use App\Support\Validator;

final class ServiceController
{
    private TenantService $tenants;
    private ServiceControlService $services;

    public function __construct()
    {
        $pdo = Database::connection();
        $logger = new ProvisioningLogger($pdo);
        $this->tenants = new TenantService($pdo, ProvisionerFactory::tenants(), $logger);
        $this->services = new ServiceControlService(ProvisionerFactory::services(), $logger);
    }

    /** GET /tenants/{id}/services */
    public function status(Request $request): Response
    {
        $tenant = $this->tenants->find($request->intParam('id'));
        return Response::json(['data' => $this->services->status($tenant)]);
    }

    /** POST /tenants/{id}/services/{start|stop|restart} */
    public function control(Request $request): Response
    {
        $action = Validator::oneOf($request->param('action'), 'action', ServiceControlService::ACTIONS);
        $tenant = $this->tenants->find($request->intParam('id'));
        $message = $this->services->control((int) $request->user['id'], $tenant, $action);
        return Response::json(['message' => $message, 'data' => $this->services->status($tenant)]);
    }
}
