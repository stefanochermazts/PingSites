<?php

namespace App\Services\Cloudways;

final class CloudwaysAppPhpProbe
{
    /**
     * @param  list<array{path: string, source: string, version: string|null}>  $attempts
     */
    public function __construct(
        public readonly string $status,
        public readonly bool $credentialsFound,
        public readonly ?string $sshUsername,
        public readonly ?string $sshUserKind,
        public readonly bool $connected,
        public readonly ?string $host,
        public readonly ?string $sysUser,
        public readonly array $attempts,
        public readonly ?string $version,
        public readonly ?string $path,
        public readonly ?string $failureReason,
    ) {}

    public function toRead(): CloudwaysAppPhpRead
    {
        if ($this->status === CloudwaysAppPhpRead::FOUND && is_string($this->version) && $this->version !== '') {
            return CloudwaysAppPhpRead::found($this->version);
        }

        if ($this->status === CloudwaysAppPhpRead::MISSING_CREDENTIALS) {
            return CloudwaysAppPhpRead::missingCredentials();
        }

        return CloudwaysAppPhpRead::failed();
    }

    public function credentialsMissing(): bool
    {
        return $this->status === CloudwaysAppPhpRead::MISSING_CREDENTIALS;
    }

    public function isFound(): bool
    {
        return $this->status === CloudwaysAppPhpRead::FOUND && is_string($this->version) && $this->version !== '';
    }

    /**
     * Safe diagnostic fields. Never includes passwords, tokens, or credential payloads.
     *
     * @return array<string, mixed>
     */
    public function logContext(): array
    {
        return [
            'credentials_found' => $this->credentialsFound,
            'ssh_user' => $this->sshUsername,
            'ssh_user_kind' => $this->sshUserKind,
            'connected' => $this->connected,
            'sys_user' => $this->sysUser,
            'path' => $this->path,
            'paths_tried' => array_values(array_map(
                fn (array $attempt): string => $attempt['path'],
                $this->attempts,
            )),
            'version' => $this->version,
            'reason' => $this->failureReason,
        ];
    }
}
