<?php

declare(strict_types=1);

namespace App\Provisioners;

use App\Config;

/**
 * SATU-SATUNYA tempat backend menjalankan program.
 * - selalu proc_open dengan ARRAY argumen (tanpa shell, kebal command injection)
 * - hanya skrip sanpanel-* yang terdaftar di /etc/sudoers.d/sanpanel yang boleh dipanggil
 * - password dikirim lewat stdin, bukan argumen
 */
final class CommandRunner
{
    public const ALLOWED_SCRIPTS = [
        'sanpanel-account-create',
        'sanpanel-account-delete',
        'sanpanel-account-passwd',
        'sanpanel-vhost-add',
        'sanpanel-vhost-remove',
        'sanpanel-ftp',
        'sanpanel-service',
        'sanpanel-usage',
    ];

    /** @param list<string> $args */
    public function sudo(string $script, array $args, ?string $stdin = null): CommandResult
    {
        if (!in_array($script, self::ALLOWED_SCRIPTS, true)) {
            throw new ProvisionException("skrip tidak diizinkan: $script");
        }
        $sbin = rtrim(Config::get('SANPANEL_SBIN', '/usr/local/sbin') ?? '/usr/local/sbin', '/');
        return $this->run(['sudo', '-n', "$sbin/$script", ...$args], $stdin);
    }

    /** @param list<string> $command */
    public function run(array $command, ?string $stdin = null): CommandResult
    {
        $pipes = [];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new ProvisionException('gagal menjalankan ' . $command[0]);
        }
        if ($stdin !== null) {
            fwrite($pipes[0], $stdin);
        }
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return new CommandResult(proc_close($process), $stdout, $stderr);
    }

    /**
     * Ubah keluaran "kunci=nilai" per baris menjadi array.
     * @return array<string, string>
     */
    public static function parseKeyValues(string $output): array
    {
        $values = [];
        foreach (explode("\n", $output) as $line) {
            if (str_contains($line, '=')) {
                [$key, $value] = explode('=', trim($line), 2);
                $values[$key] = $value;
            }
        }
        return $values;
    }
}
