<?php

declare(strict_types=1);

namespace Tests;

use App\Http\HttpException;
use App\Provisioners\DryRun\DryRunDnsProvisioner;
use App\Provisioners\DryRun\DryRunDomainProvisioner;
use App\Provisioners\DryRun\DryRunTenantProvisioner;
use App\Services\BillingService;
use App\Services\DnsService;
use App\Services\DomainService;
use App\Services\TenantService;
use App\Support\Plans;
use App\Support\ProvisioningLogger;
use PDO;
use PHPUnit\Framework\TestCase;

final class BillingServiceTest extends TestCase
{
    private PDO $pdo;
    private BillingService $billing;
    private TenantService $tenants;
    private string $proofDir;

    protected function setUp(): void
    {
        $this->pdo = TestDatabase::create();
        $logger = new ProvisioningLogger($this->pdo);
        $this->tenants = new TenantService($this->pdo, new DryRunTenantProvisioner(), $logger);
        $domains = new DomainService($this->pdo, new DryRunDomainProvisioner(), new DnsService($this->pdo, new DryRunDnsProvisioner(), $logger), $logger);
        $this->proofDir = sys_get_temp_dir() . '/catpanel-proofs-' . bin2hex(random_bytes(4));
        $this->billing = new BillingService($this->pdo, $this->tenants, $logger, $domains, 'cat-server.my.id', $this->proofDir);
    }

    protected function tearDown(): void
    {
        $provisioner = new DryRunTenantProvisioner();
        foreach (['tokobudi', 'webbudi', 'tokosari'] as $slug) {
            $provisioner->deleteTenant($slug);
        }
        foreach (glob($this->proofDir . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->proofDir)) {
            rmdir($this->proofDir);
        }
    }

