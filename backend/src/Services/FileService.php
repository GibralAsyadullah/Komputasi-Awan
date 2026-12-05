<?php

declare(strict_types=1);

namespace App\Services;

use App\Provisioners\TenantFilesystem;
use App\Support\ProvisioningLogger;

/** File manager + pencatatan aksi yang mengubah file ke provisioning log. */
final class FileService
{
    public function __construct(
        private readonly TenantFilesystem $fs,
        private readonly ProvisioningLogger $logger,
        private readonly int $userId,
        private readonly int $tenantId,
    ) {
    }

    /** @return array{path: string, entries: list<array<string, mixed>>} */
    public function list(string $path): array
    {
        return $this->fs->list($path);
    }

    public function fileForDownload(string $path): string
    {
        return $this->fs->fileForDownload($path);
    }

    /** @return array<string, mixed> */
    public function upload(string $dir, string $name, string $tmpPath, bool $overwrite): array
    {
        return $this->logged('file.upload', ltrim("$dir/$name", '/'), function () use ($dir, $name, $tmpPath, $overwrite): array {
            $result = $this->fs->upload($dir, $name, $tmpPath, $overwrite);
            return [$result, sprintf('%s (%d byte) diunggah', $result['path'], $result['size'])];
        });
    }

    public function mkdir(string $dir, string $name): string
    {
        return $this->logged('file.mkdir', ltrim("$dir/$name", '/'), function () use ($dir, $name): array {
            $path = $this->fs->mkdir($dir, $name);
            return [$path, "folder $path dibuat"];
        });
    }

    public function rename(string $path, string $newName): string
    {
        return $this->logged('file.rename', $path, function () use ($path, $newName): array {
            $newPath = $this->fs->rename($path, $newName);
            return [$newPath, "$path diganti nama menjadi $newPath"];
        });
    }

    public function delete(string $path): void
    {
        $this->logged('file.delete', $path, function () use ($path): array {
            $this->fs->delete($path);
            return [null, "$path dihapus"];
        });
    }

    /**
     * @param callable(): array{0: mixed, 1: string} $operation
     */
    private function logged(string $action, string $target, callable $operation): mixed
    {
        $logId = $this->logger->start($this->userId, $this->tenantId, $action, $target);
        try {
            [$result, $message] = $operation();
        } catch (\Throwable $e) {
            $this->logger->fail($logId, $e->getMessage());
            throw $e;
        }
        $this->logger->success($logId, $message);
        return $result;
    }
}
