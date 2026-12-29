<?php

namespace App\Services\Cloudways;

use phpseclib3\Net\SFTP;

class PhpseclibCloudwaysSftpSession implements CloudwaysSftpSession
{
    public function __construct(
        private readonly SFTP $sftp,
    ) {}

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
