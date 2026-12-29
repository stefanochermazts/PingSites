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
        return $this->probe($server, $app, $accessToken)->toRead();
    }

    /**
     * Same lookup as read(), with the paths and failure reason needed for logs.
     *
     * @param  array<string, mixed>  $server
     * @param  array<string, mixed>  $app
     */
    public function probe(array $server, array $app, ?string $accessToken = null): CloudwaysAppPhpProbe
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
        $envCredentials = (! $canUseMaster && ! $canUseApp)
            ? CloudwaysEnvSshCredentials::forServer($server)
            : null;
        $canUseEnv = $envCredentials !== null;
        $credentialsFound = $canUseMaster || $canUseApp || $canUseEnv;

        if ($host === '' || $sysUser === null) {
            return $this->incompleteProbe(
                $credentialsFound,
                $host !== '' ? $host : null,
                $sysUser,
                $host === '' ? 'host SSH mancante' : 'sys_user mancante',
            );
        }

        if (! $canUseMaster && ! $canUseApp && ! $canUseEnv) {
            return new CloudwaysAppPhpProbe(
                status: CloudwaysAppPhpRead::MISSING_CREDENTIALS,
                credentialsFound: false,
                sshUsername: null,
                sshUserKind: null,
                connected: false,
                host: $host,
                sysUser: $sysUser,
                attempts: [],
                version: null,
                path: null,
                failureReason: 'credenziali SSH mancanti',
            );
        }

        $attempts = [];
        $connected = false;
        $sshUsername = null;
        $sshUserKind = null;
        $failureReason = null;

        if ($canUseMaster) {
            $sessionRead = $this->probeSession($host, $masterUser, $masterPassword, $sysUser, $server, $app);
            $attempts = $sessionRead['attempts'];
            $connected = $sessionRead['connected'];
            $sshUsername = $masterUser;
            $sshUserKind = 'master';

            if ($sessionRead['version'] !== null) {
                return $this->foundProbe(
                    $host,
                    $sysUser,
                    $masterUser,
                    'master',
                    $sessionRead,
                );
            }

            $failureReason = $sessionRead['failureReason'];

            if ($sessionRead['connected']) {
                return $this->failedProbe(
                    true,
                    $host,
                    $sysUser,
                    $masterUser,
                    'master',
                    true,
                    $attempts,
                    $failureReason ?? 'file PHP applicazione non trovati',
                );
            }
        }

        if (! $canUseApp) {
            $fetched = $this->fetchAppCredentials($server, $app, $accessToken);
            if ($sysPassword === null) {
                $sysPassword = $fetched['sys_password'] ?? null;
            }
            $canUseApp = $sysUser !== null && $sysPassword !== null;
            if (! $canUseMaster && ! $canUseApp && ! $canUseEnv) {
                $envCredentials = CloudwaysEnvSshCredentials::forServer($server);
                $canUseEnv = $envCredentials !== null;
            }
            $credentialsFound = $canUseMaster || $canUseApp || $canUseEnv;
        }

        if ($canUseApp) {
            $sessionRead = $this->probeSession($host, $sysUser, $sysPassword, $sysUser, $server, $app);
            $attempts = array_merge($attempts, $sessionRead['attempts']);
            $connected = $connected || $sessionRead['connected'];
            $sshUsername = $sysUser;
            $sshUserKind = 'app';

            if ($sessionRead['version'] !== null) {
                return $this->foundProbe(
                    $host,
                    $sysUser,
                    $sysUser,
                    'app',
                    $sessionRead,
                    $attempts,
                );
            }

            $failureReason = $sessionRead['failureReason'] ?? $failureReason;
        }

        if (! $canUseMaster && ! $canUseApp && $canUseEnv && is_array($envCredentials)) {
            $envUser = $envCredentials['user'];
            $envPassword = $envCredentials['password'];
            $sessionRead = $this->probeSession($host, $envUser, $envPassword, $sysUser, $server, $app);
            $attempts = array_merge($attempts, $sessionRead['attempts']);
            $connected = $connected || $sessionRead['connected'];
            $sshUsername = $envUser;
            $sshUserKind = 'env';

            if ($sessionRead['version'] !== null) {
                return $this->foundProbe(
                    $host,
                    $sysUser,
                    $envUser,
                    'env',
                    $sessionRead,
                    $attempts,
                );
            }

            $failureReason = $sessionRead['failureReason'] ?? $failureReason;
        }

        return $this->failedProbe(
            $credentialsFound,
            $host,
            $sysUser,
            $sshUsername,
            $sshUserKind,
            $connected,
            $attempts,
            $failureReason ?? 'lettura PHP applicazione non riuscita',
        );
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
     * @param  array<string, mixed>  $server
     * @param  array<string, mixed>  $app
     * @return array{connected: bool, attempts: list<array{path: string, source: string, version: string|null}>, version: string|null, path: string|null, failureReason: string|null}
     */
    private function probeSession(
        string $host,
        string $username,
        string $password,
        string $sysUser,
        array $server,
        array $app,
    ): array {
        try {
            $session = $this->session($host, $username, $password);
        } catch (Throwable $exception) {
            Log::warning('Connessione SFTP Cloudways per PHP app non riuscita', [
                'host' => $host,
                'username' => $username,
                'error' => $exception->getMessage(),
            ]);

            return [
                'connected' => false,
                'attempts' => [],
                'version' => null,
                'path' => null,
                'failureReason' => 'connessione SFTP non riuscita',
            ];
        }

        $home = null;
        try {
            $home = $session->home();
        } catch (Throwable) {
            $home = null;
        }

        $attempts = [];

        foreach ($this->phpSymlinkPaths($sysUser, $home) as $path) {
            $target = $session->readlink($path);
            $version = is_string($target) ? CloudwaysAppPhp::fromBinaryPath($target) : null;
            $attempts[] = [
                'path' => $path,
                'source' => '.cw/bin/php',
                'version' => $version,
            ];
            if ($version !== null) {
                return [
                    'connected' => true,
                    'attempts' => $attempts,
                    'version' => $version,
                    'path' => $path,
                    'failureReason' => null,
                ];
            }
        }

        foreach ($this->phpVersionFilePaths($sysUser, $server, $app, $home) as $path) {
            $contents = $session->read($path);
            $version = is_string($contents) ? CloudwaysAppPhp::fromPhpVersionFile($contents) : null;
            $attempts[] = [
                'path' => $path,
                'source' => '.php_version',
                'version' => $version,
            ];
            if ($version !== null) {
                return [
                    'connected' => true,
                    'attempts' => $attempts,
                    'version' => $version,
                    'path' => $path,
                    'failureReason' => null,
                ];
            }
        }

        return [
            'connected' => true,
            'attempts' => $attempts,
            'version' => null,
            'path' => null,
            'failureReason' => 'file PHP applicazione non trovati',
        ];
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
    private function phpSymlinkPaths(string $sysUser, ?string $home): array
    {
        $relative = 'applications/'.$sysUser.'/.cw/bin/php';
        $paths = [
            $relative,
            '.cw/bin/php',
        ];

        if ($home !== null) {
            $paths[] = $this->joinHome($home, $relative);
            $paths[] = $this->joinHome($home, '.cw/bin/php');
        }

        $paths[] = '/home/master/applications/'.$sysUser.'/.cw/bin/php';

        return array_values(array_unique($paths));
    }

    /**
     * @param  array<string, mixed>  $server
     * @param  array<string, mixed>  $app
     * @return list<string>
     */
    private function phpVersionFilePaths(string $sysUser, array $server, array $app, ?string $home): array
    {
        $relative = 'applications/'.$sysUser.'/.php_version';
        $paths = [
            $relative,
            '.php_version',
        ];

        if ($home !== null) {
            $paths[] = $this->joinHome($home, $relative);
            $paths[] = $this->joinHome($home, '.php_version');
        }

        foreach ($this->phpVersionFqdns($server, $app) as $fqdn) {
            $paths[] = '/home/'.$fqdn.'/'.$sysUser.'/.php_version';
        }

        $paths[] = '/home/master/applications/'.$sysUser.'/.php_version';

        return array_values(array_unique($paths));
    }

    private function joinHome(string $home, string $relative): string
    {
        if ($home === '/') {
            return '/'.$relative;
        }

        return $home.'/'.$relative;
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
     * @param  array<string, mixed>  $server
     * @param  array<string, mixed>  $app
     * @return list<string>
     */
    private function phpVersionFqdns(array $server, array $app): array
    {
        $fqdns = [];

        $serverFqdn = $this->safeName(CloudwaysAppUrl::stringValue($server['server_fqdn'] ?? null));
        if ($serverFqdn !== null) {
            $fqdns[] = $serverFqdn;
        }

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

    private function incompleteProbe(
        bool $credentialsFound,
        ?string $host,
        ?string $sysUser,
        string $reason,
    ): CloudwaysAppPhpProbe {
        if (! $credentialsFound) {
            return new CloudwaysAppPhpProbe(
                status: CloudwaysAppPhpRead::MISSING_CREDENTIALS,
                credentialsFound: false,
                sshUsername: null,
                sshUserKind: null,
                connected: false,
                host: $host,
                sysUser: $sysUser,
                attempts: [],
                version: null,
                path: null,
                failureReason: 'credenziali SSH mancanti',
            );
        }

        return $this->failedProbe(
            true,
            $host,
            $sysUser,
            null,
            null,
            false,
            [],
            $reason,
        );
    }

    /**
     * @param  array{connected: bool, attempts: list<array{path: string, source: string, version: string|null}>, version: string|null, path: string|null, failureReason: string|null}  $sessionRead
     * @param  list<array{path: string, source: string, version: string|null}>|null  $attempts
     */
    private function foundProbe(
        string $host,
        string $sysUser,
        string $sshUsername,
        string $sshUserKind,
        array $sessionRead,
        ?array $attempts = null,
    ): CloudwaysAppPhpProbe {
        return new CloudwaysAppPhpProbe(
            status: CloudwaysAppPhpRead::FOUND,
            credentialsFound: true,
            sshUsername: $sshUsername,
            sshUserKind: $sshUserKind,
            connected: true,
            host: $host,
            sysUser: $sysUser,
            attempts: $attempts ?? $sessionRead['attempts'],
            version: $sessionRead['version'],
            path: $sessionRead['path'],
            failureReason: null,
        );
    }

    /**
     * @param  list<array{path: string, source: string, version: string|null}>  $attempts
     */
    private function failedProbe(
        bool $credentialsFound,
        ?string $host,
        ?string $sysUser,
        ?string $sshUsername,
        ?string $sshUserKind,
        bool $connected,
        array $attempts,
        string $reason,
    ): CloudwaysAppPhpProbe {
        return new CloudwaysAppPhpProbe(
            status: CloudwaysAppPhpRead::FAILED,
            credentialsFound: $credentialsFound,
            sshUsername: $sshUsername,
            sshUserKind: $sshUserKind,
            connected: $connected,
            host: $host,
            sysUser: $sysUser,
            attempts: $attempts,
            version: null,
            path: null,
            failureReason: $reason,
        );
    }
}
