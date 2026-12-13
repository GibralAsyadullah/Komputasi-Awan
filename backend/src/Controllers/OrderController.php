<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Config;
use App\Database;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Provisioners\ProvisionerFactory;
use App\Services\DnsService;
use App\Services\DomainService;
use App\Services\OrderService;
use App\Services\TenantService;
use App\Support\Plans;
use App\Support\ProvisioningLogger;
use App\Support\Validator;

/** Pemesanan hosting: form publik (Web Official) + persetujuan admin. */
final class OrderController
{
    private OrderService $orders;

    public function __construct()
    {
        $pdo = Database::connection();
        $logger = new ProvisioningLogger($pdo);
        $tenants = new TenantService($pdo, ProvisionerFactory::tenants(), $logger, ProvisionerFactory::databases(), ProvisionerFactory::dns());
        $domains = new DomainService($pdo, ProvisionerFactory::domains(), new DnsService($pdo, ProvisionerFactory::dns(), $logger), $logger);
        $base = (string) Config::get('ORDER_BASE_DOMAIN', '');
        $this->orders = new OrderService($pdo, $tenants, $logger, $domains, $base === '' ? null : Validator::domain($base, 'ORDER_BASE_DOMAIN'));
    }

    /** POST /orders (publik)  {name, email, phone, plan, slug, note?, website?} */
    public function store(Request $request): Response
    {
        // Honeypot: kolom tersembunyi "website" hanya diisi bot → pura-pura berhasil.
        if (trim((string) $request->input('website', '')) !== '') {
            return Response::json(['data' => ['status' => 'pending']], 201);
        }
        $data = self::validate($request);
        return Response::json(['data' => $this->orders->submit($data, self::clientIp($request))], 201);
    }

    /** GET /orders?status= (admin) */
    public function index(Request $request): Response
    {
        $status = $request->query['status'] ?? '';
        $status = $status === '' ? null : Validator::oneOf($status, 'status', ['pending', 'approved', 'rejected']);
        return Response::json(['data' => $this->orders->all($status)]);
    }

    /** POST /orders/{id}/approve (admin) — akun hosting + login customer, password tampil sekali. */
    public function approve(Request $request): Response
    {
        return Response::json(['data' => $this->orders->approve((int) $request->user['id'], $request->intParam('id'))], 201);
    }

    /** POST /orders/{id}/reject (admin) */
    public function reject(Request $request): Response
    {
        $this->orders->reject((int) $request->user['id'], $request->intParam('id'));
        return Response::noContent();
    }

    /** @return array{name: string, email: string, phone: string, plan: string, slug: string, note: ?string} */
    public static function validate(Request $request): array
    {
        $email = strtolower(trim((string) $request->input('email', '')));
        if (strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Email tidak valid', ['field' => 'email']);
        }
        $phone = preg_replace('/[\s-]/', '', (string) $request->input('phone', ''));
        if (preg_match('/^(\+62|62|0)8[0-9]{7,12}$/', (string) $phone) !== 1) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Nomor WhatsApp tidak valid (contoh 081234567890)', ['field' => 'phone']);
        }
        $note = trim((string) $request->input('note', ''));
        if (mb_strlen($note) > 500) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Catatan maksimal 500 karakter', ['field' => 'note']);
        }
        return [
            'name' => Validator::string($request->input('name'), 'name', 3, 100),
            'email' => $email,
            'phone' => (string) $phone,
            'plan' => Validator::oneOf($request->input('plan'), 'plan', Plans::ORDERABLE),
            'slug' => Validator::slug($request->input('slug')),
            'note' => $note === '' ? null : $note,
        ];
    }

    /** IP pemesan: di belakang Cloudflare Tunnel, IP asli ada di header CF-Connecting-IP. */
    private static function clientIp(Request $request): ?string
    {
        $ip = $request->header('cf-connecting-ip') ?? ($_SERVER['REMOTE_ADDR'] ?? null);
        return is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;
    }
}
