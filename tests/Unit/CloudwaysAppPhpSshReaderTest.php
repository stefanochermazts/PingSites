<?php

namespace Tests\Unit;

use App\Services\Cloudways\CloudwaysAppPhpRead;
use App\Services\Cloudways\CloudwaysAppPhpSshReader;
use App\Services\Cloudways\CloudwaysSftpClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\CloudwaysEnvSshFixtures;
use Tests\Support\FakeCloudwaysSftpClient;
use Tests\TestCase;

class CloudwaysAppPhpSshReaderTest extends TestCase
{
    use RefreshDatabase;

    private FakeCloudwaysSftpClient $sftp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedMonitorSettings();
        config(['cloudways.access_token' => 'test-token']);

        $this->sftp = new FakeCloudwaysSftpClient;
        $this->app->instance(CloudwaysSftpClient::class, $this->sftp);
    }

    public function test_reads_php_version_from_cw_bin_php_symlink(): void
    {
        $this->sftp->links['/home/master/applications/sysuser1/.cw/bin/php'] = '/usr/bin/php8.4';

        $result = app(CloudwaysAppPhpSshReader::class)->read($this->server(), $this->appPayload());

        $this->assertTrue($result->isFound());
        $this->assertSame('8.4', $result->version);
        $this->assertSame('master_user', $this->sftp->connections[0]['username']);
        $this->assertSame('11.62.111.11', $this->sftp->connections[0]['host']);
        $this->assertSame('readlink', $this->sftp->operations[0]['op']);
        $this->assertSame('applications/sysuser1/.cw/bin/php', $this->sftp->operations[0]['path']);
        $this->assertContains(
            '/home/master/applications/sysuser1/.cw/bin/php',
            array_column($this->sftp->operations, 'path'),
        );
        Http::assertNothingSent();
    }

    public function test_reads_php_version_file_when_symlink_is_missing(): void
    {
        $this->sftp->files['/home/wordpress-50482-131933.cloudwaysapps.com/sysuser1/.php_version'] = "8.2\n";

        $result = app(CloudwaysAppPhpSshReader::class)->read($this->server(), $this->appPayload());

        $this->assertTrue($result->isFound());
        $this->assertSame('8.2', $result->version);
        $this->assertContains(
            '/home/wordpress-50482-131933.cloudwaysapps.com/sysuser1/.php_version',
            array_column($this->sftp->operations, 'path'),
        );
    }

    public function test_does_not_run_php_dash_v(): void
    {
        $this->sftp->links['/home/master/applications/sysuser1/.cw/bin/php'] = '/usr/bin/php8.3';

        app(CloudwaysAppPhpSshReader::class)->read($this->server(), $this->appPayload());

        foreach ($this->sftp->operations as $operation) {
            $this->assertNotSame('exec', $operation['op']);
            $this->assertStringNotContainsString('php -v', $operation['path']);
        }
    }

    public function test_returns_missing_credentials_when_passwords_are_absent_or_masked(): void
    {
        Http::fake([
            'https://api.cloudways.com/api/v2/app/creds*' => Http::response(['app_creds' => []]),
        ]);

        $server = $this->server();
        $server['master_password'] = '********';

        $result = app(CloudwaysAppPhpSshReader::class)->read($server, $this->appPayload());

        $this->assertSame(CloudwaysAppPhpRead::MISSING_CREDENTIALS, $result->status);
        $this->assertSame([], $this->sftp->connections);
    }

    public function test_uses_app_credentials_from_api_when_master_password_is_masked(): void
    {
        Http::fake([
            'https://api.cloudways.com/api/v2/app/creds*' => Http::response([
                'app_creds' => [
                    [
                        'id' => '12345',
                        'sys_user' => 'sysuser1',
                        'sys_password' => 'app-secret',
                    ],
                ],
            ]),
        ]);

        $this->sftp->links['/home/master/applications/sysuser1/.cw/bin/php'] = '/usr/bin/php8.1';

        $server = $this->server();
        $server['master_password'] = '********';

        $result = app(CloudwaysAppPhpSshReader::class)->read($server, $this->appPayload());

        $this->assertTrue($result->isFound());
        $this->assertSame('8.1', $result->version);
        $this->assertSame('sysuser1', $this->sftp->connections[0]['username']);
    }

    public function test_returns_failed_when_sftp_login_fails(): void
    {
        $this->sftp->failLogin = true;

        $result = app(CloudwaysAppPhpSshReader::class)->read($this->server(), $this->appPayload());

        $this->assertSame(CloudwaysAppPhpRead::FAILED, $result->status);
    }

    public function test_uses_publimedia_env_credentials_when_api_passwords_are_masked(): void
    {
        Http::fake([
            'https://api.cloudways.com/api/v2/app/creds*' => Http::response(['app_creds' => []]),
        ]);

        $this->configureEnvCredentials();
        $this->sftp->links['/home/master/applications/sysuser1/.cw/bin/php'] = '/usr/bin/php8.4';

        $server = $this->server();
        $server['label'] = 'Publimedia01';
        $server['master_password'] = '********';

        $result = app(CloudwaysAppPhpSshReader::class)->read($server, $this->appPayload());

        $this->assertTrue($result->isFound());
        $this->assertSame('8.4', $result->version);
        $this->assertSame(CloudwaysEnvSshFixtures::publimediaUser(), $this->sftp->connections[0]['username']);
        $this->assertSame(CloudwaysEnvSshFixtures::publimediaSecret(), $this->sftp->connections[0]['password']);
        $this->assertSame('11.62.111.11', $this->sftp->connections[0]['host']);
        $this->assertSame('readlink', $this->sftp->operations[0]['op']);
        $this->assertSame('applications/sysuser1/.cw/bin/php', $this->sftp->operations[0]['path']);
        $this->assertContains(
            '/home/master/applications/sysuser1/.cw/bin/php',
            array_column($this->sftp->operations, 'path'),
        );
    }

    public function test_matches_publimedia_label_case_insensitively_for_env_credentials(): void
    {
        Http::fake([
            'https://api.cloudways.com/api/v2/app/creds*' => Http::response(['app_creds' => []]),
        ]);

        $this->configureEnvCredentials();
        $this->sftp->links['/home/master/applications/sysuser1/.cw/bin/php'] = '/usr/bin/php8.3';

        $server = $this->server();
        $server['label'] = 'PUBLIMEDIA';
        $server['master_password'] = '********';

        $result = app(CloudwaysAppPhpSshReader::class)->read($server, $this->appPayload());

        $this->assertTrue($result->isFound());
        $this->assertSame(CloudwaysEnvSshFixtures::publimediaUser(), $this->sftp->connections[0]['username']);
    }

    public function test_uses_publimedia02_env_credentials_for_that_server_label(): void
    {
        Http::fake([
            'https://api.cloudways.com/api/v2/app/creds*' => Http::response(['app_creds' => []]),
        ]);

        $this->configureEnvCredentials();
        $this->sftp->links['/home/master/applications/sysuser1/.cw/bin/php'] = '/usr/bin/php8.2';

        $server = $this->server();
        $server['label'] = 'publimedia02';
        $server['master_password'] = '********';

        $result = app(CloudwaysAppPhpSshReader::class)->read($server, $this->appPayload());

        $this->assertTrue($result->isFound());
        $this->assertSame('8.2', $result->version);
        $this->assertSame(CloudwaysEnvSshFixtures::publimedia02User(), $this->sftp->connections[0]['username']);
        $this->assertSame(CloudwaysEnvSshFixtures::publimedia02Secret(), $this->sftp->connections[0]['password']);
    }

    public function test_prefers_api_master_password_over_env_credentials(): void
    {
        $this->configureEnvCredentials();
        $this->sftp->links['/home/master/applications/sysuser1/.cw/bin/php'] = '/usr/bin/php8.4';

        $result = app(CloudwaysAppPhpSshReader::class)->read($this->server(), $this->appPayload());

        $this->assertTrue($result->isFound());
        $this->assertSame('master_user', $this->sftp->connections[0]['username']);
        $this->assertSame('master-secret', $this->sftp->connections[0]['password']);
        Http::assertNothingSent();
    }

    public function test_reads_php_version_from_sftp_home_relative_symlink(): void
    {
        $this->sftp->links['applications/sysuser1/.cw/bin/php'] = '/usr/bin/php8.4';

        $result = app(CloudwaysAppPhpSshReader::class)->read($this->server(), $this->appPayload());

        $this->assertTrue($result->isFound());
        $this->assertSame('8.4', $result->version);
        $this->assertSame('applications/sysuser1/.cw/bin/php', $this->sftp->operations[0]['path']);
    }

    public function test_reads_php_version_from_canonical_sftp_home_when_absolute_home_path_is_absent(): void
    {
        $this->sftp->home = '/mnt/BLOCKSTORAGE/home/master';
        $this->sftp->links['/mnt/BLOCKSTORAGE/home/master/applications/sysuser1/.cw/bin/php'] = '/usr/bin/php8.4';

        $result = app(CloudwaysAppPhpSshReader::class)->read($this->server(), $this->appPayload());

        $this->assertTrue($result->isFound());
        $this->assertSame('8.4', $result->version);
        $this->assertContains(
            '/mnt/BLOCKSTORAGE/home/master/applications/sysuser1/.cw/bin/php',
            array_column($this->sftp->operations, 'path'),
        );
    }

    public function test_reads_php_version_file_relative_to_sftp_home(): void
    {
        $this->sftp->files['applications/sysuser1/.php_version'] = "8.4\n";

        $result = app(CloudwaysAppPhpSshReader::class)->read($this->server(), $this->appPayload());

        $this->assertTrue($result->isFound());
        $this->assertSame('8.4', $result->version);
        $this->assertContains(
            'applications/sysuser1/.php_version',
            array_column($this->sftp->operations, 'path'),
        );
    }

    public function test_reads_php_version_file_from_application_home(): void
    {
        $this->sftp->home = '/';
        $this->sftp->links['.cw/bin/php'] = '/usr/bin/php8.4';

        $server = $this->server();
        $server['master_password'] = '********';

        Http::fake([
            'https://api.cloudways.com/api/v2/app/creds*' => Http::response([
                'app_creds' => [
                    [
                        'id' => '12345',
                        'sys_user' => 'sysuser1',
                        'sys_password' => 'app-secret',
                    ],
                ],
            ]),
        ]);

        $result = app(CloudwaysAppPhpSshReader::class)->read($server, $this->appPayload());

        $this->assertTrue($result->isFound());
        $this->assertSame('8.4', $result->version);
        $this->assertSame('sysuser1', $this->sftp->connections[0]['username']);
        $this->assertContains('.cw/bin/php', array_column($this->sftp->operations, 'path'));
    }

    public function test_reads_php_version_file_under_server_fqdn(): void
    {
        $this->sftp->files['/home/11111-50482.cloudwaysapps.com/sysuser1/.php_version'] = "8.4\n";

        $result = app(CloudwaysAppPhpSshReader::class)->read($this->server(), $this->appPayload());

        $this->assertTrue($result->isFound());
        $this->assertSame('8.4', $result->version);
        $this->assertContains(
            '/home/11111-50482.cloudwaysapps.com/sysuser1/.php_version',
            array_column($this->sftp->operations, 'path'),
        );
    }

    public function test_does_not_use_env_credentials_for_unrelated_server_labels(): void
    {
        Http::fake([
            'https://api.cloudways.com/api/v2/app/creds*' => Http::response(['app_creds' => []]),
        ]);

        $this->configureEnvCredentials();

        $server = $this->server();
        $server['label'] = 'Devisia';
        $server['master_password'] = '********';

        $result = app(CloudwaysAppPhpSshReader::class)->read($server, $this->appPayload());

        $this->assertSame(CloudwaysAppPhpRead::MISSING_CREDENTIALS, $result->status);
        $this->assertSame([], $this->sftp->connections);
    }

    /**
     * @return array<string, mixed>
     */
    private function server(): array
    {
        return [
            'id' => '50482',
            'label' => 'Publimedia',
            'public_ip' => '11.62.111.11',
            'server_fqdn' => '11111-50482.cloudwaysapps.com',
            'master_user' => 'master_user',
            'master_password' => 'master-secret',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function appPayload(): array
    {
        return [
            'id' => '131933',
            'sys_user' => 'sysuser1',
            'app_fqdn' => 'wordpress-50482-131933.cloudwaysapps.com',
            'cname' => 'www.example.com',
            'server_id' => '50482',
        ];
    }

    private function configureEnvCredentials(): void
    {
        config([
            'cloudways.ssh_credentials' => CloudwaysEnvSshFixtures::credentials(),
        ]);
    }
}
