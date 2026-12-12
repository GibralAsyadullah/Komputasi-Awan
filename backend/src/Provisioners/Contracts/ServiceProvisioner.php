<?php

declare(strict_types=1);

namespace App\Provisioners\Contracts;

/** Service stack di hosting-server: lshttpd, mariadb, pure-ftpd, catpanel-terminal. */
interface ServiceProvisioner
{
    public const SERVICES = [
        'lshttpd' => 'OpenLiteSpeed (web :80 / panel :8080)',
        'mariadb' => 'MariaDB (:3306)',
        'pure-ftpd' => 'Pure-FTPd (:21)',
        'catpanel-terminal' => 'Web Terminal ttyd (:7681)',
    ];

    /** @return array<string, string> nama service => active|inactive|failed|... */
    public function status(): array;

    public function restart(string $service): string;
}
