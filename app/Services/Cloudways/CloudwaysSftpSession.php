<?php

namespace App\Services\Cloudways;

interface CloudwaysSftpSession
{
    public function home(): ?string;

    public function readlink(string $path): ?string;

    public function read(string $path): ?string;

    public function disconnect(): void;
}
