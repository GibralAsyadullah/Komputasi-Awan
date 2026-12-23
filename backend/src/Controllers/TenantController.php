<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Database;
use App\Http\HttpException;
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
        if ($request->user['role'] === 'admin') {
            return Response::json(['data' => $this->tenants->all()]);
        }
        $legacy = $request->user['tenant_id'] !== null ? (int) $request->user['tenant_id'] : null;
        return Response::json(['data' => $this->tenants->forUser((int) $request->user['id'], $legacy)]);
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
            'owner_id' => $this->ownerId($request->input('owner_id')),
        ];
        return Response::json(['data' => $this->tenants->create((int) $request->user['id'], $data)], 201);
    }

    /** Pemilik opsional: harus akun pelanggan yang ada. */
    private function ownerId(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $id = Validator::intRange($value, 'owner_id', 1, PHP_INT_MAX);
        $stmt = Database::connection()->prepare("SELECT 1 FROM users WHERE id = ? AND role = 'customer'");
        $stmt->execute([$id]);
        if ($stmt->fetchColumn() === false) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Pemilik harus akun pelanggan yang terdaftar', ['field' => 'owner_id']);
        }
        return $id;
    }

    /** PATCH /tenants/{id} (admin)  {plan} */
    public function update(Request $request): Response
    {
        $userId = (int) $request->user['id'];
        $id = $request->intParam('id');
        $tenant = null;
        if ($request->input('plan') !== null) {
            if ($request->user['role'] !== 'admin') {
                throw new HttpException(403, 'FORBIDDEN', 'Ganti paket hanya bisa dilakukan admin');
            }
            $tenant = $this->tenants->changePlan($userId, $id, (string) $request->input('plan', ''));
        }
        if ($request->input('name') !== null) {
            $tenant = $this->tenants->rename($userId, $id, Validator::string($request->input('name'), 'name', 3, 100));
        }
        if ($request->input('internal') !== null) {
            if ($request->user['role'] !== 'admin') {
                throw new HttpException(403, 'FORBIDDEN', 'Menandai akun internal hanya bisa dilakukan admin');
            }
            $tenant = $this->tenants->setInternal($userId, $id, Validator::bool($request->input('internal')));
        }
        if ($request->input('php_version') !== null) {
            $tenant = $this->tenants->setPhpVersion($userId, $id, (string) $request->input('php_version'));
        }
        if ($tenant === null) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Kirim "name", "plan", "internal", atau "php_version" yang ingin diubah');
        }
        return Response::json(['data' => $tenant]);
    }

    /** POST /tenants/{id}/reset-password {password?} — password Linux baru untuk Web Terminal (kosong = acak). */
    public function resetPassword(Request $request): Response
    {
        return Response::json(['data' => $this->tenants->resetPassword((int) $request->user['id'], $request->intParam('id'), is_string($request->input('password')) ? $request->input('password') : null)]);
    }

    /** GET /tenants/{id}/usage — disk, proses, dan pemakaian kuota paket. */
    public function usage(Request $request): Response
    {
        return Response::json(['data' => $this->tenants->usage($request->intParam('id'))]);
    }

    /** POST /tenants/{id}/suspend (admin) — tangguhkan manual. */
    public function suspend(Request $request): Response
    {
        return Response::json(['data' => $this->tenants->suspend((int) $request->user['id'], $request->intParam('id'))]);
    }

    /** POST /tenants/{id}/unsuspend (admin) */
    public function unsuspend(Request $request): Response
    {
        return Response::json(['data' => $this->tenants->unsuspend((int) $request->user['id'], $request->intParam('id'))]);
    }

    /** DELETE /tenants/{id} (admin) */
    public function destroy(Request $request): Response
    {
        $this->tenants->delete((int) $request->user['id'], $request->intParam('id'));
        return Response::noContent();
    }
}
