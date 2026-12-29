<?php

namespace App\Services\Cloudways;

use Illuminate\Support\Facades\Log;
use Throwable;

class CloudwaysAppPhpSshReader
{
    /** @var array<string, CloudwaysSftpSession> */
    private array $sessions = [];

    /** @var array<string, array{sys_user: string, sys_password: string}|null> */
    private array $appCredentials = [];

    public function __construct(
        private readonly CloudwaysClient $client,
        private readonly CloudwaysSftpClient $sftp,
    ) {}

    /**
     * Read the application PHP version from Cloudways app files over SFTP.
     *
     * Uses the documented symlink `.cw/bin/php` and the `.php_version` file.
     * Does not run `php -v`, which on the master user reports the server default.
     *
     * @param  array<string, mixed>  $server
     * @param  array<string, mixed>  $app
     */
    public function read(array $server, array $app, ?string $accessToken = null): CloudwaysAppPhpRead
    {
        $host = $this->host($server);
        $sysUser = $this->sysUser($app);
        $masterUser = CloudwaysAppPhp::usableSecret($server['master_user'] ?? null);
        $masterPassword = CloudwaysAppPhp::usableSecret($server['master_password'] ?? null);
        $sysPassword = CloudwaysAppPhp::usableSecret($app['sys_password'] ?? null);

        $canUseMaster = $masterUser !== null && $masterPassword !== null;
        if ($sysUser === null || (! $canUseMaster && $sysPassword === null)) {
            $fetched = $this->fetchAppCredentials($server, $app, $accessToken);
            if ($sysUser === null) {
                $sysUser = $fetched['sys_user'] ?? null;
            }
            if ($sysPassword === null) {
                $sysPassword = $fetched['sys_password'] ?? null;
            }
        }

        $canUseApp = $sysUser !== null && $sysPassword !== null;

        if ($host === '' || $sysUser === null) {
            return ($canUseMaster || $canUseApp)
                ? CloudwaysAppPhpRead::failed()
                : CloudwaysAppPhpRead::missingCredentials();
        }

        if (! $canUseMaster && ! $canUseApp) {
            return CloudwaysAppPhpRead::missingCredentials();
        }

        if ($canUseMaster) {
            $version = $this->readFromSession($host, $masterUser, $masterPassword, $sysUser, $app);
            if ($version !== null) {
                return CloudwaysAppPhpRead::found($version);
            }

            if (isset($this->sessions[$host.'|'.$masterUser])) {
                return CloudwaysAppPhpRead::failed();
            }
        }

        if (! $canUseApp) {
            $fetched = $this->fetchAppCredentials($server, $app, $accessToken);
            if ($sysPassword === null) {
                $sysPassword = $fetched['sys_password'] ?? null;
            }
            $canUseApp = $sysUser !== null && $sysPassword !== null;
        }

        if ($canUseApp) {
            $version = $this->readFromSession($host, $sysUser, $sysPassword, $sysUser, $app);
            if ($version !== null) {
                return CloudwaysAppPhpRead::found($version);
            }
        }

        return CloudwaysAppPhpRead::failed();
    }

    public function disconnect(): void
    {
        foreach ($this->sessions as $session) {
            try {
                $session->disconnect();
            } catch (Throwable) {
                // Ignore disconnect errors after the sync read.
            }
        }

        $this->sessions = [];
    }

