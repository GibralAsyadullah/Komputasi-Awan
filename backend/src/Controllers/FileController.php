<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Database;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Provisioners\ProvisionerFactory;
use App\Services\FileService;
use App\Services\TenantService;
use App\Support\ProvisioningLogger;
use App\Support\Validator;

/** File manager public_html tenant + tempat sampah. */
final class FileController
{
    private function service(Request $request): FileService
    {
        $pdo = Database::connection();
        $tenant = TenantService::findById($pdo, $request->intParam('id'));
        return new FileService(
            ProvisionerFactory::files($tenant['slug']),
            new ProvisioningLogger($pdo),
            (int) $request->user['id'],
            (int) $tenant['id'],
        );
    }

    /** GET /tenants/{id}/files?path= */
    public function index(Request $request): Response
    {
        $path = Validator::filePath($request->query['path'] ?? '');
        return Response::json(['data' => $this->service($request)->list($path)]);
    }

    /** GET /tenants/{id}/files/backup — unduh seluruh public_html sebagai ZIP (maks 1 kali per 2 menit per layanan). */
    public function backup(Request $request): Response
    {
        $pdo = Database::connection();
        $tenant = TenantService::findById($pdo, $request->intParam('id'));
        $recent = $pdo->prepare("SELECT COUNT(*) FROM provisioning_logs WHERE tenant_id = ? AND action = 'file.backup' AND status = 'success' AND created_at >= ?");
        $recent->execute([$tenant['id'], date('Y-m-d H:i:s', time() - 120)]);
        if ((int) $recent->fetchColumn() > 0) {
            throw new HttpException(429, 'TOO_MANY_REQUESTS', 'Cadangan baru saja dibuat. Tunggu 2 menit sebelum mengunduh lagi.');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'cpbk');
        if ($tmp === false) {
            throw new HttpException(500, 'BACKUP_FAILED', 'Tidak bisa membuat berkas sementara');
        }
        try {
            $this->service($request)->backup($tmp);
        } catch (\Throwable $e) {
            @unlink($tmp);
            throw $e;
        }
        Response::afterSend(static function () use ($tmp): void {
            @unlink($tmp);
        });
        return Response::download($tmp, sprintf('%s-website-%s.zip', $tenant['slug'], date('Ymd-Hi')));
    }

    /** GET /tenants/{id}/files/download?path= */
    public function download(Request $request): Response
    {
        $path = Validator::filePath($request->query['path'] ?? '');
        $file = $this->service($request)->fileForDownload($path);
        return Response::download($file, basename($path));
    }

    /** POST /tenants/{id}/files/upload  (multipart: path, file, overwrite) */
    public function upload(Request $request): Response
    {
        $dir = Validator::filePath($request->input('path', ''));
        $file = $request->files['file'] ?? null;
        if (!is_array($file) || is_array($file['name'] ?? null)) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Kirim satu file dengan nama field "file"', ['field' => 'file']);
        }
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $message = match ($file['error'] ?? null) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'File terlalu besar (batas upload_max_filesize di php.ini)',
                UPLOAD_ERR_NO_FILE => 'Tidak ada file yang dikirim',
                default => 'Upload gagal (kode ' . (string) ($file['error'] ?? '?') . ')',
            };
            throw new HttpException(422, 'UPLOAD_FAILED', $message, ['field' => 'file']);
        }
        $result = $this->service($request)->upload(
            $dir,
            (string) $file['name'],
            (string) $file['tmp_name'],
            Validator::bool($request->input('overwrite')),
        );
        return Response::json(['data' => $result], 201);
    }

    /** POST /tenants/{id}/files/extract  {path, folder?, overwrite?, strip_root?, delete_zip?} */
    public function extract(Request $request): Response
    {
        $zip = Validator::filePath($request->input('path', ''));
        if ($zip === '') {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Pilih file ZIP yang akan diekstrak', ['field' => 'path']);
        }
        // Tujuan bawaan: folder tempat ZIP berada.
        $folder = $request->input('folder');
        $dest = $folder === null || $folder === ''
            ? (str_contains($zip, '/') ? substr($zip, 0, (int) strrpos($zip, '/')) : '')
            : Validator::filePath($folder, 'folder');
        $result = $this->service($request)->extract(
            $zip,
            $dest,
            Validator::bool($request->input('overwrite')),
            Validator::bool($request->input('strip_root'), true),
            Validator::bool($request->input('delete_zip')),
        );
        return Response::json(['data' => $result]);
    }

    /** GET /tenants/{id}/files/content?path= — isi file teks untuk editor (maks 1 MB). */
    public function content(Request $request): Response
    {
        $path = Validator::filePath($request->query['path'] ?? '');
        if ($path === '') {
            throw new HttpException(422, 'VALIDATION_ERROR', 'path wajib diisi', ['field' => 'path']);
        }
        return Response::json(['data' => $this->service($request)->readText($path)]);
    }

    /** PUT /tenants/{id}/files/content  {path, content, version?, create?} */
    public function saveContent(Request $request): Response
    {
        $path = Validator::filePath($request->input('path', ''));
        $content = $request->input('content');
        if (!is_string($content)) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'content harus berupa teks', ['field' => 'content']);
        }
        $version = $request->input('version');
        $result = $this->service($request)->writeText(
            $path,
            $content,
            is_string($version) && $version !== '' ? $version : null,
            Validator::bool($request->input('create')),
        );
        return Response::json(['data' => $result]);
    }

    /** POST /tenants/{id}/files/mkdir  {path, name} */
    public function mkdir(Request $request): Response
    {
        $dir = Validator::filePath($request->input('path', ''));
        $path = $this->service($request)->mkdir($dir, (string) $request->input('name', ''));
        return Response::json(['data' => ['path' => $path]], 201);
    }

    /** POST /tenants/{id}/files/rename  {path, new_name} */
    public function rename(Request $request): Response
    {
        $path = Validator::filePath($request->input('path', ''));
        $newPath = $this->service($request)->rename($path, (string) $request->input('new_name', ''));
        return Response::json(['data' => ['path' => $newPath]]);
    }

    /** DELETE /tenants/{id}/files?path=  → dipindah ke tempat sampah */
    public function destroy(Request $request): Response
    {
        $path = Validator::filePath($request->query['path'] ?? '');
        $this->service($request)->delete($path);
        return Response::noContent();
    }

    /** GET /tenants/{id}/trash */
    public function trash(Request $request): Response
    {
        return Response::json(['data' => $this->service($request)->trash()]);
    }

    /** POST /tenants/{id}/trash/{item}/restore */
    public function restore(Request $request): Response
    {
        $path = $this->service($request)->restore($request->param('item'));
        return Response::json(['data' => ['path' => $path]]);
    }

    /** DELETE /tenants/{id}/trash/{item}  (permanen) */
    public function purge(Request $request): Response
    {
        $this->service($request)->purge($request->param('item'));
        return Response::noContent();
    }

    /** DELETE /tenants/{id}/trash  (kosongkan) */
    public function emptyTrash(Request $request): Response
    {
        return Response::json(['data' => ['removed' => $this->service($request)->emptyTrash()]]);
    }
}
