<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Database;
use App\Http\Request;
use App\Http\Response;
use App\Provisioners\ProvisionerFactory;
use App\Services\DnsService;
use App\Services\DomainService;
use App\Services\TenantService;
use App\Support\DomainCheck;
use App\Support\ProvisioningLogger;
use App\Support\Validator;

final class DomainController
{
    private function service(): DomainService
    {
        $pdo = Database::connection();
        $logger = new ProvisioningLogger($pdo);
        return new DomainService($pdo, ProvisionerFactory::domains(), new DnsService($pdo, ProvisionerFactory::dns(), $logger), $logger);
    }

    /** GET /tenants/{id}/domains */
    public function index(Request $request): Response
    {
        return Response::json(['data' => $this->service()->all($request->intParam('id'))]);
    }

    /** POST /tenants/{id}/domains  {domain, document_root?} */
    public function store(Request $request): Response
    {
        $tenant = TenantService::findById(Database::connection(), $request->intParam('id'));
        $domain = Validator::domain($request->input('domain'));
        $root = Validator::relativePath($request->input('document_root'), 'document_root');
        $result = $this->service()->create((int) $request->user['id'], $tenant, $domain, $root);
        return Response::json(['data' => $result['domain'], 'dns' => $result['dns']], 201);
    }

    /** GET /tenants/{id}/domains/{item}/check — periksa DNS domain milik sendiri (hanya membaca DNS publik). */
    public function check(Request $request): Response
    {
        $domain = $this->service()->find($request->intParam('id'), $request->intParam('item'));
        $result = (new DomainCheck(ProvisionerFactory::dns()->zoneName()))->check((string) $domain['name']);
        return Response::json(['data' => $result]);
    }

    /** GET /tenants/{id}/domains/{item}/log?type=error|access&lines=200 — catatan terakhir web server untuk domain ini. */
    public function log(Request $request): Response
    {
        $type = (string) ($request->query['type'] ?? 'error');
        $lines = (int) ($request->query['lines'] ?? 200);
        return Response::json(['data' => $this->service()->siteLog($request->intParam('id'), $request->intParam('item'), $type, $lines)]);
    }

    /** DELETE /tenants/{id}/domains/{item} */
    public function destroy(Request $request): Response
    {
        $tenant = TenantService::findById(Database::connection(), $request->intParam('id'));
        $this->service()->delete((int) $request->user['id'], $tenant, $request->intParam('item'));
        return Response::noContent();
    }
}
