<?php

declare(strict_types=1);

namespace App\Http;

use RuntimeException;

/** Error yang dikirim ke client dalam format { "error": { code, message } }. */
final class HttpException extends RuntimeException
{
    /** @param array<string, mixed> $details */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }
}
