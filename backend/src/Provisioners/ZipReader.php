<?php

declare(strict_types=1);

namespace App\Provisioners;

use App\Http\HttpException;

/**
 * Pembaca ZIP murni PHP (hanya butuh ekstensi zlib) untuk fitur "Ekstrak ZIP" di file manager.
 *
 * Sengaja tidak memakai ZipArchive: tidak perlu ekstensi tambahan di lsphp, dan isi
 * diekstrak lewat aliran dengan batas ukuran sehingga "zip bomb" tidak bisa menghabiskan disk/memori.
 * Hanya metode 0 (stored) dan 8 (deflate); ZIP64 dan ZIP terenkripsi ditolak.
 */
final class ZipReader
{
    public const MAX_ENTRIES = 40000;   // Laravel + Filament ≈ 17.000; di bawah 65.535 (batas ZIP biasa, tanpa ZIP64)
    private const CHUNK = 16384;

    /** @var resource */
    private $fh;
    private int $size;
    /** @var list<array{name: string, dir: bool, size: int, csize: int, method: int, crc: int, offset: int, symlink: bool}> */
    private array $entries = [];

    public function __construct(string $path)
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            throw new HttpException(422, 'ZIP_INVALID', 'File ZIP tidak bisa dibuka');
        }
        $this->fh = $fh;
        $this->size = (int) filesize($path);
        $this->parse();
    }

    public function __destruct()
    {
        if (is_resource($this->fh)) {
            fclose($this->fh);
        }
    }

    /** @return list<array{name: string, dir: bool, size: int, csize: int, method: int, crc: int, offset: int, symlink: bool}> */
    public function entries(): array
    {
        return $this->entries;
    }

    /**
     * Tulis isi satu entri ke $out. Gagal bila data rusak, melebihi ukuran yang tertulis, atau CRC tidak cocok.
     *
     * @param array{name: string, dir: bool, size: int, csize: int, method: int, crc: int, offset: int, symlink: bool} $entry
     * @param resource $out
     */
    public function copyTo(array $entry, $out): void
    {
        if (!function_exists('inflate_init') && $entry['method'] === 8) {
            throw new HttpException(500, 'EXTRACT_UNAVAILABLE', 'Ekstensi zlib PHP belum aktif di server');
        }
        fseek($this->fh, $entry['offset']);
        $head = (string) fread($this->fh, 30);
        if (strlen($head) !== 30 || !str_starts_with($head, "PK\x03\x04")) {
            throw new HttpException(422, 'ZIP_CORRUPT', 'File ZIP rusak (header lokal tidak valid)');
        }
        $h = unpack('vnlen/velen', substr($head, 26, 4));
        fseek($this->fh, $entry['offset'] + 30 + $h['nlen'] + $h['elen']);

        $inflate = $entry['method'] === 8 ? inflate_init(ZLIB_ENCODING_RAW) : null;
        $hash = hash_init('crc32b');
        $remaining = $entry['csize'];
        $written = 0;
        while ($remaining > 0) {
            $chunk = fread($this->fh, min(self::CHUNK, $remaining));
            if ($chunk === false || $chunk === '') {
                throw new HttpException(422, 'ZIP_CORRUPT', 'File ZIP terpotong atau rusak');
            }
            $remaining -= strlen($chunk);
            $data = $inflate === null ? $chunk : @inflate_add($inflate, $chunk, ZLIB_SYNC_FLUSH);
            if ($data === false) {
                throw new HttpException(422, 'ZIP_CORRUPT', 'Data terkompresi dalam ZIP rusak');
            }
            $written += strlen($data);
            if ($written > $entry['size']) {
                throw new HttpException(422, 'ZIP_CORRUPT', 'Isi ZIP lebih besar dari ukuran yang tertulis');
            }
            hash_update($hash, $data);
            if ($data !== '' && fwrite($out, $data) !== strlen($data)) {
                throw new HttpException(500, 'EXTRACT_FAILED', 'Gagal menulis file (disk penuh?)');
            }
        }
        if ($inflate !== null) {
            $data = @inflate_add($inflate, '', ZLIB_FINISH);
            if ($data === false) {
                throw new HttpException(422, 'ZIP_CORRUPT', 'Data terkompresi dalam ZIP rusak');
            }
            $written += strlen($data);
            if ($written > $entry['size']) {
                throw new HttpException(422, 'ZIP_CORRUPT', 'Isi ZIP lebih besar dari ukuran yang tertulis');
            }
            hash_update($hash, $data);
            if ($data !== '' && fwrite($out, $data) !== strlen($data)) {
                throw new HttpException(500, 'EXTRACT_FAILED', 'Gagal menulis file (disk penuh?)');
            }
        }
        if ($written !== $entry['size'] || hexdec(hash_final($hash)) !== $entry['crc']) {
            throw new HttpException(422, 'ZIP_CORRUPT', 'File ZIP rusak (ukuran/CRC tidak cocok)');
        }
    }

    private function parse(): void
    {
        $tailLen = (int) min($this->size, 65557);
        fseek($this->fh, $this->size - $tailLen);
        $tail = (string) fread($this->fh, $tailLen);
        $pos = strrpos($tail, "PK\x05\x06");
        if ($pos === false || strlen($tail) < $pos + 22) {
            throw new HttpException(422, 'ZIP_INVALID', 'Bukan file ZIP yang valid');
        }
        $e = unpack('vdisk/vcddisk/ventd/ventries/Vcdsize/Vcdoff', substr($tail, $pos + 4, 16));
        if ($e['entries'] === 0xFFFF || $e['cdoff'] === 0xFFFFFFFF || $e['cdsize'] === 0xFFFFFFFF) {
            throw new HttpException(422, 'ZIP_UNSUPPORTED', 'ZIP64 (arsip sangat besar) belum didukung');
        }
        if ($e['disk'] !== 0 || $e['cddisk'] !== 0) {
            throw new HttpException(422, 'ZIP_UNSUPPORTED', 'ZIP terbagi beberapa bagian tidak didukung');
        }
        if ($e['entries'] > self::MAX_ENTRIES) {
            throw new HttpException(422, 'ZIP_TOO_MANY', sprintf('ZIP berisi terlalu banyak berkas (maksimal %d)', self::MAX_ENTRIES));
        }
        if ($e['cdoff'] + $e['cdsize'] > $this->size || $e['cdsize'] > 16 * 1024 * 1024) {
            throw new HttpException(422, 'ZIP_INVALID', 'Daftar isi ZIP rusak');
        }
        fseek($this->fh, $e['cdoff']);
        $cd = (string) fread($this->fh, $e['cdsize']);
        $p = 0;
        for ($i = 0; $i < $e['entries']; $i++) {
            if (strlen($cd) < $p + 46 || substr($cd, $p, 4) !== "PK\x01\x02") {
                throw new HttpException(422, 'ZIP_INVALID', 'Daftar isi ZIP rusak');
            }
            $f = unpack('vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vnlen/velen/vclen/vdisk/viattr/Vextattr/Voffset', substr($cd, $p + 4, 42));
            $name = substr($cd, $p + 46, $f['nlen']);
            $p += 46 + $f['nlen'] + $f['elen'] + $f['clen'];
            if (strlen($cd) < $p || $name === '') {
                throw new HttpException(422, 'ZIP_INVALID', 'Daftar isi ZIP rusak');
            }
            if (($f['flags'] & 1) !== 0) {
                throw new HttpException(422, 'ZIP_ENCRYPTED', 'ZIP yang diberi password tidak didukung. Buat ulang ZIP tanpa password.');
            }
            if (!in_array($f['method'], [0, 8], true)) {
                throw new HttpException(422, 'ZIP_UNSUPPORTED', 'Metode kompresi ZIP tidak didukung (gunakan ZIP biasa/deflate)');
            }
            if ($f['size'] === 0xFFFFFFFF || $f['csize'] === 0xFFFFFFFF || $f['offset'] === 0xFFFFFFFF) {
                throw new HttpException(422, 'ZIP_UNSUPPORTED', 'ZIP64 (arsip sangat besar) belum didukung');
            }
            $unixMode = ($f['made'] >> 8) === 3 ? ($f['extattr'] >> 16) & 0170000 : 0;
            $this->entries[] = [
                'name' => $name,
                'dir' => str_ends_with($name, '/') || str_ends_with($name, '\\'),
                'size' => $f['size'],
                'csize' => $f['csize'],
                'method' => $f['method'],
                'crc' => $f['crc'],
                'offset' => $f['offset'],
                'symlink' => $unixMode === 0120000,
            ];
        }
    }
}
