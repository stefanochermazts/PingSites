<?php

namespace Tests\Support;

use App\Services\Cloudways\CloudwaysSftpSession;

class FakeCloudwaysSftpSession implements CloudwaysSftpSession
{
    public function __construct(
        private readonly FakeCloudwaysSftpClient $client,
        public readonly string $host,
        public readonly string $username,
    ) {}

    public function home(): ?string
    {
        return $this->client->home;
    }

    public function readlink(string $path): ?string
    {
        $this->client->operations[] = ['op' => 'readlink', 'path' => $path, 'username' => $this->username];

        return $this->client->links[$path] ?? null;
    }

    public function read(string $path): ?string
    {
        $this->client->operations[] = ['op' => 'read', 'path' => $path, 'username' => $this->username];

        return $this->client->files[$path] ?? null;
    }

    public function disconnect(): void
    {
        $this->client->disconnected = true;
    }
}
