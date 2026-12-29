<?php

namespace App\Services\Cloudways;

final class CloudwaysAppPhpRead
{
    public const FOUND = 'found';

    public const FAILED = 'failed';

    public const MISSING_CREDENTIALS = 'missing_credentials';

    private function __construct(
        public readonly string $status,
        public readonly ?string $version = null,
    ) {}

    public static function found(string $version): self
    {
        return new self(self::FOUND, $version);
    }

    public static function failed(): self
    {
        return new self(self::FAILED);
    }

    public static function missingCredentials(): self
    {
        return new self(self::MISSING_CREDENTIALS);
    }

    public function isFound(): bool
    {
        return $this->status === self::FOUND && is_string($this->version) && $this->version !== '';
    }

    public function credentialsMissing(): bool
    {
        return $this->status === self::MISSING_CREDENTIALS;
    }
}
