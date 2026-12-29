<?php

namespace App\Services\Cloudways;

interface CloudwaysSftpClient
{
    public function connect(string $host, int $port, string $username, string $password): CloudwaysSftpSession;
}