    /**
     * @param  array<string, mixed>  $app
     */
    private function readFromSession(
        string $host,
        string $username,
        string $password,
        string $sysUser,
        array $app,
    ): ?string {
        try {
            $session = $this->session($host, $username, $password);
        } catch (Throwable $exception) {
            Log::warning('Connessione SFTP Cloudways per PHP app non riuscita', [
                'host' => $host,
                'username' => $username,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }

        foreach ($this->phpSymlinkPaths($sysUser) as $path) {
            $target = $session->readlink($path);
            $version = is_string($target) ? CloudwaysAppPhp::fromBinaryPath($target) : null;
            if ($version !== null) {
                return $version;
            }
        }

        foreach ($this->phpVersionFilePaths($sysUser, $app) as $path) {
            $contents = $session->read($path);
            $version = is_string($contents) ? CloudwaysAppPhp::fromPhpVersionFile($contents) : null;
            if ($version !== null) {
                return $version;
            }
        }

        return null;
    }

    private function session(string $host, string $username, string $password): CloudwaysSftpSession
    {
        $key = $host.'|'.$username;
        if (isset($this->sessions[$key])) {
            return $this->sessions[$key];
        }

        $port = (int) config('cloudways.ssh_port', 22);
        $this->sessions[$key] = $this->sftp->connect($host, $port > 0 ? $port : 22, $username, $password);

        return $this->sessions[$key];
    }

    /**
     * @return list<string>
     */
    private function phpSymlinkPaths(string $sysUser): array
    {
        return ['/home/master/applications/'.$sysUser.'/.cw/bin/php'];
    }

    /**
     * @param  array<string, mixed>  $app
     * @return list<string>
     */
    private function phpVersionFilePaths(string $sysUser, array $app): array
    {
        $paths = [];

        foreach ($this->appFqdns($app) as $fqdn) {
            $paths[] = '/home/'.$fqdn.'/'.$sysUser.'/.php_version';
        }

        $paths[] = '/home/master/applications/'.$sysUser.'/.php_version';

        return array_values(array_unique($paths));
    }

    /**
     * @param  array<string, mixed>  $server
     */
    private function host(array $server): string
    {
        foreach (['public_ip', 'server_fqdn'] as $key) {
            $host = CloudwaysAppUrl::stringValue($server[$key] ?? null);
            if ($host !== '' && preg_match('/^[A-Za-z0-9.:-]+$/', $host) === 1) {
                return $host;
            }
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $app
     */
    private function sysUser(array $app): ?string
    {
        $sysUser = CloudwaysAppUrl::stringValue($app['sys_user'] ?? null);

        return $this->safeName($sysUser);
    }

    /**
     * @param  array<string, mixed>  $app
     * @return list<string>
     */
    private function appFqdns(array $app): array
    {
        $fqdns = [];

        foreach (['app_fqdn', 'cname'] as $key) {
            $value = CloudwaysAppUrl::stringValue($app[$key] ?? null);
            $safe = $this->safeName($value);
            if ($safe !== null) {
                $fqdns[] = $safe;
            }
        }

        return array_values(array_unique($fqdns));
    }

    private function safeName(string $value): ?string
    {
        if ($value === '' || preg_match('/^[A-Za-z0-9._-]+$/', $value) !== 1) {
            return null;
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $server
     * @param  array<string, mixed>  $app
     * @return array{sys_user: string, sys_password: string}|null
     */
    private function fetchAppCredentials(array $server, array $app, ?string $accessToken): ?array
    {
        $serverId = CloudwaysAppUrl::stringValue($server['id'] ?? $app['server_id'] ?? null);
        $appId = CloudwaysAppUrl::stringValue($app['id'] ?? null);
        if ($serverId === '' || $appId === '') {
            return null;
        }

        $cacheKey = $serverId.':'.$appId;
        if (array_key_exists($cacheKey, $this->appCredentials)) {
            return $this->appCredentials[$cacheKey];
        }

        try {
            $this->appCredentials[$cacheKey] = $this->client->appSshCredentials($serverId, $appId, $accessToken);
        } catch (Throwable $exception) {
            Log::warning('Credenziali applicazione Cloudways non lette', [
                'cloudways_server_id' => $serverId,
                'cloudways_app_id' => $appId,
                'error' => $exception->getMessage(),
            ]);
            $this->appCredentials[$cacheKey] = null;
        }

        return $this->appCredentials[$cacheKey];
    }
}
