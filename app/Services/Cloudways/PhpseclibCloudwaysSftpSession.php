<?php

namespace App\Services\Cloudways;

use phpseclib3\Net\SFTP;

class PhpseclibCloudwaysSftpSession implements CloudwaysSftpSession
{
    public function __construct(
        private readonly SFTP $sftp,
    ) {}

    public function home(): ?string
    {
        $pwd = $this->sftp->pwd();
        if (! is_string($pwd)) {
            return null;
        }

        $pwd = trim($pwd);
        if ($pwd === '' || $pwd === '.' || preg_match('#^/[A-Za-z0-9._/-]*$#', $pwd) !== 1) {
            return null;
        }

        return rtrim($pwd, '/') ?: '/';
    }

    public function readlink(string $path): ?string
    {
        $target = $this->sftp->readlink($path);

        return is_string($target) && $target !== '' ? $target : null;
    }

    public function read(string $path): ?string
    {
        $contents = $this->sftp->get($path);

        return is_string($contents) ? $contents : null;
    }

    public function disconnect(): void
    {
        $this->sftp->disconnect();
    }
}
