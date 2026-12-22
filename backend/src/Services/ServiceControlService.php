<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\HttpException;
use App\Provisioners\Contracts\ServiceProvisioner;
use App\Provisioners\ProvisionException;
use App\Support\ProvisioningLogger;

/** Service Stack: status & restart service di hosting-server (Tahap 1.1 Bagian 3-6). */
final class ServiceControlService
{
    public function __construct(
        private readonly ServiceProvisioner $provisioner,
        private readonly ProvisioningLogger $logger,
    ) {
    }

    /** @return list<array{name: string, label: string, state: string}> */
    public function status(): array
    {
        try {
            $states = $this->provisioner->status();
        } catch (ProvisionException $e) {
            throw new HttpException(500, 'PROVISION_FAILED', 'Gagal membaca status service: ' . $e->getMessage());
        }
        $list = [];
        foreach (ServiceProvisioner::SERVICES as $name => $label) {
            $list[] = ['name' => $name, 'label' => $label, 'state' => $states[$name] ?? 'unknown'];
        }
        return $list;
    }

    public function restart(int $userId, string $service): string
    {
        if (!array_key_exists($service, ServiceProvisioner::SERVICES)) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Service tidak dikenal', ['field' => 'service']);
        }
        $logId = $this->logger->start($userId, null, 'service.restart', $service);
        try {
            $output = $this->provisioner->restart($service);
        } catch (ProvisionException $e) {
            $this->logger->fail($logId, $e->getMessage());
            throw new HttpException(500, 'PROVISION_FAILED', "Gagal restart $service: " . $e->getMessage(), ['log_id' => $logId]);
        }
        $this->logger->success($logId, $output);
        return $output;
    }
}
