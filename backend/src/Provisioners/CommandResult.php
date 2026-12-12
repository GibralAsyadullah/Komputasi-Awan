<?php

declare(strict_types=1);

namespace App\Provisioners;

final class CommandResult
{
    public function __construct(
        public readonly int $exitCode,
        public readonly string $stdout,
        public readonly string $stderr,
    ) {
    }

    public function ok(): bool
    {
        return $this->exitCode === 0;
    }

    /** Kembalikan stdout, atau lempar ProvisionException jika perintah gagal. */
    public function orFail(): string
    {
        if (!$this->ok()) {
            $message = trim($this->stderr) !== '' ? trim($this->stderr) : trim($this->stdout);
            throw new ProvisionException($message !== '' ? $message : "perintah gagal (exit {$this->exitCode})");
        }
        return trim($this->stdout);
    }
}
