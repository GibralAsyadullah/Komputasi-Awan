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
    private const TRASH_ID = '/^\d{8}T\d{6}_[a-f0-9]{8}$/';
    /** Batas ekstrak ZIP: total isi tak terkompresi dan per berkas. */
    public const ZIP_MAX_TOTAL = 300 * 1024 * 1024;
    public const ZIP_MAX_FILE = 100 * 1024 * 1024;

    private string $root;
    private string $trashRoot;

    /**
     * @param string|null $trashRoot tempat sampah; bawaan: folder ".trash" di samping public_html
     *                               (di luar root file manager, jadi tidak bisa dibuka lewat web)
     */
    public function __construct(string $root, ?string $trashRoot = null)
    {
        $real = realpath($root);
        if ($real === false || !is_dir($real)) {
            throw new HttpException(404, 'TENANT_FILES_NOT_FOUND', 'Folder website tenant belum ada di server');
        }
        $this->root = $real;
        $this->trashRoot = $trashRoot ?? dirname($real) . DIRECTORY_SEPARATOR . '.trash';
    }

    public const BACKUP_MAX_TOTAL = 500 * 1024 * 1024;
    public const BACKUP_MAX_FILES = 40000;

    /**
     * Cadangan seluruh isi public_html menjadi satu ZIP di $dest (di luar root). Symlink dilewati (tidak pernah
     * mengikuti keluar dari root), berkas yang tidak terbaca dilewati dan dihitung. Batas ukuran/jumlah berkas
     * dicek SEBELUM menulis agar server tidak kehabisan disk.
     *
     * @return array{files: int, bytes: int, skipped: int}
     */
    public function backupZip(string $dest): array
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new HttpException(500, 'ZIP_UNAVAILABLE', 'Ekstensi zip PHP belum aktif di server');
        }
        $items = [];
        $bytes = 0;
        $skipped = 0;
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($it as $info) {
            if ($info->isLink()) {
                $skipped++;
                continue;
            }
            $rel = substr($info->getPathname(), strlen($this->root) + 1);
            if ($info->isDir()) {
                $items[] = [$info->getPathname(), $rel . '/'];
                continue;
            }
            if (!$info->isFile() || !$info->isReadable()) {
                $skipped++;
                continue;
            }
            $bytes += $info->getSize();
            $items[] = [$info->getPathname(), $rel];
            if (count($items) > self::BACKUP_MAX_FILES || $bytes > self::BACKUP_MAX_TOTAL) {
                throw new HttpException(422, 'BACKUP_TOO_LARGE', sprintf(
                    'Website terlalu besar untuk diunduh sekaligus (batas %d MB atau %d berkas). Unduh per folder lewat Files, atau minta admin.',
                    intdiv(self::BACKUP_MAX_TOTAL, 1048576),
                    self::BACKUP_MAX_FILES,
                ));
            }
        }
        $zip = new \ZipArchive();
        if ($zip->open($dest, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new HttpException(500, 'BACKUP_FAILED', 'Tidak bisa membuat berkas cadangan sementara');
        }
        if ($items === []) {
            $zip->addFromString('KOSONG.txt', "Folder public_html masih kosong saat cadangan dibuat.\n");
        }
        $files = 0;
        foreach ($items as [$abs, $rel]) {
            if (str_ends_with($rel, '/')) {
                $zip->addEmptyDir(rtrim($rel, '/'));
                continue;
            }
            if ($zip->addFile($abs, $rel)) {
                $files++;
                // berkas besar tidak dikompres ulang (lebih cepat); teks tetap dikompres
                $zip->setCompressionName($rel, filesize($abs) > 5 * 1048576 ? \ZipArchive::CM_STORE : \ZipArchive::CM_DEFLATE);
            } else {
                $skipped++;
            }
        }
        if (!$zip->close()) {
            @unlink($dest);
            throw new HttpException(500, 'BACKUP_FAILED', 'Gagal menyusun berkas cadangan');
        }
        return ['files' => $files, 'bytes' => $bytes, 'skipped' => $skipped];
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

    // ------------------------------------------------------------------ editor teks

    public const EDIT_MAX = 1048576;   // 1 MB

    /**
     * Baca file teks untuk editor di panel.
     *
     * @return array{path: string, content: string, size: int, version: string}
     */
    public function readText(string $relPath): array
    {
        $file = $this->existing($relPath);
        if (!is_file($file)) {
            throw new HttpException(422, 'NOT_A_FILE', 'Path bukan file');
        }
        $size = (int) filesize($file);
        if ($size > self::EDIT_MAX) {
            throw new HttpException(422, 'FILE_TOO_LARGE', 'File lebih dari 1 MB. Unduh dan ubah di komputer, lalu unggah kembali.');
        }
        $content = (string) file_get_contents($file);
        if (!self::isText($content)) {
            throw new HttpException(422, 'NOT_TEXT', 'File ini bukan teks (mis. gambar atau arsip) sehingga tidak bisa diedit di panel');
        }
        return ['path' => $relPath, 'content' => $content, 'size' => $size, 'version' => self::version($file)];
    }

    /**
     * Simpan isi file teks. Bila $create, file baru dibuat (tidak menimpa). Bila tidak, $version dari readText
     * dicocokkan supaya perubahan dari tempat lain (mis. unggahan) tidak tertimpa diam-diam.
     *
     * @return array{path: string, size: int, version: string}
     */
    public function writeText(string $relPath, string $content, ?string $version, bool $create): array
    {
        if (strlen($content) > self::EDIT_MAX) {
            throw new HttpException(422, 'FILE_TOO_LARGE', 'Isi file maksimal 1 MB');
        }
        if (!self::isText($content)) {
            throw new HttpException(422, 'NOT_TEXT', 'Isi tidak valid (harus teks UTF-8)');
        }
        if ($create) {
            if ($relPath === '') {
                throw new HttpException(422, 'VALIDATION_ERROR', 'Nama file wajib diisi', ['field' => 'path']);
            }
            $parent = str_contains($relPath, '/') ? substr($relPath, 0, (int) strrpos($relPath, '/')) : '';
            $name = str_contains($relPath, '/') ? substr($relPath, (int) strrpos($relPath, '/') + 1) : $relPath;
            Validator::fileName($name);
            $target = $this->newChild($parent, $name);
            if (file_exists($target) || is_link($target)) {
                throw new HttpException(409, 'FILE_EXISTS', "$name sudah ada");
            }
        } else {
            $target = $this->existing($relPath);
            if (!is_file($target)) {
                throw new HttpException(422, 'NOT_A_FILE', 'Path bukan file');
            }
            if ($version !== null && $version !== self::version($target)) {
                throw new HttpException(409, 'FILE_CHANGED', 'File ini berubah sejak Anda membukanya. Tutup lalu buka lagi agar tidak menimpa perubahan lain.');
            }
        }
        // Menulis di tempat (bukan rename) supaya pemilik, grup, dan ACL file tetap.
        if (file_put_contents($target, $content, LOCK_EX) === false) {
            throw new HttpException(500, 'SAVE_FAILED', 'Gagal menyimpan file');
        }
        if ($create) {
            @chmod($target, 0660);
        }
        clearstatcache(true, $target);
        return ['path' => $relPath, 'size' => (int) filesize($target), 'version' => self::version($target)];
    }

    private static function isText(string $content): bool
    {
        return !str_contains($content, "\0") && mb_check_encoding($content, 'UTF-8');
    }

    private static function version(string $file): string
    {
        clearstatcache(true, $file);
        return (string) filemtime($file) . '-' . (string) filesize($file);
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
        self::removeTree($this->existing($relPath));
    }

    // ------------------------------------------------------------------ ekstrak ZIP

    /**
     * Ekstrak file ZIP (yang sudah ada di public_html) ke folder $relDest (dibuat bila belum ada).
     *
     * Aman: nama entri divalidasi per segmen (tanpa "..", tanpa path absolut), symlink dalam ZIP dilewati,
     * tidak menulis lewat symlink yang sudah ada, ukuran dibatasi, dan semua dicek SEBELUM menulis apa pun.
     * Satu folder pembungkus tunggal (mis. "proyek/") dibuang bila $stripRoot.
     *
     * @return array{destination: string, files: int, folders: int, overwritten: int, bytes: int, stripped: string|null, skipped: list<string>}
     */
    public function extract(string $relZip, string $relDest, bool $overwrite, bool $stripRoot = true): array
    {
        @set_time_limit(300);
        $zipFile = $this->existing($relZip);
        if (!is_file($zipFile) || strtolower(pathinfo($zipFile, PATHINFO_EXTENSION)) !== 'zip') {
            throw new HttpException(422, 'NOT_A_ZIP', 'Pilih file berekstensi .zip');
        }
        $destSegments = $relDest === '' ? [] : explode('/', $relDest);
        $reader = new ZipReader($zipFile);

        // 1. Saring & normalkan nama entri.
        $skipped = [];
        $items = [];
        foreach ($reader->entries() as $entry) {
            $name = str_replace('\\', '/', $entry['name']);
            $name = preg_replace('#^(\./)+#', '', $name) ?? $name;
            $shown = substr((string) preg_replace('/[^\x20-\x7E]/', '?', $name), 0, 80);
            if ($name === '' || str_starts_with($name, '__MACOSX/') || preg_match('#(^|/)(\.DS_Store|Thumbs\.db)$#', $name) === 1) {
                continue;
            }
            $segments = explode('/', rtrim($name, '/'));
            $valid = true;
            foreach ($segments as $segment) {
                $valid = $valid && preg_match(Validator::FILENAME, $segment) === 1;
            }
            if (!$valid || $entry['symlink']) {
                $skipped[] = $shown . ($entry['symlink'] ? ' (symlink)' : ' (nama tidak didukung)');
                continue;
            }
            if (!$entry['dir'] && $entry['size'] > self::ZIP_MAX_FILE) {
                throw new HttpException(422, 'ZIP_TOO_LARGE', sprintf('Satu file dalam ZIP terlalu besar (maksimal %d MB per file)', self::ZIP_MAX_FILE / 1048576));
            }
            $items[] = ['segments' => $segments, 'entry' => $entry];
        }

        // 2. Buang folder pembungkus tunggal.
        $stripped = null;
        if ($stripRoot && $items !== []) {
            $first = $items[0]['segments'][0];
            $single = true;
            foreach ($items as $item) {
                if ($item['segments'][0] !== $first || (count($item['segments']) === 1 && !$item['entry']['dir'])) {
                    $single = false;
                    break;
                }
            }
            if ($single) {
                $stripped = $first;
                $items = array_values(array_filter(array_map(static function (array $item): array {
                    array_shift($item['segments']);
                    return $item;
                }, $items), static fn (array $item): bool => $item['segments'] !== []));
            }
        }
        if ($items === []) {
            throw new HttpException(422, 'ZIP_EMPTY', 'ZIP kosong atau tidak berisi berkas yang bisa diekstrak');
        }
        $total = 0;
        foreach ($items as $item) {
            $total += $item['entry']['dir'] ? 0 : $item['entry']['size'];
        }
        if ($total > self::ZIP_MAX_TOTAL) {
            throw new HttpException(422, 'ZIP_TOO_LARGE', sprintf('Isi ZIP terlalu besar (maksimal %d MB setelah diekstrak)', self::ZIP_MAX_TOTAL / 1048576));
        }

        // 3. Cek bentrok sebelum menulis apa pun.
        if (!$overwrite) {
            $conflicts = [];
            foreach ($items as $item) {
                if ($item['entry']['dir']) {
                    continue;
                }
                $planned = $this->root . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, [...$destSegments, ...$item['segments']]);
                if (file_exists($planned) || is_link($planned)) {
                    $conflicts[] = implode('/', $item['segments']);
                }
            }
            if ($conflicts !== []) {
                throw new HttpException(409, 'EXTRACT_CONFLICT', count($conflicts) . ' file sudah ada di tujuan', [
                    'count' => count($conflicts),
                    'examples' => array_slice($conflicts, 0, 5),
                ]);
            }
        }

        // 4. Tulis.
        $destReal = $this->ensureDirs($destSegments, 'EXTRACT_FAILED');
        $files = $folders = $overwritten = $bytes = 0;
        foreach ($items as $item) {
            $entry = $item['entry'];
            $segments = $item['segments'];
            $leaf = $entry['dir'] ? null : array_pop($segments);
            $dir = $destReal;
            $blocked = false;
            foreach ($segments as $segment) {
                $next = $dir . DIRECTORY_SEPARATOR . $segment;
                if (is_link($next) || (file_exists($next) && !is_dir($next))) {
                    $blocked = true;
                    break;
                }
                if (!is_dir($next)) {
                    if (!@mkdir($next, 0770)) {
                        throw new HttpException(500, 'EXTRACT_FAILED', 'Gagal membuat folder (disk penuh?)');
                    }
                    $folders++;
                }
                $dir = $next;
            }
            $label = implode('/', $item['segments']);
            if ($blocked) {
                $skipped[] = "$label (bentrok dengan symlink/file)";
                continue;
            }
            if ($leaf === null) {
                continue;
            }
            $target = $dir . DIRECTORY_SEPARATOR . $leaf;
            if (is_link($target) || is_dir($target)) {
                $skipped[] = "$label (bentrok dengan symlink/folder)";
                continue;
            }
            if (file_exists($target)) {
                @unlink($target);
                $overwritten++;
            }
            $out = @fopen($target, 'xb');
            if ($out === false) {
                throw new HttpException(500, 'EXTRACT_FAILED', "Gagal menulis $label");
            }
            try {
                $reader->copyTo($entry, $out);
            } catch (\Throwable $e) {
                fclose($out);
                @unlink($target);
                throw $e instanceof HttpException
                    ? new HttpException($e->status, $e->errorCode, $e->getMessage() . " ($label)")
                    : $e;
            }
            fclose($out);
            @chmod($target, 0660);
            $files++;
            $bytes += $entry['size'];
        }

        return [
            'destination' => $relDest,
            'files' => $files,
            'folders' => $folders,
            'overwritten' => $overwritten,
            'bytes' => $bytes,
            'stripped' => $stripped,
            'skipped' => array_slice($skipped, 0, 10),
        ];
    }

    // ------------------------------------------------------------------ tempat sampah

    /**
     * Pindahkan file/folder ke tempat sampah (bisa dipulihkan). Mengembalikan id item sampah.
     */
    public function trash(string $relPath): string
    {
        if ($relPath === '') {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Folder utama tidak bisa dihapus');
        }
        $source = $this->existing($relPath);
        $trash = $this->trashDir(true);
        $id = date('Ymd\THis') . '_' . bin2hex(random_bytes(4));
        $dir = $trash . DIRECTORY_SEPARATOR . $id;
        $isDir = is_dir($source) && !is_link($source);
        $meta = [
            'name' => basename($source),
            'original_path' => $relPath,
            'type' => $isDir ? 'dir' : 'file',
            'size' => $isDir ? self::treeSize($source) : (int) @filesize($source),
            'deleted_at' => date('c'),
        ];
        if (!@mkdir($dir, 0770) || !@rename($source, $dir . DIRECTORY_SEPARATOR . 'item')) {
            @rmdir($dir);
            throw new HttpException(500, 'TRASH_FAILED', 'Gagal memindahkan ke tempat sampah');
        }
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'meta.json', json_encode($meta, JSON_UNESCAPED_SLASHES));
        return $id;
    }

    /** @return list<array<string, mixed>> isi tempat sampah, terbaru dulu */
    public function trashList(): array
    {
        $trash = $this->trashDir(false);
        $entries = [];
        foreach ($trash === null ? [] : (scandir($trash) ?: []) as $id) {
            $meta = preg_match(self::TRASH_ID, $id) === 1 ? $this->trashMeta($trash, $id) : null;
            if ($meta !== null) {
                $entries[] = ['id' => $id] + $meta;
            }
        }
        usort($entries, static fn (array $a, array $b): int => strcmp((string) $b['deleted_at'], (string) $a['deleted_at']));
        return $entries;
    }

    /** Pulihkan item ke lokasi asalnya (nama diberi akhiran bila sudah dipakai). Mengembalikan path hasil. */
    public function restore(string $id): string
    {
        $dir = $this->trashItem($id);
        $meta = $this->trashMeta(dirname($dir), $id) ?? throw new HttpException(404, 'TRASH_NOT_FOUND', 'Item tidak ada di tempat sampah');
        // meta.json bisa diubah pemilik akun; validasi ulang seperti input pengguna.
        try {
            $path = Validator::filePath($meta['original_path']);
        } catch (HttpException) {
            $path = '';
        }
        $segments = $path === '' ? [] : explode('/', $path);
        $name = (string) array_pop($segments);
        if ($name === '') {
            $name = 'dipulihkan-' . substr($id, -8);
        }
        $parent = $this->ensureDirs($segments);
        $target = $parent . DIRECTORY_SEPARATOR . $name;
        for ($i = 1; file_exists($target) || is_link($target); $i++) {
            $target = $parent . DIRECTORY_SEPARATOR . self::numbered($name, $i);
        }
        if (!@rename($dir . DIRECTORY_SEPARATOR . 'item', $target)) {
            throw new HttpException(500, 'RESTORE_FAILED', 'Gagal memulihkan item');
        }
        self::removeTree($dir);
        return ltrim(substr($target, strlen($this->root)), DIRECTORY_SEPARATOR);
    }

    /** Hapus permanen satu item sampah. */
    public function purge(string $id): void
    {
        self::removeTree($this->trashItem($id));
    }

    /** Kosongkan tempat sampah. Mengembalikan jumlah item. */
    public function emptyTrash(): int
    {
        $n = 0;
        foreach ($this->trashList() as $entry) {
            $this->purge((string) $entry['id']);
            $n++;
        }
        return $n;
    }

    /** Hapus item sampah yang lebih tua dari $days hari (jadwal harian). */
    public function purgeOlderThan(int $days): int
    {
        $limit = time() - $days * 86400;
        $n = 0;
        foreach ($this->trashList() as $entry) {
            $when = strtotime((string) $entry['deleted_at']);
            if ($when !== false && $when < $limit) {
                $this->purge((string) $entry['id']);
                $n++;
            }
        }
        return $n;
    }

    /** Folder tempat sampah (nyata, bukan symlink). Dibuat bila $create. */
    private function trashDir(bool $create): ?string
    {
        if (is_link($this->trashRoot)) {
            throw new HttpException(500, 'TRASH_UNAVAILABLE', 'Tempat sampah tidak valid');
        }
        if (!is_dir($this->trashRoot) && !($create && @mkdir($this->trashRoot, 0770))) {
            if ($create) {
                throw new HttpException(500, 'TRASH_UNAVAILABLE', 'Tempat sampah belum siap di server (jalankan install-panel.sh)');
            }
            return null;
        }
        $real = realpath($this->trashRoot);
        if ($real === false || $real !== dirname($this->root) . DIRECTORY_SEPARATOR . basename($this->trashRoot)) {
            throw new HttpException(500, 'TRASH_UNAVAILABLE', 'Tempat sampah tidak valid');
        }
        return $real;
    }

    /** Folder item sampah (harus ada dan bukan symlink). */
    private function trashItem(string $id): string
    {
        $trash = $this->trashDir(false);
        $dir = $trash === null ? '' : $trash . DIRECTORY_SEPARATOR . $id;
        if (preg_match(self::TRASH_ID, $id) !== 1 || !is_dir($dir) || is_link($dir)
            || !(file_exists($dir . '/item') || is_link($dir . '/item'))) {
            throw new HttpException(404, 'TRASH_NOT_FOUND', 'Item tidak ada di tempat sampah');
        }
        return $dir;
    }

    /** @return array{name: string, original_path: string, type: string, size: int, deleted_at: string}|null */
    private function trashMeta(string $trash, string $id): ?array
    {
        $dir = $trash . DIRECTORY_SEPARATOR . $id;
        if (!is_dir($dir) || is_link($dir) || !(file_exists($dir . '/item') || is_link($dir . '/item'))) {
            return null;
        }
        $meta = json_decode((string) @file_get_contents($dir . '/meta.json'), true);
        $meta = is_array($meta) ? $meta : [];
        $when = isset($meta['deleted_at']) && is_string($meta['deleted_at']) && strtotime($meta['deleted_at']) !== false
            ? $meta['deleted_at'] : date('c', (int) @filemtime($dir));
        return [
            'name' => is_string($meta['name'] ?? null) ? $meta['name'] : '(tanpa nama)',
            'original_path' => is_string($meta['original_path'] ?? null) ? $meta['original_path'] : '',
            'type' => ($meta['type'] ?? '') === 'dir' ? 'dir' : 'file',
            'size' => (int) ($meta['size'] ?? 0),
            'deleted_at' => $when,
        ];
    }

    /** Pastikan rantai folder ada di dalam root (dibuat bila hilang). */
    private function ensureDirs(array $segments, string $code = 'RESTORE_FAILED'): string
    {
        $dir = $this->root;
        foreach ($segments as $segment) {
            $next = $dir . DIRECTORY_SEPARATOR . $segment;
            if (!is_dir($next) && !@mkdir($next, 0770)) {
                throw new HttpException(500, $code, 'Gagal menyiapkan folder tujuan');
            }
            $real = realpath($next);
            if ($real === false || !$this->inside($real)) {
                throw new HttpException(422, $code, 'Lokasi tidak valid');
            }
            $dir = $real;
        }
        return $dir;
    }

    private static function numbered(string $name, int $n): string
    {
        $dot = strrpos($name, '.');
        return $dot === false || $dot === 0
            ? "$name ($n)"
            : substr($name, 0, $dot) . " ($n)" . substr($name, $dot);
    }

    private static function treeSize(string $dir): int
    {
        $size = 0;
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($items as $item) {
            $size += $item->isLink() ? 0 : (int) @$item->getSize();
        }
        return $size;
    }

    /** Hapus file / folder beserta isinya tanpa mengikuti symlink. */
    private static function removeTree(string $target): void
    {
        if (is_dir($target) && !is_link($target)) {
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
