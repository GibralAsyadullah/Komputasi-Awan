<?php

declare(strict_types=1);

namespace Tests;

use App\Http\HttpException;
use App\Provisioners\TenantFilesystem;
use PHPUnit\Framework\TestCase;

final class BackupZipTest extends TestCase
{
    private string $base;
    private string $root;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/minihost-bk-' . bin2hex(random_bytes(4));
        $this->root = "$this->base/public_html";
        mkdir("$this->root/css", 0777, true);
        mkdir("$this->root/kosong", 0777, true);
        file_put_contents("$this->root/index.php", '<?php echo 1;');
        file_put_contents("$this->root/css/app.css", 'body{}');
        file_put_contents("$this->base/rahasia.txt", 'jangan ikut');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->base)); // hanya di test
    }

    /** @return list<string> */
    private function names(string $zipPath): array
    {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($zipPath));
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string) $zip->getNameIndex($i);
        }
        $zip->close();
        sort($names);
        return $names;
    }

    public function testZipContainsWebsiteFilesAndFolders(): void
    {
        $dest = "$this->base/out.zip";
        $r = (new TenantFilesystem($this->root))->backupZip($dest);
        self::assertSame(['css/', 'css/app.css', 'index.php', 'kosong/'], $this->names($dest));
        self::assertSame(2, $r['files']);
        self::assertSame(0, $r['skipped']);
        $zip = new \ZipArchive();
        $zip->open($dest);
        self::assertSame('<?php echo 1;', $zip->getFromName('index.php'), 'isi berkas utuh');
    }

    public function testSymlinksAreSkippedAndNeverFollowedOutOfRoot(): void
    {
        symlink("$this->base/rahasia.txt", "$this->root/tautan.txt");
        symlink($this->base, "$this->root/keluar");
        $dest = "$this->base/out.zip";
        $r = (new TenantFilesystem($this->root))->backupZip($dest);
        self::assertSame(['css/', 'css/app.css', 'index.php', 'kosong/'], $this->names($dest));
        self::assertSame(2, $r['skipped']);
        $zip = new \ZipArchive();
        $zip->open($dest);
        self::assertFalse($zip->locateName('rahasia.txt'), 'berkas di luar public_html tidak boleh ikut');
    }

    public function testManySmallFilesWithinLimitsAreIncluded(): void
    {
        $dest = "$this->base/out.zip";
        for ($i = 0; $i < 3; $i++) {
            file_put_contents("$this->root/f$i.txt", 'x');
        }
        $r = (new TenantFilesystem($this->root))->backupZip($dest);
        self::assertSame(5, $r['files']);
        self::assertFileExists($dest);
    }

    public function testEmptyWebsiteStillProducesValidZip(): void
    {
        $empty = "$this->base/kosong-total";
        mkdir($empty);
        $dest = "$this->base/e.zip";
        try {
            $r = (new TenantFilesystem($empty))->backupZip($dest);
            self::assertSame(0, $r['files']);
            self::assertSame(['KOSONG.txt'], $this->names($dest), 'ZIP kosong tetap valid dan bisa dibuka');
        } catch (HttpException $e) {
            self::fail('situs kosong seharusnya tetap bisa dicadangkan: ' . $e->getMessage());
        }
    }
}
