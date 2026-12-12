<?php

declare(strict_types=1);

namespace Tests;

use App\Http\HttpException;
use App\Provisioners\TenantFilesystem;
use App\Support\Validator;
use PHPUnit\Framework\TestCase;

final class TenantFilesystemTest extends TestCase
{
    private string $base;
    private string $root;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/minihost-fs-' . bin2hex(random_bytes(4));
        $this->root = "$this->base/public_html";
        mkdir($this->root, 0777, true);
        file_put_contents("$this->root/index.php", '<?php echo 1;');
        file_put_contents("$this->base/rahasia.txt", 'jangan terbaca');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->base)); // hanya di test
    }

    public function testListMkdirRenameDelete(): void
    {
        $fs = new TenantFilesystem($this->root);
        self::assertSame('blog', $fs->mkdir('', 'blog'));
        self::assertSame('v2', $fs->rename('blog', 'v2'));

        $names = array_column($fs->list('')['entries'], 'name');
        self::assertSame(['v2', 'index.php'], $names, 'folder tampil lebih dulu');

        $fs->delete('v2');
        self::assertSame(['index.php'], array_column($fs->list('')['entries'], 'name'));
    }

    public function testCannotEscapeRootWithSymlink(): void
    {
        symlink($this->base, "$this->root/keluar");
        $fs = new TenantFilesystem($this->root);
        $this->expectException(HttpException::class);
        $fs->fileForDownload('keluar/rahasia.txt');
    }

    public function testCannotDeleteRoot(): void
    {
        $this->expectException(HttpException::class);
        (new TenantFilesystem($this->root))->delete('');
    }

    public function testFilePathValidation(): void
    {
        self::assertSame('blog/index.php', Validator::filePath('/blog/index.php'));
        self::assertSame('', Validator::filePath(''));
        foreach (['../etc', 'blog/../..', 'a/./b', "a\0b", 'a\\b'] as $bad) {
            try {
                Validator::filePath($bad);
                self::fail("harus ditolak: $bad");
            } catch (HttpException $e) {
                self::assertSame(422, $e->status);
            }
        }
    }
}
