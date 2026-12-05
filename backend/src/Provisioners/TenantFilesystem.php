<?php

declare(strict_types=1);

namespace App\Provisioners;

use App\Http\HttpException;
use App\Support\Validator;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * File manager untuk folder public_html satu tenant.
 * Semua path dicek dengan realpath() supaya tidak bisa keluar dari root
 * (mencegah path traversal, termasuk lewat symlink).
 *
 * - live   : root = /home/<slug>/public_html (akses lewat ACL user panel)
 * - dryrun : root = backend/storage/dryrun-tenants/<slug>/public_html
 */
final class TenantFilesystem
{
    private string $root;

    public function __construct(string $root)
    {
        $real = realpath($root);
        if ($real === false || !is_dir($real)) {
            throw new HttpException(404, 'TENANT_FILES_NOT_FOUND', 'Folder website tenant belum ada di server');
        }
        $this->root = $real;
    }

    /** @return array{path: string, entries: list<array<string, mixed>>} */
    public function list(string $relPath): array
    {
        $dir = $this->existing($relPath);
        if (!is_dir($dir)) {
            throw new HttpException(422, 'NOT_A_DIRECTORY', 'Path bukan folder');
        }
        $entries = [];
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $full = $dir . DIRECTORY_SEPARATOR . $name;
            $isDir = is_dir($full);
            $entries[] = [
                'name' => $name,
                'path' => ltrim($relPath . '/' . $name, '/'),
                'type' => $isDir ? 'dir' : 'file',
                'size' => $isDir ? null : (int) @filesize($full),
                'modified' => date('c', (int) @filemtime($full)),
                'permissions' => self::permissions((int) @fileperms($full)),
                'is_link' => is_link($full),
            ];
        }
        usort($entries, static fn (array $a, array $b): int =>
            [$a['type'] !== 'dir', strtolower($a['name'])] <=> [$b['type'] !== 'dir', strtolower($b['name'])]);

        return ['path' => $relPath, 'entries' => $entries];
    }

    /** Path absolut file untuk diunduh. */
    public function fileForDownload(string $relPath): string
    {
        $file = $this->existing($relPath);
        if (!is_file($file)) {
            throw new HttpException(422, 'NOT_A_FILE', 'Path bukan file');
        }
        return $file;
    }

    /** @return array<string, mixed> */
    public function upload(string $relDir, string $name, string $tmpPath, bool $overwrite): array
    {
        Validator::fileName($name);
        $target = $this->newChild($relDir, $name);
        if (file_exists($target) && (!$overwrite || is_dir($target))) {
            throw new HttpException(409, 'FILE_EXISTS', "File $name sudah ada");
        }
        if (!is_uploaded_file($tmpPath)) {
            throw new HttpException(400, 'UPLOAD_FAILED', 'File upload tidak valid');
        }
        // Disalin (bukan move/rename) supaya file baru mewarisi grup & ACL folder tenant,
        // sehingga PHP tenant dan nginx tetap bisa membacanya.
        if (!copy($tmpPath, $target)) {
            throw new HttpException(500, 'UPLOAD_FAILED', 'Gagal menyimpan file');
        }
        @unlink($tmpPath);
        @chmod($target, 0660);
        return ['path' => ltrim("$relDir/$name", '/'), 'size' => (int) filesize($target)];
    }

    public function mkdir(string $relDir, string $name): string
    {
        Validator::fileName($name);
        $target = $this->newChild($relDir, $name);
        if (file_exists($target)) {
            throw new HttpException(409, 'FILE_EXISTS', "$name sudah ada");
        }
        mkdir($target, 0770);
        return ltrim("$relDir/$name", '/');
    }

    public function rename(string $relPath, string $newName): string
    {
        Validator::fileName($newName, 'new_name');
        if ($relPath === '') {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Folder utama tidak bisa diganti nama');
        }
        $source = $this->existing($relPath);
        $parent = str_contains($relPath, '/') ? substr($relPath, 0, (int) strrpos($relPath, '/')) : '';
        $target = $this->newChild($parent, $newName);
        if (file_exists($target)) {
            throw new HttpException(409, 'FILE_EXISTS', "$newName sudah ada");
        }
        rename($source, $target);
        return ltrim("$parent/$newName", '/');
    }

    public function delete(string $relPath): void
    {
        if ($relPath === '') {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Folder utama tidak bisa dihapus');
        }
        $target = $this->existing($relPath);
        if (is_dir($target) && !is_link($target)) {
            // Hapus isi folder tanpa mengikuti symlink.
            $items = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($target, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($items as $item) {
                $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($target);
            return;
        }
        unlink($target);
    }

    /** Path yang harus sudah ada dan berada di dalam root. */
    private function existing(string $relPath): string
    {
        $real = realpath($this->root . DIRECTORY_SEPARATOR . $relPath);
        if ($real === false || !$this->inside($real)) {
            throw new HttpException(404, 'FILE_NOT_FOUND', 'File atau folder tidak ditemukan');
        }
        return $real;
    }

    /** Path baru (belum ada) di dalam folder yang sudah ada. */
    private function newChild(string $relDir, string $name): string
    {
        $dir = $this->existing($relDir);
        if (!is_dir($dir)) {
            throw new HttpException(422, 'NOT_A_DIRECTORY', 'Tujuan bukan folder');
        }
        return $dir . DIRECTORY_SEPARATOR . $name;
    }

    private function inside(string $realPath): bool
    {
        return $realPath === $this->root || str_starts_with($realPath, $this->root . DIRECTORY_SEPARATOR);
    }

    private static function permissions(int $mode): string
    {
        $out = '';
        foreach ([0400, 0200, 0100, 040, 020, 010, 04, 02, 01] as $i => $bit) {
            $out .= ($mode & $bit) ? 'rwx'[$i % 3] : '-';
        }
        return $out;
    }
}
