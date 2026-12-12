<?php

declare(strict_types=1);

namespace App\Provisioners\DryRun;

use App\Provisioners\Contracts\DatabaseProvisioner;

final class DryRunDatabaseProvisioner implements DatabaseProvisioner
{
    public function createDatabase(string $dbName, string $dbUser, string $password): string
    {
        return "[dryrun] CREATE DATABASE `$dbName`; CREATE USER '$dbUser'@'127.0.0.1'; GRANT ALL ON `$dbName`.*";
    }

    public function dropDatabase(string $dbName, string $dbUser): string
    {
        return "[dryrun] DROP DATABASE `$dbName`; DROP USER '$dbUser'@'127.0.0.1'";
    }

    public function resetPassword(string $dbUser, string $password): string
    {
        return "[dryrun] ALTER USER '$dbUser'@'127.0.0.1' IDENTIFIED BY '***'";
    }

    public function sizeBytes(string $dbName): ?int
    {
        return null;
    }
}
