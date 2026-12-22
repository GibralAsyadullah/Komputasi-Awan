<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Config;
use App\Database;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Provisioners\ProvisionerFactory;
use App\Services\BillingService;
use App\Services\DnsService;
use App\Services\DomainService;
use App\Services\TenantService;
use App\Support\Plans;
use App\Support\ProvisioningLogger;
use App\Support\Validator;

/** Pesanan, tagihan, pembayaran, dan perpanjangan. */
final class BillingController
{
    private function service(): BillingService
    {
        return self::makeService();
    }

    public static function makeService(): BillingService
    {
        $pdo = Database::connection();
        $logger = new ProvisioningLogger($pdo);
        $tenants = new TenantService($pdo, ProvisionerFactory::tenants(), $logger, ProvisionerFactory::databases(), ProvisionerFactory::dns());
        $domains = new DomainService($pdo, ProvisionerFactory::domains(), new DnsService($pdo, ProvisionerFactory::dns(), $logger), $logger);
        $base = (string) Config::get('ORDER_BASE_DOMAIN', '');
        return new BillingService($pdo, $tenants, $logger, $domains, $base === '' ? null : Validator::domain($base, 'ORDER_BASE_DOMAIN'));
    }

    /** GET /billing/info — rekening pembayaran. */
    public function info(Request $request): Response
    {
        return Response::json(['data' => BillingService::paymentInfo()]);
    }

    /** GET /tenants/{id}/upgrade-quote — opsi & biaya upgrade paket. */
    public function upgradeQuote(Request $request): Response
    {
        $tenant = TenantService::findById(Database::connection(), $request->intParam('id'));
        return Response::json(['data' => $this->service()->upgradeQuote($tenant)]);
    }

    /** POST /tenants/{id}/upgrade {plan} → invoice upgrade. */
    public function upgrade(Request $request): Response
    {
        $tenant = TenantService::findById(Database::connection(), $request->intParam('id'));
        $plan = Validator::oneOf($request->input('plan'), 'plan', Plans::ORDERABLE);
        return Response::json(['data' => $this->service()->upgrade($request->user, $tenant, $plan)], 201);
    }

    /** GET /tenants/{id}/addons — topping yang tersedia, jumlah aktif, dan batas. */
    public function addons(Request $request): Response
    {
        $tenant = TenantService::findById(Database::connection(), $request->intParam('id'));
        return Response::json(['data' => $this->service()->addonOptions($tenant)]);
    }

    /** POST /tenants/{id}/addons {kind, quantity} → invoice topping (quantity = jumlah yang DITAMBAH). */
    public function buyAddon(Request $request): Response
    {
        $tenant = TenantService::findById(Database::connection(), $request->intParam('id'));
        $kind = Validator::oneOf($request->input('kind'), 'kind', array_keys(Plans::ADDONS));
        $qty = Validator::intRange($request->input('quantity'), 'quantity', 1, 100);
        return Response::json(['data' => $this->service()->buyAddon($request->user, $tenant, $kind, $qty)], 201);
    }

    /** PATCH /tenants/{id}/addons/{kind} {quantity} → kurangi topping ke jumlah baru (tanpa pengembalian dana). */
    public function reduceAddon(Request $request): Response
    {
        $tenant = TenantService::findById(Database::connection(), $request->intParam('id'));
        $kind = Validator::oneOf($request->param('kind'), 'kind', array_keys(Plans::ADDONS));
        $qty = Validator::intRange($request->input('quantity'), 'quantity', 0, 100);
        return Response::json(['data' => $this->service()->reduceAddon($request->user, $tenant, $kind, $qty)]);
    }

    /** GET /client/summary — ringkasan Area Klien. */
    public function summary(Request $request): Response
    {
        return Response::json(['data' => $this->service()->summary((int) $request->user['id'], $request->user['tenant_id'] !== null ? (int) $request->user['tenant_id'] : null)]);
    }

    /** GET /subscriptions (admin) — langganan bulanan semua layanan untuk Dashboard. */
    public function subscriptions(Request $request): Response
    {
        return Response::json(['data' => $this->service()->subscriptions(
            max(1, Config::int('BILLING_REMIND_DAYS', 7)),
            max(0, Config::int('BILLING_GRACE_DAYS', 3)),
        )]);
    }

    /** GET /reports/revenue?months=12 (admin) — pendapatan per bulan. */
    public function revenue(Request $request): Response
    {
        $months = (int) ($request->query['months'] ?? 12);
        return Response::json(['data' => $this->service()->revenueReport($months)]);
    }

