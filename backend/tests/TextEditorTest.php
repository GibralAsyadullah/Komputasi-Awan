<?php

declare(strict_types=1);

namespace Tests;

use App\Http\HttpException;
use App\Provisioners\TenantFilesystem;
use PHPUnit\Framework\TestCase;

/** Editor teks di File Manager: baca/simpan/buat file, batas, deteksi bentrok, dan pengamanan path. */
final class TextEditorTest extends TestCase
{
    private string $base;
    private string $root;
    private TenantFilesystem $fs;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/minihost-edit-' . bin2hex(random_bytes(4));
        $this->root = "$this->base/public_html";
        mkdir($this->root, 0777, true);
        file_put_contents("$this->root/index.php", "<?php echo 'halo';\n");
        file_put_contents("$this->base/rahasia.txt", 'jangan terbaca');
        $this->fs = new TenantFilesystem($this->root);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->base)); // hanya di test
    }

    private function code(callable $fn): string
    {
        try {
            $fn();
        } catch (HttpException $e) {
            return $e->errorCode;
        }
        return 'OK';
    }

    public function testReadAndSaveExistingFile(): void
    {
        $r = $this->fs->readText('index.php');
        self::assertSame("<?php echo 'halo';\n", $r['content']);
        $w = $this->fs->writeText('index.php', "<?php echo 'baru';\n", $r['version'], false);
        self::assertSame("<?php echo 'baru';\n", file_get_contents("$this->root/index.php"));
        self::assertSame(strlen("<?php echo 'baru';\n"), $w['size']);
        self::assertNotSame('', $w['version']);
    }

    public function testSaveDetectsChangeMadeElsewhere(): void
    {
        $r = $this->fs->readText('index.php');
        file_put_contents("$this->root/index.php", 'diubah dari tempat lain, lebih panjang');
        self::assertSame('FILE_CHANGED', $this->code(fn () => $this->fs->writeText('index.php', 'timpa', $r['version'], false)));
        self::assertSame('diubah dari tempat lain, lebih panjang', file_get_contents("$this->root/index.php"));
    }

    public function testCreateNewFileInSubfolderButNeverOverwrites(): void
    {
        mkdir("$this->root/blog");
        $this->fs->writeText('blog/halo.html', '<h1>Halo</h1>', null, true);
        self::assertSame('<h1>Halo</h1>', file_get_contents("$this->root/blog/halo.html"));
        self::assertSame('FILE_EXISTS', $this->code(fn () => $this->fs->writeText('blog/halo.html', 'x', null, true)));
        self::assertSame('FILE_EXISTS', $this->code(fn () => $this->fs->writeText('index.php', 'x', null, true)));
    }

    public function testRejectsBinaryOversizeAndInvalidUtf8(): void
    {
        file_put_contents("$this->root/gambar.png", "\x89PNG\r\n\x1a\n\0\0\0");
        file_put_contents("$this->root/besar.txt", str_repeat('a', TenantFilesystem::EDIT_MAX + 1));
        self::assertSame('NOT_TEXT', $this->code(fn () => $this->fs->readText('gambar.png')));
        self::assertSame('FILE_TOO_LARGE', $this->code(fn () => $this->fs->readText('besar.txt')));
        self::assertSame('NOT_TEXT', $this->code(fn () => $this->fs->writeText('index.php', "a\0b", null, false)));
        self::assertSame('NOT_TEXT', $this->code(fn () => $this->fs->writeText('index.php', "\xff\xfe", null, false)));
        self::assertSame('FILE_TOO_LARGE', $this->code(fn () => $this->fs->writeText('index.php', str_repeat('a', TenantFilesystem::EDIT_MAX + 1), null, false)));
        self::assertSame("<?php echo 'halo';\n", file_get_contents("$this->root/index.php"), 'file asli tidak rusak');
    }

    public function testCannotEscapeRootOrWriteThroughOutsideSymlink(): void
    {
        symlink($this->base, "$this->root/keluar");
        self::assertSame('FILE_NOT_FOUND', $this->code(fn () => $this->fs->readText('keluar/rahasia.txt')));
        self::assertSame('FILE_NOT_FOUND', $this->code(fn () => $this->fs->writeText('keluar/rahasia.txt', 'HACK', null, false)));
        self::assertSame('jangan terbaca', file_get_contents("$this->base/rahasia.txt"));
        self::assertSame('FILE_NOT_FOUND', $this->code(fn () => $this->fs->writeText('keluar/baru.txt', 'HACK', null, true)));
        self::assertFileDoesNotExist("$this->base/baru.txt");
    }

    public function testDirectoryAndInvalidNames(): void
    {
        mkdir("$this->root/folder");
        self::assertSame('NOT_A_FILE', $this->code(fn () => $this->fs->readText('folder')));
        self::assertSame('NOT_A_FILE', $this->code(fn () => $this->fs->writeText('folder', 'x', null, false)));
        self::assertSame('VALIDATION_ERROR', $this->code(fn () => $this->fs->writeText('a/b c?.txt', 'x', null, true)));
    }
}
