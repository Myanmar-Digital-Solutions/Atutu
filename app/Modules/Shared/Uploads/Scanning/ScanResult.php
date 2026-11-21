<?php

namespace App\Modules\Shared\Uploads\Scanning;

class ScanResult
{
    public const CLEAN = 'clean';

    public const INFECTED = 'infected';

    public const ERROR = 'error';

    private function __construct(
        public readonly string $status,
        public readonly ?string $signature = null,
        public readonly ?string $message = null,
    ) {}

    public static function clean(): self
    {
        return new self(self::CLEAN);
    }

    public static function infected(string $signature, ?string $message = null): self
    {
        return new self(self::INFECTED, $signature, $message);
    }

    public static function error(string $message): self
    {
        return new self(self::ERROR, null, $message);
    }

    public function isClean(): bool
    {
        return $this->status === self::CLEAN;
    }

    public function isInfected(): bool
    {
        return $this->status === self::INFECTED;
    }
}
