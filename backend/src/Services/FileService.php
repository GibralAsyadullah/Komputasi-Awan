<?php

declare(strict_types=1);

namespace App\Services;

use App\Config;
use App\Provisioners\TenantFilesystem;
use App\Support\ProvisioningLogger;

/** File manager (+ tempat sampah) + pencatatan aksi yang mengubah file ke provisioning log. */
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

    /** @return array{files: int, bytes: int, skipped: int} */
    public function backup(string $dest): array
    {
        return $this->logged('file.backup', 'public_html', function () use ($dest): array {
            $r = $this->fs->backupZip($dest);
            return [$r, sprintf('cadangan public_html diunduh: %d berkas, %d byte, %d dilewati', $r['files'], $r['bytes'], $r['skipped'])];
        });
    }

    /** @return array<string, mixed> */
    public function upload(string $dir, string $name, string $tmpPath, bool $overwrite): array
    {
        return $this->logged('file.upload', ltrim("$dir/$name", '/'), function () use ($dir, $name, $tmpPath, $overwrite): array {
            $result = $this->fs->upload($dir, $name, $tmpPath, $overwrite);
            return [$result, sprintf('%s (%d byte) diunggah', $result['path'], $result['size'])];
        });
    }

    /**
     * Ekstrak ZIP di public_html. Bila $deleteZip, file ZIP dipindah ke tempat sampah sesudahnya
     * (supaya tidak bisa diunduh publik lewat web, apalagi bila berisi config/password).
     *
     * @return array<string, mixed>
     */
    public function extract(string $zip, string $dest, bool $overwrite, bool $stripRoot, bool $deleteZip): array
    {
        return $this->logged('file.extract', $zip, function () use ($zip, $dest, $overwrite, $stripRoot, $deleteZip): array {
            $result = $this->fs->extract($zip, $dest, $overwrite, $stripRoot);
            $result['zip_trashed'] = false;
            if ($deleteZip) {
                $this->fs->trash($zip);
                $result['zip_trashed'] = true;
            }
            $where = $dest === '' ? 'folder utama' : $dest;
            return [$result, sprintf('%s diekstrak ke %s: %d file, %d folder', $zip, $where, $result['files'], $result['folders'])];
        });
    }

    /** @return array{path: string, content: string, size: int, version: string} */
    public function readText(string $path): array
    {
        return $this->fs->readText($path);
    }

    /** @return array{path: string, size: int, version: string} */
    public function writeText(string $path, string $content, ?string $version, bool $create): array
    {
        return $this->logged($create ? 'file.create' : 'file.edit', $path, function () use ($path, $content, $version, $create): array {
            $result = $this->fs->writeText($path, $content, $version, $create);
            return [$result, sprintf('%s %s (%d byte)', $path, $create ? 'dibuat' : 'disimpan', $result['size'])];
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

    /** Hapus = pindah ke tempat sampah (bisa dipulihkan sampai dihapus permanen / lewat masa simpan). */
    public function delete(string $path): void
    {
        $this->logged('file.delete', $path, function () use ($path): array {
            $this->fs->trash($path);
            return [null, "$path dipindahkan ke tempat sampah"];
        });
    }

    /** @return array{retention_days: int, entries: list<array<string, mixed>>} */
    public function trash(): array
    {
        return ['retention_days' => self::retentionDays(), 'entries' => $this->fs->trashList()];
    }

    public function restore(string $id): string
    {
        return $this->logged('file.restore', $id, function () use ($id): array {
            $path = $this->fs->restore($id);
            return [$path, "dipulihkan ke $path"];
        });
    }

    public function purge(string $id): void
    {
        $this->logged('file.purge', $id, function () use ($id): array {
            $this->fs->purge($id);
            return [null, 'dihapus permanen dari tempat sampah'];
        });
    }

    public function emptyTrash(): int
    {
        return $this->logged('file.trash-empty', 'tempat sampah', function (): array {
            $n = $this->fs->emptyTrash();
            return [$n, "$n item dihapus permanen"];
        });
    }

    /** Lama item disimpan di tempat sampah (hari), BILLING di .env: TRASH_RETENTION_DAYS. */
    public static function retentionDays(): int
    {
        return max(1, Config::int('TRASH_RETENTION_DAYS', 30));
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
