<?php

declare(strict_types=1);

namespace App\Provisioners\DryRun;

use App\Provisioners\Contracts\DatabaseProvisioner;

final class DryRunDatabaseProvisioner implements DatabaseProvisioner
{
    public function createDatabase(string $dbName, string $dbUser, string $password): string
    {
        return "[dryrun] CREATE DATABASE `$dbName`; CREATE USER '$dbUser'@'localhost'; GRANT ALL ON `$dbName`.*";
    }

    public function dropDatabase(string $dbName, string $dbUser): string
    {
        return "[dryrun] DROP DATABASE `$dbName`; DROP USER '$dbUser'@'localhost'";
    }

    public function resetPassword(string $dbUser, string $password): string
    {
        return "[dryrun] ALTER USER '$dbUser'@'localhost' IDENTIFIED BY '***'";
    }

    public function sizeBytes(string $dbName): ?int
    {
        return null;
    }
}
