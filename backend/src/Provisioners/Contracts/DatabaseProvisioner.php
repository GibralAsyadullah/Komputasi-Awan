<?php

declare(strict_types=1);

namespace App\Provisioners\Contracts;

/** Database + user MariaDB/MySQL milik tenant. */
interface DatabaseProvisioner
{
    public function createDatabase(string $dbName, string $dbUser, string $password): string;

    public function dropDatabase(string $dbName, string $dbUser): string;

    public function resetPassword(string $dbUser, string $password): string;

    /** Ukuran database dalam byte, null jika tidak diketahui. */
    public function sizeBytes(string $dbName): ?int;
}
