<?php

declare(strict_types=1);

namespace Tests;

use App\Http\HttpException;
use App\Provisioners\TenantFilesystem;
use PHPUnit\Framework\TestCase;

/** Ekstrak ZIP di file manager: jalur normal + serangan (zip slip, symlink, bomb, rusak). */
final class ZipExtractTest extends TestCase
{
    private string $base;
    private string $root;
    private TenantFilesystem $fs;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/minihost-zip-' . bin2hex(random_bytes(4));
        $this->root = "$this->base/public_html";
        mkdir($this->root, 0777, true);
        file_put_contents("$this->base/rahasia.txt", 'jangan tertimpa');
        $this->fs = new TenantFilesystem($this->root);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->base)); // hanya di test
    }

    /**
     * Pembuat ZIP minimal (tanpa ekstensi zip): name => isi; nama berakhiran "/" = folder.
     *
     * @param array<string, string> $files
     * @param array<string, int> $unixModes name => mode unix (mis. 0120777 untuk symlink)
     */
    private function zip(array $files, array $unixModes = [], int $method = 8, ?int $forcedSize = null): string
    {
        $data = '';
        $cd = '';
        $n = 0;
        foreach ($files as $name => $content) {
            $isDir = str_ends_with($name, '/');
            $raw = $isDir ? '' : $content;
            $comp = $method === 8 ? gzdeflate($raw) : $raw;
            $crc = crc32($raw);
            $size = $forcedSize ?? strlen($raw);
            $offset = strlen($data);
            $local = "PK\x03\x04" . pack('vvvvvVVVvv', 20, 0, $method, 0, 0x21, $crc, strlen($comp), $size, strlen($name), 0);
            $data .= $local . $name . $comp;
            $mode = $unixModes[$name] ?? ($isDir ? 040755 : 0100644);
            $cd .= "PK\x01\x02" . pack('vvvvvvVVVvvvvvVV', (3 << 8) | 20, 20, 0, $method, 0, 0x21, $crc, strlen($comp), $size,
                strlen($name), 0, 0, 0, 0, $mode << 16, $offset) . $name;
            $n++;
        }
        $end = "PK\x05\x06" . pack('vvvvVVv', 0, 0, $n, $n, strlen($cd), strlen($data), 0);
        $path = "$this->root/paket.zip";
        file_put_contents($path, $data . $cd . $end);
        return 'paket.zip';
    }

    private function tree(string $dir = ''): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root . ($dir ? "/$dir" : ''), \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile()) {
                $out[] = ltrim(substr($f->getPathname(), strlen($this->root)), '/');
            }
        }
        sort($out);
        return $out;
    }

    public function testExtractsFilesAndFoldersDeflateAndStored(): void
    {
        foreach ([8, 0] as $method) {
            $zip = $this->zip(['index.php' => '<?php echo 1;', 'css/' => '', 'css/style.css' => str_repeat('a{}', 500), '.htaccess' => 'x'], [], $method);
            $r = $this->fs->extract($zip, '', false);
            self::assertSame(3, $r['files'], "metode $method");
            self::assertSame(1, $r['folders']);
            self::assertSame(str_repeat('a{}', 500), file_get_contents("$this->root/css/style.css"));
            self::assertSame(['.htaccess', 'css/style.css', 'index.php', 'paket.zip'], $this->tree());
            $this->setUp();
        }
    }

    public function testStripsSingleWrapperFolder(): void
    {
        $zip = $this->zip(['proyek/' => '', 'proyek/index.php' => 'a', 'proyek/app/' => '', 'proyek/app/x.php' => 'b']);
        $r = $this->fs->extract($zip, 'situs', false);
        self::assertSame('proyek', $r['stripped']);
        self::assertSame(['paket.zip', 'situs/app/x.php', 'situs/index.php'], $this->tree());
    }

    public function testKeepsWrapperWhenAskedOrMixed(): void
    {
        $zip = $this->zip(['proyek/index.php' => 'a']);
        $this->fs->extract($zip, '', false, false);
        self::assertFileExists("$this->root/proyek/index.php");

        $this->setUp();
        $zip = $this->zip(['proyek/a.php' => 'a', 'lain.txt' => 'b']);
        $r = $this->fs->extract($zip, '', false);
        self::assertNull($r['stripped']);
        self::assertFileExists("$this->root/proyek/a.php");
    }

    public function testZipSlipAndAbsolutePathsAreSkipped(): void
    {
        $zip = $this->zip(['../../rahasia.txt' => 'HACK', '/etc/passwd' => 'HACK', 'a/../../b.txt' => 'HACK', 'ok.txt' => 'baik']);
        $r = $this->fs->extract($zip, '', false);
        self::assertSame(1, $r['files']);
        self::assertCount(3, $r['skipped']);
        self::assertSame('jangan tertimpa', file_get_contents("$this->base/rahasia.txt"));
        self::assertSame(['ok.txt', 'paket.zip'], $this->tree());
    }

    public function testBackslashTraversalIsSkipped(): void
    {
        $zip = $this->zip(['..\\..\\rahasia.txt' => 'HACK', 'ok.txt' => 'baik']);
        $r = $this->fs->extract($zip, '', false);
        self::assertSame(1, $r['files']);
        self::assertSame('jangan tertimpa', file_get_contents("$this->base/rahasia.txt"));
    }

    public function testSymlinkEntriesAreSkipped(): void
    {
        $zip = $this->zip(['tautan' => '/etc', 'ok.txt' => 'baik'], ['tautan' => 0120777]);
        $r = $this->fs->extract($zip, '', false);
        self::assertSame(1, $r['files']);
        self::assertFalse(file_exists("$this->root/tautan") || is_link("$this->root/tautan"));
    }

    public function testDoesNotWriteThroughExistingSymlink(): void
    {
        symlink($this->base, "$this->root/keluar");
        $zip = $this->zip(['keluar/rahasia.txt' => 'HACK', 'ok.txt' => 'baik']);
        // Tanpa timpa: terdeteksi bentrok. Dengan timpa: entri lewat symlink dilewati, bukan ditulis.
        try {
            $this->fs->extract($zip, '', false, false);
            self::fail('seharusnya bentrok');
        } catch (HttpException $e) {
            self::assertSame('EXTRACT_CONFLICT', $e->errorCode);
        }
        $r = $this->fs->extract($zip, '', true, false);
        self::assertSame('jangan tertimpa', file_get_contents("$this->base/rahasia.txt"));
        self::assertSame(1, $r['files']);
        self::assertNotEmpty($r['skipped']);
    }

    public function testConflictRequiresOverwriteAndWritesNothing(): void
    {
        file_put_contents("$this->root/index.php", 'lama');
        $zip = $this->zip(['index.php' => 'baru', 'b.php' => 'x']);
        try {
            $this->fs->extract($zip, '', false);
            self::fail('seharusnya bentrok');
        } catch (HttpException $e) {
            self::assertSame('EXTRACT_CONFLICT', $e->errorCode);
            self::assertSame(409, $e->status);
            self::assertSame(1, $e->details['count']);
        }
        self::assertSame('lama', file_get_contents("$this->root/index.php"));
        self::assertFileDoesNotExist("$this->root/b.php");

        $r = $this->fs->extract($zip, '', true);
        self::assertSame(1, $r['overwritten']);
        self::assertSame('baru', file_get_contents("$this->root/index.php"));
    }

    public function testRejectsCorruptSizeAndCrc(): void
    {
        $zip = $this->zip(['a.txt' => 'isi'], [], 8, 999); // ukuran tertulis tidak cocok
        try {
            $this->fs->extract($zip, '', false);
            self::fail('seharusnya gagal');
        } catch (HttpException $e) {
            self::assertSame('ZIP_CORRUPT', $e->errorCode);
        }
        self::assertFileDoesNotExist("$this->root/a.txt", 'file setengah jadi dihapus');
    }

    public function testRejectsDecompressionBomb(): void
    {
        // Ukuran tertulis kecil, tetapi data sebenarnya besar => dihentikan di tengah jalan.
        $zip = $this->zip(['bom.txt' => str_repeat('A', 5_000_000)], [], 8, 1000);
        $this->expectException(HttpException::class);
        $this->fs->extract($zip, '', false);
    }

    public function testAcceptsProjectSizedZipButRejectsAboveLimit(): void
    {
        $files = [];
        for ($i = 0; $i < 12000; $i++) {   // di atas batas lama (10.000), mis. proyek Laravel + Filament
            $files["vendor/p$i.php"] = '';
        }
        $res = $this->fs->extract($this->zip($files, [], 0), 'ok', false);
        self::assertSame(12000, $res['files']);
        clearstatcache();   // ZIP kedua memakai nama berkas yang sama dalam satu proses

        $tooMany = [];
        for ($i = 0; $i <= \App\Provisioners\ZipReader::MAX_ENTRIES; $i++) {
            $tooMany["x/f$i"] = '';
        }
        try {
            $this->fs->extract($this->zip($tooMany, [], 0), 'no', false);
            self::fail('seharusnya ditolak');
        } catch (HttpException $e) {
            self::assertSame("ZIP_TOO_MANY", $e->errorCode, $e->getMessage());
        }
    }

    public function testRejectsTooLargeDeclaredTotal(): void
    {
        $zip = $this->zip(['besar.bin' => 'x'], [], 8, TenantFilesystem::ZIP_MAX_FILE + 1);
        try {
            $this->fs->extract($zip, '', false);
            self::fail('seharusnya ditolak');
        } catch (HttpException $e) {
            self::assertSame('ZIP_TOO_LARGE', $e->errorCode);
        }
    }

    public function testRejectsNonZipAndWrongExtension(): void
    {
        file_put_contents("$this->root/palsu.zip", 'bukan zip');
        file_put_contents("$this->root/a.txt", 'x');
        foreach (['palsu.zip' => 'ZIP_INVALID', 'a.txt' => 'NOT_A_ZIP'] as $file => $code) {
            try {
                $this->fs->extract($file, '', false);
                self::fail("$file harus ditolak");
            } catch (HttpException $e) {
                self::assertSame($code, $e->errorCode);
            }
        }
    }

    public function testEncryptedZipIsRejected(): void
    {
        $zip = $this->zip(['a.txt' => 'isi']);
        $raw = (string) file_get_contents("$this->root/$zip");
        $cd = strpos($raw, "PK\x01\x02");
        $raw[$cd + 8] = "\x01"; // flag bit 0 = terenkripsi
        file_put_contents("$this->root/$zip", $raw);
        try {
            $this->fs->extract($zip, '', false);
            self::fail('seharusnya ditolak');
        } catch (HttpException $e) {
            self::assertSame('ZIP_ENCRYPTED', $e->errorCode);
        }
    }

    public function testIgnoresMacJunkAndEmptyResultFails(): void
    {
        $zip = $this->zip(['__MACOSX/._a' => 'x', '.DS_Store' => 'x']);
        $this->expectException(HttpException::class);
        $this->fs->extract($zip, '', false);
    }
}
