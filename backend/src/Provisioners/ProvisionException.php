<?php

declare(strict_types=1);

namespace App\Provisioners;

use RuntimeException;

/** Aksi provisioning gagal (pesan biasanya berasal dari stderr skrip minihost-*). */
final class ProvisionException extends RuntimeException
{
}
