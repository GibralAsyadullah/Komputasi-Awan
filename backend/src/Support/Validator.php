<?php

declare(strict_types=1);

namespace App\Support;

use App\Http\HttpException;

/**
 * Validasi input (whitelist). Pola harus sama dengan server/lib/common.sh.
 * Semua kegagalan menjadi HTTP 422 VALIDATION_ERROR.
 */
final class Validator
{
    /** Username Linux akun hosting (aturan Tahap 2.0): huruf kecil di depan, maks 21 karakter. */
    public const SLUG = '/^[a-z][a-z0-9_]{2,20}$/';
    public const RESERVED = ['root', 'admin', 'catpanel', 'nobody', 'lsadm', 'mysql', 'www_data', 'ubuntu', 'daemon', 'ftp'];
    public const DOMAIN = '/^([a-z0-9-]{1,63}\.)+[a-z]{2,63}$/';
    public const RELPATH = '/^[A-Za-z0-9_-]+(\/[A-Za-z0-9_-]+)*$/';
    /** Nama file/folder: huruf, angka, spasi, . _ - ( ), bukan "." atau "..". */
    public const FILENAME = '/^(?!\.{1,2}$)[A-Za-z0-9._ ()-]{1,255}$/';

    public static function slug(mixed $value, string $field = 'slug'): string
    {
        if (!is_string($value) || preg_match(self::SLUG, $value) !== 1) {
            self::fail($field, "$field harus huruf kecil/angka/underscore, 3-21 karakter, diawali huruf");
        }
        if (in_array($value, self::RESERVED, true)) {
            self::fail($field, "$field '$value' dicadangkan sistem");
        }
        return $value;
    }

    public static function domain(mixed $value, string $field = 'domain'): string
    {
        $value = is_string($value) ? strtolower(trim($value)) : $value;
        if (!is_string($value) || strlen($value) > 253 || preg_match(self::DOMAIN, $value) !== 1) {
            self::fail($field, "$field bukan nama domain yang valid");
        }
        return $value;
    }

    public static function relativePath(mixed $value, string $field = 'path'): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if (!is_string($value) || preg_match(self::RELPATH, $value) !== 1) {
            self::fail($field, "$field hanya boleh huruf, angka, -, _ dan / (tanpa ..)");
        }
        return $value;
    }

    public static function fileName(mixed $value, string $field = 'name'): string
    {
        if (!is_string($value) || trim($value) !== $value || preg_match(self::FILENAME, $value) !== 1) {
            self::fail($field, "$field hanya boleh huruf, angka, spasi, titik, -, _, ( ) dan bukan . atau ..");
        }
        return $value;
    }

    /** Path relatif di dalam public_html untuk file manager, mis. "blog/index.php". */
    public static function filePath(mixed $value, string $field = 'path'): string
    {
        if ($value === null || $value === '' || $value === '/') {
            return '';
        }
        if (!is_string($value)) {
            self::fail($field, "$field tidak valid");
        }
        $segments = explode('/', trim($value, '/'));
        foreach ($segments as $segment) {
            self::fileName($segment, $field);
        }
        return implode('/', $segments);
    }

    public static function bool(mixed $value, bool $default = false): bool
    {
        if ($value === null) {
            return $default;
        }
        if (is_bool($value)) {
            return $value;
        }
        return in_array($value, [1, '1', 'true', 'on', 'yes'], true);
    }

    public static function string(mixed $value, string $field, int $min, int $max): string
    {
        $value = is_string($value) ? trim($value) : $value;
        if (!is_string($value) || mb_strlen($value) < $min || mb_strlen($value) > $max) {
            self::fail($field, "$field wajib diisi, panjang $min-$max karakter");
        }
        return $value;
    }

    public static function intRange(mixed $value, string $field, int $min, int $max, ?int $default = null): int
    {
        if ($value === null && $default !== null) {
            return $default;
        }
        if (is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < $min || $value > $max) {
            self::fail($field, "$field harus angka antara $min dan $max");
        }
        return $value;
    }

    /** @param list<string> $options */
    public static function oneOf(mixed $value, string $field, array $options): string
    {
        if (!is_string($value) || !in_array($value, $options, true)) {
            self::fail($field, "$field harus salah satu dari: " . implode(', ', $options));
        }
        return $value;
    }

    private static function fail(string $field, string $message): never
    {
        throw new HttpException(422, 'VALIDATION_ERROR', $message, ['field' => $field]);
    }
}
