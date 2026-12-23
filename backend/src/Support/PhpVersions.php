<?php

declare(strict_types=1);

namespace App\Support;

use App\Http\HttpException;

/** Versi PHP yang bisa dipilih akun. Kode skrip = nama paket lsphpNN di OpenLiteSpeed ("8.1" → "81"). */
final class PhpVersions
{
    public const DEFAULT = '8.3';

    /** @var array<string, array{note: string, eol: bool}> */
    public const ALL = [
        '7.4' => ['note' => 'Untuk aplikasi lama (WordPress/tema lama). Sudah tidak menerima pembaruan keamanan dari pembuat PHP.', 'eol' => true],
        '8.1' => ['note' => 'Untuk aplikasi yang belum siap ke 8.3. Pembaruan keamanannya sudah berakhir.', 'eol' => true],
        '8.3' => ['note' => 'Bawaan, direkomendasikan (Laravel 11–13, WordPress terbaru).', 'eol' => false],
        '8.4' => ['note' => 'Lebih baru dari bawaan; pastikan aplikasimu mendukungnya.', 'eol' => false],
        '8.5' => ['note' => 'Versi stabil terbaru sebelum 8.6.', 'eol' => false],
        '8.6' => ['note' => 'Rilis terbaru (8.6.1). Cocok untuk kode baru; plugin lama bisa belum kompatibel.', 'eol' => false],
    ];

    public static function code(string $version): string
    {
        return str_replace('.', '', self::validate($version));
    }

    /** @throws HttpException bila bukan salah satu versi yang disediakan */
    public static function validate(mixed $version): string
    {
        $v = is_string($version) ? trim($version) : '';
        if (!isset(self::ALL[$v])) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Versi PHP harus salah satu dari: ' . implode(', ', array_keys(self::ALL)), ['field' => 'php_version']);
        }
        return $v;
    }

    /** @return list<array{version: string, note: string, eol: bool}> */
    public static function options(): array
    {
        $out = [];
        foreach (self::ALL as $v => $o) {
            $out[] = ['version' => $v, 'note' => $o['note'], 'eol' => $o['eol']];
        }
        return $out;
    }
}
