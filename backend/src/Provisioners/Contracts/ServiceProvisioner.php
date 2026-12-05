<?php

declare(strict_types=1);

namespace App\Provisioners\Contracts;

/** Service Control: PHP-FPM milik tenant. */
interface ServiceProvisioner
{
    /** @param 'start'|'stop'|'restart' $action */
    public function control(string $slug, string $action): string;

    /**
     * @return array{unit: string, state: string, memory_bytes: int|null, cpu_usage_ns: int|null, since: string|null}
     */
    public function status(string $slug): array;
}
