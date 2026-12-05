<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\HttpException;
use App\Provisioners\Contracts\ServiceProvisioner;
use App\Provisioners\ProvisionException;
use App\Support\ProvisioningLogger;

final class ServiceControlService
{
    public const ACTIONS = ['start', 'stop', 'restart'];

    public function __construct(
        private readonly ServiceProvisioner $provisioner,
        private readonly ProvisioningLogger $logger,
    ) {
    }

    /**
     * @param array<string, mixed> $tenant
     * @return list<array<string, mixed>>
     */
    public function status(array $tenant): array
    {
        try {
            $status = $this->provisioner->status($tenant['slug']);
        } catch (ProvisionException $e) {
            throw new HttpException(502, 'PROVISION_FAILED', 'Gagal membaca status service: ' . $e->getMessage());
        }
        return [['name' => 'php-fpm'] + $status];
    }

    /** @param array<string, mixed> $tenant */
    public function control(int $userId, array $tenant, string $action): string
    {
        $unit = "php-fpm-tenant@{$tenant['slug']}";
        $logId = $this->logger->start($userId, (int) $tenant['id'], "service.$action", $unit);
        try {
            $output = $this->provisioner->control($tenant['slug'], $action);
        } catch (ProvisionException $e) {
            $this->logger->fail($logId, $e->getMessage());
            throw new HttpException(502, 'PROVISION_FAILED', "Gagal $action service: " . $e->getMessage(), [
                'log_id' => $logId,
            ]);
        }
        $this->logger->success($logId, $output);
        return $output;
    }
}
