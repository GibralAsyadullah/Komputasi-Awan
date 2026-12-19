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

    public function testTrashAndRestore(): void
    {
        $fs = new TenantFilesystem($this->root);
        $fs->mkdir('', 'blog');
        file_put_contents("$this->root/blog/post.txt", 'isi');

        $id = $fs->trash('blog');
        self::assertFileDoesNotExist("$this->root/blog");
        self::assertDirectoryExists("$this->base/.trash/$id", 'tempat sampah di luar public_html');
        $list = $fs->trashList();
        self::assertCount(1, $list);
        self::assertSame(['blog', 'blog', 'dir', 3], [$list[0]['name'], $list[0]['original_path'], $list[0]['type'], $list[0]['size']]);

        self::assertSame('blog', $fs->restore($id));
        self::assertSame('isi', file_get_contents("$this->root/blog/post.txt"));
        self::assertSame([], $fs->trashList());
        self::assertDirectoryDoesNotExist("$this->base/.trash/$id");
    }

    public function testRestoreDoesNotOverwriteAndRecreatesParent(): void
    {
        $fs = new TenantFilesystem($this->root);
        $fs->mkdir('', 'a');
        file_put_contents("$this->root/a/f.txt", 'lama');
        $id = $fs->trash('a/f.txt');
        $fs->delete('a');                      // folder asal dihapus permanen
        self::assertSame('a/f.txt', $fs->restore($id), 'folder asal dibuat lagi');

        $id = $fs->trash('a/f.txt');
        file_put_contents("$this->root/a/f.txt", 'baru');
        self::assertSame('a/f (1).txt', $fs->restore($id), 'nama bentrok → diberi nomor');
        self::assertSame('baru', file_get_contents("$this->root/a/f.txt"));
        self::assertSame('lama', file_get_contents("$this->root/a/f (1).txt"));
    }

    public function testPurgeAndEmptyAndExpire(): void
    {
        $fs = new TenantFilesystem($this->root);
        file_put_contents("$this->root/x.txt", '1');
        file_put_contents("$this->root/y.txt", '2');
        file_put_contents("$this->root/z.txt", '3');
        $x = $fs->trash('x.txt');
        $fs->trash('y.txt');
        $z = $fs->trash('z.txt');

        $fs->purge($x);
        self::assertCount(2, $fs->trashList());

        // z dibuat "lama": ubah tanggal hapus di meta.json
        $meta = "$this->base/.trash/$z/meta.json";
        file_put_contents($meta, str_replace(date('Y'), '2001', (string) file_get_contents($meta)));
        self::assertSame(1, $fs->purgeOlderThan(30));
        self::assertCount(1, $fs->trashList());

        self::assertSame(1, $fs->emptyTrash());
        self::assertSame([], $fs->trashList());
    }

    public function testTrashIdIsValidatedAndRootProtected(): void
    {
        $fs = new TenantFilesystem($this->root);
        foreach (['../x', '..', '20260101T000000_zzzzzzzz', 'abc'] as $bad) {
            try {
                $fs->restore($bad);
                self::fail("harus ditolak: $bad");
            } catch (HttpException $e) {
                self::assertSame(404, $e->status);
            }
        }
        $this->expectException(HttpException::class);
        $fs->trash('');
    }

    public function testTrashRejectsSymlinkedTrashFolder(): void
    {
        $other = "$this->base/lain";
        mkdir($other);
        symlink($other, "$this->base/.trash");
        $fs = new TenantFilesystem($this->root);
        $this->expectException(HttpException::class);
        $fs->trash('index.php');
    }

    public function testTamperedMetaCannotRestoreOutsideRoot(): void
    {
        $fs = new TenantFilesystem($this->root);
        file_put_contents("$this->root/a.txt", 'a');
        $id = $fs->trash('a.txt');
        file_put_contents("$this->base/.trash/$id/meta.json", json_encode(['name' => 'a.txt', 'original_path' => '../../etc/a.txt', 'type' => 'file', 'size' => 1, 'deleted_at' => date('c')]));
        $path = $fs->restore($id);
        self::assertSame('dipulihkan-' . substr($id, -8), $path, 'path rusak → dipulihkan di akar public_html');
        self::assertFileExists("$this->root/$path");
    }
}
