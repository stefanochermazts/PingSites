<?php

namespace Tests\Support;

use App\Services\Cloudways\CloudwaysException;
use App\Services\Cloudways\CloudwaysSftpClient;
use App\Services\Cloudways\CloudwaysSftpSession;

class FakeCloudwaysSftpClient implements CloudwaysSftpClient
{
    /** @var array<string, string> */
    public array $links = [];

    /** @var array<string, string> */
    public array $files = [];

    /** @var list<array{host: string, port: int, username: string, password: string}> */
    public array $connections = [];

    /** @var list<array{op: string, path: string, username: string}> */
    public array $operations = [];

    public bool $failLogin = false;

    public bool $disconnected = false;

    public ?string $home = '/home/master';

    public function connect(string $host, int $port, string $username, string $password): CloudwaysSftpSession
    {
        $this->connections[] = [
            'host' => $host,
            'port' => $port,
            'username' => $username,
            'password' => $password,
        ];

        if ($this->failLogin || $password === '') {
            throw new CloudwaysException('Login SFTP Cloudways non riuscito.');
        }

        return new FakeCloudwaysSftpSession($this, $host, $username);
    }
}