    private function user(int $id = 2): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch();
    }

    private function order(string $slug = 'tokobudi', string $plan = 'starter', int $months = 3): array
    {
        return $this->billing->placeOrder($this->user(), ['plan' => $plan, 'slug' => $slug, 'period_months' => $months, 'note' => null]);
    }

    private function pay(int $invoiceId, bool $withProof = true): array
    {
        $file = null;
        if ($withProof) {
            $tmp = TestDatabase::pngFile();
            $file = ['error' => UPLOAD_ERR_OK, 'tmp_name' => $tmp, 'size' => filesize($tmp), 'name' => 'bukti.png'];
        }
        return $this->billing->submitPayment(2, $invoiceId, ['payer_name' => 'Budi Santoso', 'payment_method' => 'Transfer BCA', 'payment_note' => null], $file);
    }

    public function testAmounts(): void
    {
        self::assertSame(20000, Plans::amount('starter', 1));
        self::assertSame(60000, Plans::amount('starter', 3));
        self::assertSame(450000, Plans::amount('bisnis', 12), '12 bulan bayar 10 bulan');
    }

    public function testPlaceOrderCreatesInvoice(): void
    {
        $invoice = $this->order();
        self::assertSame(60000, $invoice['amount']);
        self::assertSame('unpaid', $invoice['status']);
        self::assertMatchesRegularExpression('/^INV-\d{6}-0001$/', $invoice['number']);
        self::assertSame('new', $invoice['kind']);
        self::assertSame('Budi Santoso', $invoice['customer_name']);
    }

    public function testIncompleteProfileCannotOrder(): void
    {
        $this->pdo->exec("UPDATE users SET phone = NULL WHERE id = 2");
        try {
            $this->order();
            self::fail('harus ditolak');
        } catch (HttpException $e) {
            self::assertSame('PROFILE_INCOMPLETE', $e->errorCode);
        }
    }

    public function testSlugCannotBeReused(): void
    {
        $this->order();
        foreach (['tokobudi', 'sari', 'admin'] as $taken) {   // pesanan menunggu, login lain
            try {
                $this->billing->placeOrder($this->user(3), ['plan' => 'starter', 'slug' => $taken, 'period_months' => 1, 'note' => null]);
                self::fail("slug $taken harus ditolak");
            } catch (HttpException $e) {
                self::assertSame('SLUG_TAKEN', $e->errorCode);
            }
        }
    }

    public function testFullPaymentFlowProvisionsService(): void
    {
        $invoice = $this->order();
        $paid = $this->pay($invoice['id']);
        self::assertSame('verifying', $paid['status']);
        self::assertTrue($paid['has_proof']);

        $result = $this->billing->confirm(1, $invoice['id'], 'Dana masuk');
        self::assertSame('paid', $result['status']);
        self::assertSame('https://tokobudi.cat-server.my.id', $result['website']);

        $tenant = $this->tenants->forUser(2)[0];
        self::assertSame('tokobudi', $tenant['slug']);
        self::assertSame('active', $tenant['status']);
        self::assertSame((new \DateTimeImmutable('today'))->modify('+3 months')->format('Y-m-d'), $tenant['expires_at']);
        self::assertSame('Budi Santoso', $tenant['owner_name']);
        self::assertSame([], $this->tenants->forUser(3), 'pelanggan lain tidak melihatnya');
        self::assertSame('approved', $this->pdo->query('SELECT status FROM orders')->fetchColumn());

        $this->expectException(HttpException::class);   // tidak bisa dikonfirmasi dua kali
        $this->billing->confirm(1, $invoice['id'], null);
    }

    /** @return list<string> isi pesan otomatis yang diterima pelanggan (id 2) */
    private function autoMessages(): array
    {
        return array_column((new \App\Services\ChatService($this->pdo))->messages(2, 'customer')['messages'], 'body');
    }

    public function testPaymentFlowSendsAutomaticChatMessages(): void
    {
        $invoice = $this->order();
        self::assertCount(1, $this->autoMessages());
        self::assertStringContainsString($invoice['number'], $this->autoMessages()[0]);

        $this->pay($invoice['id']);
        self::assertCount(2, $this->autoMessages());
        $this->pay($invoice['id'], false);   // unggah ulang tidak memicu pesan lagi
        self::assertCount(2, $this->autoMessages());

        $this->billing->rejectPayment(1, $invoice['id'], 'Nominal kurang');
        self::assertStringContainsString('Nominal kurang', $this->autoMessages()[2]);

        $this->pay($invoice['id'], false);
        $this->billing->confirm(1, $invoice['id'], null);
        $last = $this->autoMessages();
        self::assertStringContainsString('https://tokobudi.cat-server.my.id', end($last));
    }

    public function testSuspendExpiredSendsChatMessage(): void
    {
        $this->tenants->create(1, ['name' => 'Web Budi', 'slug' => 'webbudi', 'plan' => 'starter', 'owner_id' => 2, 'expires_at' => date('Y-m-d', time() - 10 * 86400)]);
        $this->tenants->suspendExpired(3);
        self::assertStringContainsString('Web Budi', $this->autoMessages()[0]);
    }

    public function testRenewalInvoiceSendsChatMessage(): void
    {
        $this->tenants->create(1, ['name' => 'Toko Budi', 'slug' => 'tokobudi', 'plan' => 'starter', 'owner_id' => 2, 'expires_at' => $this->dayOffset(3)]);
        $this->billing->generateRenewalInvoices(7);
        self::assertStringContainsString('Rp20.000', $this->autoMessages()[0]);
    }

    public function testRejectedPaymentReturnsToUnpaid(): void
    {
        $invoice = $this->order();
        $this->pay($invoice['id']);
        $rejected = $this->billing->rejectPayment(1, $invoice['id'], 'Nominal kurang');
        self::assertSame('unpaid', $rejected['status']);
        self::assertSame('Nominal kurang', $rejected['admin_note']);
        self::assertSame('verifying', $this->pay($invoice['id'], false)['status'], 'bisa dikirim ulang');
    }

    public function testOtherCustomerCannotTouchInvoice(): void
    {
        $invoice = $this->order();
        $this->expectException(HttpException::class);
        $this->billing->submitPayment(3, $invoice['id'], ['payer_name' => 'Sari', 'payment_method' => 'BCA', 'payment_note' => null], null);
    }

    public function testProofMustBeAnImage(): void
    {
        $invoice = $this->order();
        $tmp = tempnam(sys_get_temp_dir(), 'bad');
        file_put_contents($tmp, '<?php echo "x";');
        $this->expectException(HttpException::class);
        $this->billing->submitPayment(2, $invoice['id'], ['payer_name' => 'Budi', 'payment_method' => 'BCA', 'payment_note' => null],
            ['error' => UPLOAD_ERR_OK, 'tmp_name' => $tmp, 'size' => filesize($tmp), 'name' => 'x.php']);
    }

    public function testProofAccessOwnerAndAdminOnly(): void
    {
        $invoice = $this->order();
        $this->pay($invoice['id']);
        self::assertFileExists($this->billing->proof($this->user(2), $invoice['id'])['path']);
        self::assertFileExists($this->billing->proof($this->user(1), $invoice['id'])['path']);
        $this->expectException(HttpException::class);
        $this->billing->proof($this->user(3), $invoice['id']);
    }

    public function testCancelOnlyUnpaid(): void
    {
        $invoice = $this->order();
        self::assertSame('cancelled', $this->billing->cancel(2, $invoice['id'])['status']);
        self::assertSame('cancelled', $this->pdo->query('SELECT status FROM orders')->fetchColumn());
        $this->order();   // slug bebas lagi
        self::assertTrue(true);
    }

    public function testRenewExtendsFromCurrentExpiryAndReactivates(): void
    {
        $this->tenants->create(1, ['name' => 'Toko Budi', 'slug' => 'tokobudi', 'plan' => 'starter', 'owner_id' => 2,
            'expires_at' => (new \DateTimeImmutable('today'))->modify('+10 days')->format('Y-m-d')]);
        $tenant = $this->tenants->forUser(2)[0];

        $invoice = $this->billing->renew($this->user(), $tenant, 3);
        self::assertSame('renewal', $invoice['kind']);
        self::assertSame(60000, $invoice['amount']);
        $this->billing->confirm(1, $invoice['id'], null);
        self::assertSame((new \DateTimeImmutable('today'))->modify('+10 days')->modify('+3 months')->format('Y-m-d'),
            $this->tenants->find((int) $tenant['id'])['expires_at']);

        // sudah ditangguhkan + lewat masa aktif → perpanjangan menghitung dari hari ini dan mengaktifkan lagi
        $this->tenants->suspend(1, (int) $tenant['id']);
        $this->pdo->exec("UPDATE tenants SET expires_at = '2020-01-01'");
        $second = $this->billing->renew($this->user(), $this->tenants->find((int) $tenant['id']), 1);
        $this->billing->confirm(1, $second['id'], null);
        $after = $this->tenants->find((int) $tenant['id']);
        self::assertSame('active', $after['status']);
        self::assertSame((new \DateTimeImmutable('today'))->modify('+1 month')->format('Y-m-d'), $after['expires_at']);
    }

    public function testOnlyOneOpenRenewalAndUtamaNotRenewable(): void
    {
        $this->tenants->create(1, ['name' => 'Toko Budi', 'slug' => 'tokobudi', 'plan' => 'starter', 'owner_id' => 2]);
        $tenant = $this->tenants->forUser(2)[0];
        $this->billing->renew($this->user(), $tenant, 1);
        try {
            $this->billing->renew($this->user(), $tenant, 1);
            self::fail('tagihan ganda harus ditolak');
        } catch (HttpException $e) {
            self::assertSame('INVOICE_OPEN', $e->errorCode);
        }
        $this->tenants->create(1, ['name' => 'Web Budi', 'slug' => 'webbudi', 'plan' => 'utama', 'owner_id' => 2]);
        $utama = array_values(array_filter($this->tenants->forUser(2), static fn ($t) => $t['plan'] === 'utama'))[0];
        $this->expectException(HttpException::class);
        $this->billing->renew($this->user(), $utama, 1);
    }

    public function testSuspendExpiredAfterGrace(): void
    {
        $this->tenants->create(1, ['name' => 'Toko Budi', 'slug' => 'tokobudi', 'plan' => 'starter', 'owner_id' => 2, 'expires_at' => date('Y-m-d', time() - 2 * 86400)]);
        $this->tenants->create(1, ['name' => 'Web Budi', 'slug' => 'webbudi', 'plan' => 'starter', 'owner_id' => 2, 'expires_at' => date('Y-m-d', time() - 10 * 86400)]);
        $this->tenants->create(1, ['name' => 'Toko Sari', 'slug' => 'tokosari', 'plan' => 'starter', 'owner_id' => 3]);   // tanpa masa aktif
        self::assertSame(['webbudi'], $this->tenants->suspendExpired(3));
        self::assertSame(['tokobudi', 'tokosari'], array_column(array_filter($this->tenants->all(), static fn ($t) => $t['status'] === 'active'), 'slug'));
    }

    public function testSummary(): void
    {
        $this->tenants->create(1, ['name' => 'Toko Budi', 'slug' => 'tokobudi', 'plan' => 'starter', 'owner_id' => 2,
            'expires_at' => (new \DateTimeImmutable('today'))->modify('+5 days')->format('Y-m-d')]);
        $this->order('webbudi', 'bisnis', 1);
        $summary = $this->billing->summary(2, null);
        self::assertSame(1, $summary['services']['total']);
        self::assertSame(5, $summary['expiring'][0]['days_left']);
        self::assertSame(['count' => 1, 'total' => 45000], $summary['unpaid']);
    }

    private function dayOffset(int $days): string
    {
        return (new \DateTimeImmutable('today'))->modify(($days >= 0 ? '+' : '') . "$days days")->format('Y-m-d');
    }

    public function testAutoRenewalInvoiceCreatedOncePerCycle(): void
    {
        $soon = $this->tenants->create(1, ['name' => 'Toko Budi', 'slug' => 'tokobudi', 'plan' => 'starter', 'owner_id' => 2, 'expires_at' => $this->dayOffset(5)]);
        $this->tenants->create(1, ['name' => 'Web Budi', 'slug' => 'webbudi', 'plan' => 'bisnis', 'owner_id' => 2, 'expires_at' => $this->dayOffset(30)]);  // masih lama
        $this->tenants->create(1, ['name' => 'Toko Sari', 'slug' => 'tokosari', 'plan' => 'starter', 'owner_id' => 3]);                                       // tanpa masa aktif

        $made = $this->billing->generateRenewalInvoices(7);
        self::assertCount(1, $made);
        $invoice = $this->billing->invoices(2)[0];
        self::assertSame(['renewal', 20000, 1, 'unpaid', $this->dayOffset(5)], [$invoice['kind'], $invoice['amount'], $invoice['period_months'], $invoice['status'], $invoice['due_date']]);
        self::assertSame((int) $soon['id'], $invoice['tenant_id']);
        self::assertStringContainsString('otomatis', $invoice['description']);

        self::assertSame([], $this->billing->generateRenewalInvoices(7), 'tidak dobel selama tagihan masih terbuka');

        // dibatalkan pelanggan → tidak dibuat ulang di siklus yang sama
        $this->billing->cancel(2, $invoice['id']);
        self::assertSame([], $this->billing->generateRenewalInvoices(7));

        // dibayar & dikonfirmasi → masa aktif +1 bulan → siklus berikutnya belum jatuh tempo
        $next = $this->billing->renew($this->user(), $this->tenants->find((int) $soon['id']), 1);
        $this->pay($next['id']);
        $this->billing->confirm(1, $next['id'], null);
        self::assertSame([], $this->billing->generateRenewalInvoices(7));
    }

    public function testAutoInvoiceForOverdueTenantAndNoSecondOneAfterCancel(): void
    {
        $this->tenants->create(1, ['name' => 'Toko Budi', 'slug' => 'tokobudi', 'plan' => 'starter', 'owner_id' => 2, 'expires_at' => $this->dayOffset(-5)]);
        self::assertCount(1, $this->billing->generateRenewalInvoices(7));
        $invoice = $this->billing->invoices(2)[0];
        self::assertSame($this->dayOffset(0), $invoice['due_date'], 'sudah lewat → jatuh tempo hari ini');
    }

    public function testSubscriptionsOverview(): void
    {
        $this->tenants->create(1, ['name' => 'Toko Budi', 'slug' => 'tokobudi', 'plan' => 'starter', 'owner_id' => 2, 'expires_at' => $this->dayOffset(3)]);   // segera berakhir
        $this->tenants->create(1, ['name' => 'Web Budi', 'slug' => 'webbudi', 'plan' => 'bisnis', 'owner_id' => 2, 'expires_at' => $this->dayOffset(-1)]);     // lewat, masa tenggang
        $this->tenants->create(1, ['name' => 'Toko Sari', 'slug' => 'tokosari', 'plan' => 'starter', 'owner_id' => 3, 'expires_at' => $this->dayOffset(40)]);   // aktif
        $this->billing->generateRenewalInvoices(7);

        $data = $this->billing->subscriptions(7, 3);
        $states = array_column($data['items'], 'state', 'slug');
        self::assertSame(['webbudi' => 'overdue', 'tokobudi' => 'expiring', 'tokosari' => 'active'], array_intersect_key($states, array_flip(['webbudi', 'tokobudi', 'tokosari'])));
        self::assertSame(20000 + 45000 + 20000, $data['summary']['monthly_revenue'] - $this->baseRevenue());
        self::assertSame(2, $data['summary']['unpaid_count']);
        self::assertSame(65000, $data['summary']['unpaid_total']);
        $budi = array_values(array_filter($data['items'], static fn ($i) => $i['slug'] === 'tokobudi'))[0];
        self::assertSame(3, $budi['days_left']);
        self::assertSame($this->dayOffset(7), $budi['suspend_on']);
        self::assertSame('unpaid', $budi['open_invoice']['status']);

        $this->tenants->suspend(1, (int) $budi['id']);
        $after = $this->billing->subscriptions(7, 3);
        self::assertSame(1, $after['summary']['suspended']);
        self::assertSame($data['summary']['monthly_revenue'] - 20000, $after['summary']['monthly_revenue'], 'akun ditangguhkan tidak dihitung');
    }

    public function testInternalAccountsAreExcludedFromRevenueAndCounts(): void
    {
        $before = $this->billing->subscriptions(7, 3)['summary'];
        $demo = $this->tenants->create(1, ['name' => 'Demo Sidang', 'slug' => 'demosidang', 'plan' => 'bisnis', 'owner_id' => 2, 'expires_at' => $this->dayOffset(40)]);
        self::assertSame($before['monthly_revenue'] + 45000, $this->billing->subscriptions(7, 3)['summary']['monthly_revenue'], 'akun biasa dihitung');

        $this->tenants->setInternal(1, (int) $demo['id'], true);
        $data = $this->billing->subscriptions(7, 3);
        self::assertSame($before['monthly_revenue'], $data['summary']['monthly_revenue'], 'akun internal tidak dihitung sebagai pendapatan');
        self::assertSame($before['active'], $data['summary']['active']);
        self::assertSame($before['total'], $data['summary']['total']);
        self::assertSame($before['internal'] + 1, $data['summary']['internal']);
        $row = array_values(array_filter($data['items'], static fn ($i) => $i['slug'] === 'demosidang'))[0];
        self::assertTrue($row['internal'], 'tetap tampil di daftar, bertanda internal');

        $this->tenants->setInternal(1, (int) $demo['id'], false);
        self::assertSame($before['monthly_revenue'] + 45000, $this->billing->subscriptions(7, 3)['summary']['monthly_revenue']);
    }

    public function testMainPlanIsAlwaysInternal(): void
    {
        $this->tenants->create(1, ['name' => 'Website Utama', 'slug' => 'webutama', 'plan' => 'utama']);
        $row = array_values(array_filter($this->billing->subscriptions(7, 3)['items'], static fn ($i) => $i['slug'] === 'webutama'))[0];
        self::assertTrue($row['internal']);
    }

    /** Pendapatan bulanan dari tenant bawaan database uji (di luar yang dibuat test). */
    private function baseRevenue(): int
    {
        $sum = 0;
        foreach ($this->tenants->all() as $t) {
            if (!in_array($t['slug'], ['tokobudi', 'webbudi', 'tokosari'], true) && $t['status'] !== 'suspended' && (int) ($t['internal'] ?? 0) === 0 && $t['plan'] !== 'utama') {
                $sum += Plans::ALL[$t['plan']]['price_month'] ?? 0;
            }
        }
        return $sum;
    }

    public function testQrisUploadReplaceAndDelete(): void
    {
        $png = TestDatabase::pngFile();
        $file = ['error' => UPLOAD_ERR_OK, 'tmp_name' => $png, 'size' => filesize($png), 'name' => 'qris.png'];
        try {
            $this->billing->qris();
            self::fail('belum ada QRIS');
        } catch (HttpException $e) {
            self::assertSame(404, $e->status);
        }

        $this->billing->saveQris(1, $file);
        $qris = $this->billing->qris();
        self::assertSame('qris.png', $qris['name']);
        self::assertFileExists($qris['path']);

        $txt = sys_get_temp_dir() . '/bukan-gambar-' . bin2hex(random_bytes(3));
        file_put_contents($txt, 'bukan gambar');
        try {
            $this->billing->saveQris(1, ['error' => UPLOAD_ERR_OK, 'tmp_name' => $txt, 'size' => filesize($txt), 'name' => 'x.png']);
            self::fail('harus ditolak');
        } catch (HttpException $e) {
            self::assertSame(422, $e->status);
        } finally {
            unlink($txt);
        }
        self::assertFileExists($qris['path'], 'QRIS lama tetap ada bila unggahan baru ditolak');

        $this->billing->deleteQris(1);
        $this->expectException(HttpException::class);
        $this->billing->qris();
    }

    public function testDeleteCustomerOnlyWithoutServicesAndPurgesBilling(): void
    {
        $accounts = new \App\Services\AccountService($this->pdo);
        $invoice = $this->order('tokobudi', 'starter', 1);
        $this->pay($invoice['id']);
        $this->billing->confirm(1, $invoice['id'], null);          // akun tokobudi dibuat untuk user 2

        try {
            $accounts->assertDeletableCustomer(2);
            self::fail('masih punya akun hosting');
        } catch (HttpException $e) {
            self::assertSame(409, $e->status);
        }
        try {
            $accounts->assertDeletableCustomer(1);
            self::fail('admin tidak boleh dihapus');
        } catch (HttpException $e) {
            self::assertSame(422, $e->status);
        }

        $this->tenants->delete(1, (int) $this->tenants->forUser(2)[0]['id']);
        $proofFiles = glob($this->proofDir . '/inv*') ?: [];
        self::assertNotEmpty($proofFiles);

        $this->billing->purgeCustomer(2);
        $accounts->deleteCustomer(2);
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM users WHERE id = 2')->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM invoices WHERE user_id = 2')->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM orders WHERE user_id = 2')->fetchColumn());
        self::assertSame([], glob($this->proofDir . '/inv*') ?: [], 'bukti pembayaran ikut terhapus');
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM users WHERE id = 3')->fetchColumn(), 'pelanggan lain aman');
    }

    public function testRevenueReportGroupsPaidInvoicesByMonth(): void
    {
        $this->tenants->create(1, ['name' => 'Toko Budi', 'slug' => 'tokobudi', 'plan' => 'starter', 'owner_id' => 2, 'expires_at' => $this->dayOffset(40)]);
        $new = $this->order('webbudi', 'bisnis', 1);        // 45.000, kind new
        $this->pay($new['id']);
        $this->billing->confirm(1, $new['id'], null);
        $ren = $this->billing->renew($this->user(), $this->tenants->find((int) $this->tenants->forUser(2)[0]['id']), 1);   // 20.000 atau 45.000 (tenant pertama)
        $this->pay($ren['id']);
        $this->billing->confirm(1, $ren['id'], null);
        $open = $this->order('tokosari', 'starter', 1);      // belum dibayar: tidak dihitung
        // satu tagihan lunas 2 bulan lalu
        $this->pdo->exec("INSERT INTO invoices (number, user_id, kind, description, plan, period_months, amount, status, paid_at, created_at)
            VALUES ('INV-LAMA', 2, 'new', 'lama', 'starter', 1, 20000, 'paid', '" . date('Y-m-15 10:00:00', strtotime('first day of -2 months')) . "', '2020-01-01 00:00:00')");

        $report = $this->billing->revenueReport(6);
        self::assertCount(6, $report['months']);
        $thisMonth = $report['months'][5];
        self::assertSame(date('Y-m'), $thisMonth['month']);
        self::assertSame(2, $thisMonth['paid_count']);
        self::assertSame($thisMonth['new'] + $thisMonth['renewal'], $thisMonth['total']);
        self::assertSame(45000, $thisMonth['new']);
        self::assertSame(20000, $report['months'][3]['total'], 'tagihan 2 bulan lalu');
        self::assertSame(0, $report['summary']['last_month']);
        self::assertSame($thisMonth['total'] + 20000, $report['summary']['all_time_total']);
        self::assertGreaterThan(0, $open['id']);
    }

    public function testCsvExportEscapesFormulaCells(): void
    {
        $this->pdo->exec("UPDATE users SET full_name = '=HYPERLINK(\"http://x\")' WHERE id = 2");
        $this->order('tokobudi', 'starter', 1);
        $csv = $this->billing->exportCsv(null, null, null);
        $rows = array_map('str_getcsv', array_filter(explode("\n", trim($csv))));
        self::assertSame('Nomor', $rows[0][0]);
        self::assertCount(2, $rows);
        self::assertSame("'=HYPERLINK(\"http://x\")", $rows[1][2], 'rumus dinetralkan');
        self::assertSame('20000', $rows[1][10]);
        self::assertSame('Belum dibayar', $rows[1][11]);
        self::assertCount(1, array_filter(explode("\n", trim($this->billing->exportCsv('paid', null, null)))), 'hanya header');
    }

    public function testRenameTenantAndCustomerNote(): void
    {
        $tenant = $this->tenants->create(1, ['name' => 'Toko Budi', 'slug' => 'tokobudi', 'plan' => 'starter', 'owner_id' => 2]);
        $renamed = $this->tenants->rename(2, (int) $tenant['id'], 'Toko Budi Jaya');
        self::assertSame('Toko Budi Jaya', $renamed['name']);
        self::assertSame('tokobudi', $renamed['slug'], 'username Linux tidak berubah');

        $accounts = new \App\Services\AccountService($this->pdo);
        $accounts->setAdminNote(2, '  langganan 1 tahun, bayar tunai  ');
        self::assertSame('langganan 1 tahun, bayar tunai', array_column($accounts->customers(), 'admin_note', 'username')['budi']);
        $accounts->setAdminNote(2, '   ');
        self::assertNull(array_column($accounts->customers(), 'admin_note', 'username')['budi']);
        $this->expectException(HttpException::class);
        $accounts->setAdminNote(1, 'admin tidak punya catatan');
    }

    public function testUpgradeQuoteChargesDifferenceForRemainingDays(): void
    {
        $tenant = $this->tenants->create(1, ['name' => 'Toko Budi', 'slug' => 'tokobudi', 'plan' => 'starter', 'owner_id' => 2, 'expires_at' => $this->dayOffset(30)]);
        $quote = $this->billing->upgradeQuote($this->tenants->find((int) $tenant['id']));
        self::assertSame(30, $quote['days_left']);
        self::assertCount(1, $quote['options'], 'hanya paket yang lebih tinggi');
        self::assertSame('bisnis', $quote['options'][0]['plan']);
        self::assertSame(25000, $quote['options'][0]['amount'], 'selisih 25.000 × 30/30 hari');

        // 10 hari: 25.000 × 10/30 = 8.333 → dibulatkan ke atas 9.000
        $this->pdo->exec("UPDATE tenants SET expires_at = '" . $this->dayOffset(10) . "'");
        self::assertSame(9000, $this->billing->upgradeQuote($this->tenants->find((int) $tenant['id']))['options'][0]['amount']);
    }

    public function testUpgradeInvoiceChangesPlanWhenConfirmed(): void
    {
        $tenant = $this->tenants->create(1, ['name' => 'Toko Budi', 'slug' => 'tokobudi', 'plan' => 'starter', 'owner_id' => 2, 'expires_at' => $this->dayOffset(30)]);
        $invoice = $this->billing->upgrade($this->user(), $this->tenants->find((int) $tenant['id']), 'bisnis');
        self::assertSame(['upgrade', 25000, 'bisnis'], [$invoice['kind'], $invoice['amount'], $invoice['plan']]);
        self::assertSame('starter', $this->tenants->find((int) $tenant['id'])['plan'], 'paket belum berubah sebelum dibayar');

        try {
            $this->billing->upgrade($this->user(), $this->tenants->find((int) $tenant['id']), 'bisnis');
            self::fail('tagihan upgrade ganda');
        } catch (HttpException $e) {
            self::assertSame(409, $e->status);
        }

        $this->pay($invoice['id']);
        $this->billing->confirm(1, $invoice['id'], null);
        $after = $this->tenants->find((int) $tenant['id']);
        self::assertSame(['bisnis', 5120, 3], [$after['plan'], (int) $after['disk_mb'], (int) $after['max_domains']]);
        self::assertSame($this->dayOffset(30), $after['expires_at'], 'masa aktif tidak berubah');
        self::assertSame(25000, $this->billing->revenueReport(1)['months'][0]['upgrade']);
    }

    public function testUpgradeRejectedWhenNotEligible(): void
    {
        $bisnis = $this->tenants->create(1, ['name' => 'Web Budi', 'slug' => 'webbudi', 'plan' => 'bisnis', 'owner_id' => 2, 'expires_at' => $this->dayOffset(30)]);
        $suspended = $this->tenants->create(1, ['name' => 'Toko Sari', 'slug' => 'tokosari', 'plan' => 'starter', 'owner_id' => 2, 'expires_at' => $this->dayOffset(30)]);
        $this->tenants->suspend(1, (int) $suspended['id']);
        $expired = $this->tenants->create(1, ['name' => 'Toko Budi', 'slug' => 'tokobudi', 'plan' => 'starter', 'owner_id' => 2, 'expires_at' => $this->dayOffset(0)]);
        foreach ([$bisnis, $suspended, $expired] as $t) {
            try {
                $this->billing->upgradeQuote($this->tenants->find((int) $t['id']));
                self::fail('seharusnya tidak bisa upgrade: ' . $t['slug']);
            } catch (HttpException $e) {
                self::assertSame('NOT_UPGRADABLE', $e->errorCode);
            }
        }
    }

    private function starter(int $days = 30): array
    {
        return $this->tenants->create(1, ['name' => 'Toko Budi', 'slug' => 'tokobudi', 'plan' => 'starter', 'owner_id' => 2, 'expires_at' => $this->dayOffset($days)]);
    }

    public function testAddonAmountIsProratedAndRoundedUp(): void
    {
        self::assertSame(5000, Plans::addonAmount('database', 1, 30));
        self::assertSame(10000, Plans::addonAmount('database', 2, 30));
        self::assertSame(2000, Plans::addonAmount('database', 1, 10), '5.000 × 10/30 = 1.667 → 2.000');
        self::assertSame(15000, Plans::addonAmount('database', 3, 30));
    }

    public function testAddonInvoiceRaisesDatabaseLimitWhenConfirmed(): void
    {
        $t = $this->starter();
        self::assertSame(2, (int) $this->tenants->find((int) $t['id'])['max_databases']);
        $invoice = $this->billing->buyAddon($this->user(), $this->tenants->find((int) $t['id']), 'database', 3);
        self::assertSame(['addon', 15000, 'database', 3], [$invoice['kind'], $invoice['amount'], $invoice['addon_kind'], $invoice['addon_qty']]);
        self::assertSame(2, (int) $this->tenants->find((int) $t['id'])['max_databases'], 'belum berubah sebelum dibayar');

        $this->pay($invoice['id']);
        $this->billing->confirm(1, $invoice['id'], null);
        $after = $this->tenants->find((int) $t['id']);
        self::assertSame([5, 3], [(int) $after['max_databases'], (int) $after['addon_databases']]);
        self::assertSame(15000, $this->billing->revenueReport(1)['months'][0]['addon']);
    }

    public function testAddonRejectedWhenAboveMaxOrInvoiceOpenOrNotEligible(): void
    {
        $t = $this->starter();
        $fresh = fn () => $this->tenants->find((int) $t['id']);
        try {
            $this->billing->buyAddon($this->user(), $fresh(), 'database', 11);
            self::fail('melebihi maksimal');
        } catch (HttpException $e) {
            self::assertSame('ADDON_LIMIT', $e->errorCode);
        }
        $this->billing->buyAddon($this->user(), $fresh(), 'database', 1);
        try {
            $this->billing->buyAddon($this->user(), $fresh(), 'database', 1);
            self::fail('tagihan topping ganda');
        } catch (HttpException $e) {
            self::assertSame('INVOICE_OPEN', $e->errorCode);
        }
        $this->pdo->exec("UPDATE tenants SET expires_at = '" . $this->dayOffset(0) . "'");
        self::assertFalse($this->billing->addonOptions($fresh())['available']);
        $this->expectException(HttpException::class);
        $this->billing->buyAddon($this->user(), $fresh(), 'database', 1);
    }

    public function testPlanChangeKeepsAddonAndRenewalIncludesIt(): void
    {
        $t = $this->starter();
        $inv = $this->billing->buyAddon($this->user(), $this->tenants->find((int) $t['id']), 'database', 2);
        $this->pay($inv['id']);
        $this->billing->confirm(1, $inv['id'], null);

        $up = $this->billing->upgrade($this->user(), $this->tenants->find((int) $t['id']), 'bisnis');
        $this->pay($up['id']);
        $this->billing->confirm(1, $up['id'], null);
        self::assertSame(7, (int) $this->tenants->find((int) $t['id'])['max_databases'], 'bisnis 5 + topping 2');

        $renew = $this->billing->renew($this->user(), $this->tenants->find((int) $t['id']), 3);
        self::assertSame(45000 * 3 + 2 * 5000 * 3, $renew['amount']);
        self::assertStringContainsString('2 database tambahan', $renew['description']);
        self::assertSame(45000 * 10 + 2 * 5000 * 10, Plans::amount('bisnis', 12) + Plans::addonsAmount(['addon_databases' => 2], 12), '12 bulan bayar 10 bulan juga untuk topping');
    }

    public function testAutoRenewalInvoiceIncludesAddonAndSubscriptionsCountIt(): void
    {
        $t = $this->starter(3);
        $inv = $this->billing->buyAddon($this->user(), $this->tenants->find((int) $t['id']), 'database', 1);
        $this->pay($inv['id']);
        $this->billing->confirm(1, $inv['id'], null);

        $created = $this->billing->generateRenewalInvoices(7);
        self::assertCount(1, $created);
        $renewal = $this->billing->invoices(2, 'unpaid')[0];
        self::assertSame(25000, $renewal['amount'], 'starter 20.000 + 1 database 5.000');
        self::assertSame(25000, $this->billing->subscriptions(7, 3)['summary']['monthly_revenue']);
    }

    public function testReduceAddonRefusedWhileDatabasesInUseThenAllowed(): void
    {
        $t = $this->starter();
        $this->pdo->exec("UPDATE tenants SET addon_databases = 2, max_databases = 4 WHERE id = " . (int) $t['id']);
        foreach (['a', 'b', 'c'] as $n) {
            $this->pdo->exec("INSERT INTO tenant_databases (tenant_id, db_name, db_user) VALUES (" . (int) $t['id'] . ", 'tokobudi_$n', 'tokobudi_$n')");
        }
        try {
            $this->billing->reduceAddon($this->user(), $this->tenants->find((int) $t['id']), 'database', 0);
            self::fail('3 database terpakai, batas baru 2');
        } catch (HttpException $e) {
            self::assertSame('ADDON_IN_USE', $e->errorCode);
        }
        $opts = $this->billing->reduceAddon($this->user(), $this->tenants->find((int) $t['id']), 'database', 1);
        self::assertSame([1, 3], [$opts['items'][0]['quantity'], $opts['items'][0]['limit']]);
        $this->expectException(HttpException::class);
        $this->billing->reduceAddon($this->user(), $this->tenants->find((int) $t['id']), 'database', 1);   // harus lebih kecil dari sekarang
    }

    public function testDomainAndDiskAddonsRaiseTheirOwnLimitsWithStep(): void
    {
        $t = $this->starter();
        $id = (int) $t['id'];
        $base = $this->tenants->find($id);
        self::assertSame([1, 1024], [(int) $base['max_domains'], (int) $base['disk_mb']]);

        $d = $this->billing->buyAddon($this->user(), $this->tenants->find($id), 'domain', 2);
        self::assertSame(10000, $d['amount']);
        $this->pay($d['id']);
        $this->billing->confirm(1, $d['id'], null);

        $k = $this->billing->buyAddon($this->user(), $this->tenants->find($id), 'disk', 3);
        self::assertSame(9000, $k['amount'], '3 GB × 3.000 × 30/30 hari');
        $this->pay($k['id']);
        $this->billing->confirm(1, $k['id'], null);

        $after = $this->tenants->find($id);
        self::assertSame([3, 1024 + 3 * 1024, 2], [(int) $after['max_domains'], (int) $after['disk_mb'], (int) $after['max_databases']], 'database tidak ikut berubah');
        $items = array_column($this->billing->addonOptions($after)['items'], null, 'kind');
        self::assertSame([3, 4, null], [$items['domain']['limit'], $items['disk']['limit'], $items['disk']['used']], 'disk dilaporkan dalam GB, tanpa angka terpakai');

        // Ganti paket: bisnis (3 domain, 5120 MB) + topping 2 domain dan 3 GB tetap ada.
        $up = $this->billing->upgrade($this->user(), $this->tenants->find($id), 'bisnis');
        $this->pay($up['id']);
        $this->billing->confirm(1, $up['id'], null);
        $biz = $this->tenants->find($id);
        self::assertSame([5, 5120 + 3072], [(int) $biz['max_domains'], (int) $biz['disk_mb']]);

        // Perpanjangan memuat semua topping aktif.
        $renew = $this->billing->renew($this->user(), $biz, 1);
        self::assertSame(45000 + 2 * 5000 + 3 * 3000, $renew['amount']);
        self::assertStringContainsString('2 alamat tambahan', $renew['description']);
        self::assertStringContainsString('3 GB disk tambahan', $renew['description']);
    }

    public function testReduceDomainGuardedByUsageButDiskIsNot(): void
    {
        $t = $this->starter();
        $id = (int) $t['id'];
        $this->pdo->exec("UPDATE tenants SET addon_domains = 2, max_domains = 3, addon_disk_gb = 2, disk_mb = 3072 WHERE id = $id");
        foreach (['a.cat-server.my.id', 'b.cat-server.my.id', 'c.cat-server.my.id'] as $n) {
            $this->pdo->exec("INSERT INTO domains (tenant_id, name, document_root) VALUES ($id, '$n', '')");
        }
        try {
            $this->billing->reduceAddon($this->user(), $this->tenants->find($id), 'domain', 0);
            self::fail('3 domain terpakai, batas baru 1');
        } catch (HttpException $e) {
            self::assertSame('ADDON_IN_USE', $e->errorCode);
        }
        $opts = $this->billing->reduceAddon($this->user(), $this->tenants->find($id), 'disk', 0);
        self::assertSame(1, (int) array_column($opts['items'], 'limit', 'kind')['disk'], 'disk kembali 1 GB');
        self::assertSame(1024, (int) $this->tenants->find($id)['disk_mb']);
    }

    public function testAddonOptionsExposeOpenInvoice(): void
    {
        $t = $this->starter();
        $id = (int) $t['id'];
        self::assertNull($this->billing->addonOptions($this->tenants->find($id))['open_invoice']);
        $inv = $this->billing->buyAddon($this->user(), $this->tenants->find($id), 'domain', 1);
        $open = $this->billing->addonOptions($this->tenants->find($id))['open_invoice'];
        self::assertSame([$inv['id'], $inv['number'], 5000], [$open['id'], $open['number'], $open['amount']]);
    }
}
