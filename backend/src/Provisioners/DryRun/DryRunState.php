<?php

declare(strict_types=1);

namespace App\Provisioners\DryRun;

/**
 * Menyimpan "status pura-pura" untuk mode dryrun di backend/storage/dryrun-state.json,
 * supaya start/stop di laptop terasa seperti sungguhan.
 */
final class DryRunState
{
    private string $file;

    public function __construct(?string $file = null)
    {
        $this->file = $file ?? dirname(__DIR__, 3) . '/storage/dryrun-state.json';
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->all()[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $data = $this->all();
        if ($value === null) {
            unset($data[$key]);
        } else {
            $data[$key] = $value;
        }
        if (!is_dir(dirname($this->file))) {
            mkdir(dirname($this->file), 0775, true);
        }
        file_put_contents($this->file, json_encode($data, JSON_PRETTY_PRINT), LOCK_EX);
    }

    /** @return array<string, mixed> */
    private function all(): array
    {
        if (!is_file($this->file)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($this->file), true);
        return is_array($data) ? $data : [];
    }
}
