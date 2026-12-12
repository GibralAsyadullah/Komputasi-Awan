<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Database;
use App\Http\Request;
use App\Http\Response;
use App\Provisioners\ProvisionerFactory;
use App\Services\ServiceControlService;
use App\Support\ProvisioningLogger;

/** Service Stack di hosting-server: lshttpd, mariadb, pure-ftpd, catpanel-terminal. */
final class ServiceController
{
    private function service(): ServiceControlService
    {
        return new ServiceControlService(ProvisionerFactory::services(), new ProvisioningLogger(Database::connection()));
    }

    /** GET /services */
    public function index(Request $request): Response
    {
        return Response::json(['data' => $this->service()->status()]);
    }

    /** POST /services/{name}/restart (admin) */
    public function restart(Request $request): Response
    {
        $service = $this->service();
        $message = $service->restart((int) $request->user['id'], $request->param('name'));
        return Response::json(['message' => $message, 'data' => $service->status()]);
    }
}