    /** GET /invoices/export?status=&from=YYYY-MM-DD&to=YYYY-MM-DD (admin) — CSV untuk Excel. */
    public function export(Request $request): Response
    {
        $status = ($request->query['status'] ?? '') === '' ? null
            : Validator::oneOf($request->query['status'], 'status', ['unpaid', 'verifying', 'paid', 'cancelled']);
        $date = static function (mixed $v, string $field): ?string {
            if ($v === null || $v === '') {
                return null;
            }
            if (!is_string($v) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) !== 1 || !checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
                throw new HttpException(422, 'VALIDATION_ERROR', "$field harus berformat YYYY-MM-DD", ['field' => $field]);
            }
            return $v;
        };
        $csv = $this->service()->exportCsv($status, $date($request->query['from'] ?? null, 'from'), $date($request->query['to'] ?? null, 'to'));
        return Response::csv($csv, 'tagihan-catpanel-' . date('Ymd') . '.csv');
    }

    /** GET /invoices?status= — admin: semua, pelanggan: miliknya. */
    public function index(Request $request): Response
    {
        $status = ($request->query['status'] ?? '') === '' ? null
            : Validator::oneOf($request->query['status'], 'status', ['unpaid', 'verifying', 'paid', 'cancelled']);
        $owner = $request->user['role'] === 'admin' ? null : (int) $request->user['id'];
        return Response::json(['data' => $this->service()->invoices($owner, $status)]);
    }

    /** POST /orders (pelanggan)  {plan, slug, period_months, note?} → invoice. */
    public function order(Request $request): Response
    {
        $note = trim((string) $request->input('note', ''));
        if (mb_strlen($note) > 500) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Catatan maksimal 500 karakter', ['field' => 'note']);
        }
        $data = [
            'plan' => Validator::oneOf($request->input('plan'), 'plan', Plans::ORDERABLE),
            'slug' => Validator::slug($request->input('slug')),
            'period_months' => Plans::period($request->input('period_months', 1)),
            'note' => $note === '' ? null : $note,
        ];
        return Response::json(['data' => $this->service()->placeOrder($request->user, $data)], 201);
    }

    /** POST /tenants/{id}/renew (pemilik)  {period_months} → invoice perpanjangan. */
    public function renew(Request $request): Response
    {
        $tenant = TenantService::findById(Database::connection(), $request->intParam('id'));
        $months = Plans::period($request->input('period_months', 1));
        return Response::json(['data' => $this->service()->renew($request->user, $tenant, $months)], 201);
    }

    /** POST /invoices/{id}/payment (multipart: payer_name, payment_method, payment_note?, proof?) */
    public function pay(Request $request): Response
    {
        $note = trim((string) $request->input('payment_note', ''));
        if (mb_strlen($note) > 300) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Catatan maksimal 300 karakter', ['field' => 'payment_note']);
        }
        $data = [
            'payer_name' => Validator::string($request->input('payer_name'), 'payer_name', 3, 100),
            'payment_method' => Validator::string($request->input('payment_method'), 'payment_method', 2, 50),
            'payment_note' => $note === '' ? null : $note,
        ];
        $file = $request->files['proof'] ?? null;
        if (is_array($file) && ($file['error'] ?? null) === UPLOAD_ERR_NO_FILE) {
            $file = null;
        }
        if ($file !== null && (!is_array($file) || is_array($file['name'] ?? null))) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Kirim satu foto dengan nama field "proof"', ['field' => 'proof']);
        }
        return Response::json(['data' => $this->service()->submitPayment((int) $request->user['id'], $request->intParam('id'), $data, $file)]);
    }

    /** POST /invoices/{id}/cancel (pemilik, hanya tagihan yang belum dibayar) */
    public function cancel(Request $request): Response
    {
        return Response::json(['data' => $this->service()->cancel((int) $request->user['id'], $request->intParam('id'))]);
    }

    /** GET /invoices/{id}/proof — foto bukti (pemilik atau admin). */
    /** GET /billing/qris — gambar QRIS (pengguna yang login). */
    public function qris(Request $request): Response
    {
        $file = $this->service()->qris();
        return Response::download($file['path'], $file['name'], true);
    }

    /** POST /billing/qris (admin, multipart: qris) */
    public function saveQris(Request $request): Response
    {
        $file = $request->files['qris'] ?? null;
        if (!is_array($file) || is_array($file['name'] ?? null)) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Kirim satu gambar dengan nama field "qris"', ['field' => 'qris']);
        }
        $this->service()->saveQris((int) $request->user['id'], $file);
        return Response::json(['data' => ['qris' => true]], 201);
    }

    /** DELETE /billing/qris (admin) */
    public function deleteQris(Request $request): Response
    {
        $this->service()->deleteQris((int) $request->user['id']);
        return Response::noContent();
    }

    public function proof(Request $request): Response
    {
        $file = $this->service()->proof($request->user, $request->intParam('id'));
        return Response::download($file['path'], $file['name'], true);
    }

    /** POST /invoices/{id}/confirm (admin)  {note?} — lunas, lalu layanan dibuat/diperpanjang. */
    public function confirm(Request $request): Response
    {
        $note = trim((string) $request->input('note', ''));
        return Response::json(['data' => $this->service()->confirm((int) $request->user['id'], $request->intParam('id'), $note === '' ? null : mb_substr($note, 0, 300))]);
    }

    /** POST /invoices/{id}/reject (admin)  {note} — bukti ditolak, pelanggan diminta mengirim ulang. */
    public function reject(Request $request): Response
    {
        $note = Validator::string($request->input('note'), 'note', 3, 300);
        return Response::json(['data' => $this->service()->rejectPayment((int) $request->user['id'], $request->intParam('id'), $note)]);
    }

    /** POST /invoices/{id}/void (admin) — batalkan tagihan. */
    public function void(Request $request): Response
    {
        $note = trim((string) $request->input('note', ''));
        return Response::json(['data' => $this->service()->adminCancel((int) $request->user['id'], $request->intParam('id'), $note === '' ? null : mb_substr($note, 0, 300))]);
    }
}
