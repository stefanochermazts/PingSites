<?php

namespace Tests\Feature;

use App\Enums\MonitorStatus;
use App\Models\Monitor;
use App\Models\StatusPage;
use App\Services\Cloudways\CloudwaysSftpClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\CloudwaysEnvSshFixtures;
use Tests\Support\FakeCloudwaysSftpClient;
use Tests\TestCase;

class TestCloudwaysAppPhpCommandTest extends TestCase
{
    use RefreshDatabase;

    private FakeCloudwaysSftpClient $sftp;

    /** @var list<MessageLogged> */
    private array $logs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedMonitorSettings();
        config([
            'cloudways.access_token' => 'test-token',
            'logging.channels.single.level' => 'debug',
            'logging.channels.daily.level' => 'debug',
        ]);
        Log::forgetChannel('single');
        Log::forgetChannel('daily');
        Log::forgetChannel('stack');

        $this->sftp = new FakeCloudwaysSftpClient;
        $this->app->instance(CloudwaysSftpClient::class, $this->sftp);

        Log::listen(function (MessageLogged $event): void {
            $this->logs[] = $event;
        });
    }

    public function test_prints_benpower_php_read_from_app_symlink_without_secrets(): void
    {
        $monitor = $this->benpowerMonitor('8.1');

        $this->sftp->links['/home/master/applications/sysuser1/.cw/bin/php'] = '/usr/bin/php8.4';

        Http::fake(function ($request) {
            if (str_contains($request->url(), '/server/manage/settings')) {
                return Http::response([
                    'status' => true,
                    'settings' => [
                        'package_versions' => [
                            'php' => '8.1',
                        ],
                    ],
                ]);
            }

            return Http::response($this->benpowerServersPayload());
        });

        $this->artisan('cloudways:test-app-php')
            ->assertSuccessful()
            ->expectsOutputToContain('Monitor: Benpower')
            ->expectsOutputToContain('URL: https://www.benpower.example')
            ->expectsOutputToContain('PHP salvato: 8.1')
            ->expectsOutputToContain('Credenziali SSH: sì')
            ->expectsOutputToContain('Percorso: applications/sysuser1/.cw/bin/php')
            ->expectsOutputToContain('Versione file: 8.4')
            ->expectsOutputToContain('Default server: 8.1')
            ->doesntExpectOutputToContain('master-secret')
            ->doesntExpectOutputToContain('test-token')
            ->doesntExpectOutputToContain('app-secret');

        $this->assertSame('8.1', $monitor->fresh()->php_version);
        $this->assertSame('master_user', $this->sftp->connections[0]['username']);
        $this->assertContains(
            'applications/sysuser1/.cw/bin/php',
            array_column($this->sftp->operations, 'path'),
        );
        $this->assertContains(
            '/home/master/applications/sysuser1/.cw/bin/php',
            array_column($this->sftp->operations, 'path'),
        );
        $this->assertLogsDoNotContainSecrets();

        $phpLog = $this->phpLog('Test PHP applicazione Cloudways');
        $this->assertNotNull($phpLog);
        $this->assertSame('Benpower', $phpLog->context['monitor']);
        $this->assertTrue($phpLog->context['credentials_found']);
        $this->assertSame('/home/master/applications/sysuser1/.cw/bin/php', $phpLog->context['path']);
        $this->assertContains(
            'applications/sysuser1/.cw/bin/php',
            $phpLog->context['paths_tried'],
        );
        $this->assertContains(
            '/home/master/applications/sysuser1/.cw/bin/php',
            $phpLog->context['paths_tried'],
        );
        $this->assertSame('8.4', $phpLog->context['file_version']);
        $this->assertSame('8.1', $phpLog->context['server_default']);
        $this->assertNull($phpLog->context['fallback']);
    }

    public function test_prints_server_default_fallback_when_app_files_are_missing(): void
    {
        $this->benpowerMonitor('8.1');

        Http::fake(function ($request) {
            if (str_contains($request->url(), '/server/manage/settings')) {
                return Http::response([
                    'status' => true,
                    'settings' => [
                        'package_versions' => [
                            'php' => '8.1',
                        ],
                    ],
                ]);
            }

            return Http::response($this->benpowerServersPayload());
        });

        $this->artisan('cloudways:test-app-php benpower')
            ->assertSuccessful()
            ->expectsOutputToContain('Monitor: Benpower')
            ->expectsOutputToContain('Credenziali SSH: sì')
            ->expectsOutputToContain('/home/master/applications/sysuser1/.cw/bin/php')
            ->expectsOutputToContain('Versione file: —')
            ->expectsOutputToContain('Default server: 8.1')
            ->expectsOutputToContain('Fallback: default server')
            ->expectsOutputToContain('Motivo: file PHP applicazione non trovati')
            ->doesntExpectOutputToContain('master-secret');

        $phpLog = $this->phpLog('Test PHP applicazione Cloudways');
        $this->assertNotNull($phpLog);
        $this->assertSame('default server', $phpLog->context['fallback']);
        $this->assertSame('file PHP applicazione non trovati', $phpLog->context['reason']);
        $this->assertLogsDoNotContainSecrets();
    }

    public function test_reports_missing_ssh_credentials_without_printing_secrets(): void
    {
        $this->benpowerMonitor('8.2');

        Http::fake(function ($request) {
            if (str_contains($request->url(), '/app/creds')) {
                return Http::response(['app_creds' => []]);
            }

            if (str_contains($request->url(), '/server/manage/settings')) {
                return Http::response([
                    'status' => true,
                    'settings' => [
                        'package_versions' => [
                            'php' => '8.1',
                        ],
                    ],
                ]);
            }

            $payload = $this->benpowerServersPayload();
            $payload['servers'][0]['master_password'] = '********';
            unset($payload['servers'][0]['apps'][0]['sys_password']);

            return Http::response($payload);
        });

        $this->artisan('cloudways:test-app-php Benpower')
            ->assertSuccessful()
            ->expectsOutputToContain('PHP salvato: 8.2')
            ->expectsOutputToContain('Credenziali SSH: no')
            ->expectsOutputToContain('Percorso: —')
            ->expectsOutputToContain('Versione file: —')
            ->expectsOutputToContain('Default server: 8.1')
            ->expectsOutputToContain('Fallback: php_version già salvato')
            ->expectsOutputToContain('Motivo: credenziali SSH mancanti')
            ->doesntExpectOutputToContain('********')
            ->doesntExpectOutputToContain('test-token');

        $this->assertSame([], $this->sftp->connections);

        $phpLog = $this->phpLog('Test PHP applicazione Cloudways');
        $this->assertNotNull($phpLog);
        $this->assertFalse($phpLog->context['credentials_found']);
        $this->assertSame('php_version già salvato', $phpLog->context['fallback']);
        $this->assertLogsDoNotContainSecrets();
    }

    public function test_reads_php_with_env_ssh_credentials_when_api_passwords_are_masked(): void
    {
        $this->benpowerMonitor('8.2');

        config([
            'cloudways.ssh_credentials' => CloudwaysEnvSshFixtures::credentials(),
        ]);

        $this->sftp->links['/home/master/applications/sysuser1/.cw/bin/php'] = '/usr/bin/php8.4';

        Http::fake(function ($request) {
            if (str_contains($request->url(), '/app/creds')) {
                return Http::response(['app_creds' => []]);
            }

            if (str_contains($request->url(), '/server/manage/settings')) {
                return Http::response([
                    'status' => true,
                    'settings' => [
                        'package_versions' => [
                            'php' => '8.1',
                        ],
                    ],
                ]);
            }

            $payload = $this->benpowerServersPayload();
            $payload['servers'][0]['master_password'] = '********';
            unset($payload['servers'][0]['apps'][0]['sys_password']);

            return Http::response($payload);
        });

        $this->artisan('cloudways:test-app-php Benpower')
            ->assertSuccessful()
            ->expectsOutputToContain('Credenziali SSH: sì')
            ->expectsOutputToContain('Versione file: 8.4')
            ->doesntExpectOutputToContain(CloudwaysEnvSshFixtures::publimediaSecret())
            ->doesntExpectOutputToContain(CloudwaysEnvSshFixtures::publimedia02Secret())
            ->doesntExpectOutputToContain('********')
            ->doesntExpectOutputToContain('test-token');

        $this->assertSame(CloudwaysEnvSshFixtures::publimediaUser(), $this->sftp->connections[0]['username']);
        $this->assertSame(CloudwaysEnvSshFixtures::publimediaSecret(), $this->sftp->connections[0]['password']);

        $phpLog = $this->phpLog('Test PHP applicazione Cloudways');
        $this->assertNotNull($phpLog);
        $this->assertTrue($phpLog->context['credentials_found']);
        $this->assertSame(CloudwaysEnvSshFixtures::publimediaUser(), $phpLog->context['ssh_user']);
        $this->assertSame('env', $phpLog->context['ssh_user_kind']);
        $this->assertLogsDoNotContainSecrets();
    }

    public function test_sync_logs_php_fallback_without_secrets(): void
    {
        $this->benpowerMonitor(null);

        Http::fake(function ($request) {
            if (str_contains($request->url(), '/server/manage/settings')) {
                return Http::response([
                    'status' => true,
                    'settings' => [
                        'package_versions' => [
                            'php' => '8.1',
                        ],
                    ],
                ]);
            }

            return Http::response($this->benpowerServersPayload());
        });

        $this->artisan('cloudways:sync-monitor-urls')
            ->assertSuccessful()
            ->expectsOutputToContain('aggiornati: 0');

        $phpLog = $this->phpLog('Versione PHP applicazione Cloudways');
        $this->assertNotNull($phpLog);
        $this->assertSame('Benpower', $phpLog->context['monitor']);
        $this->assertTrue($phpLog->context['credentials_found']);
        $this->assertContains(
            '/home/master/applications/sysuser1/.cw/bin/php',
            $phpLog->context['paths_tried'],
        );
        $this->assertSame('8.1', $phpLog->context['version']);
        $this->assertSame('default server', $phpLog->context['fallback']);
        $this->assertSame('file PHP applicazione non trovati', $phpLog->context['reason']);
        $this->assertLogsDoNotContainSecrets();
    }

    private function benpowerMonitor(?string $phpVersion): Monitor
    {
        $publimedia = StatusPage::query()->create([
            'name' => 'Publimedia',
            'title' => 'Publimedia Status',
            'slug' => 'publimedia',
            'is_default' => false,
        ]);

        return Monitor::query()->create([
            'name' => 'Benpower',
            'url' => 'https://www.benpower.example',
            'status' => MonitorStatus::Unknown,
            'valid_status_codes' => [200],
            'status_page_id' => $publimedia->id,
            'cloudways_server_id' => '50482',
            'cloudways_app_id' => '131933',
            'php_version' => $phpVersion,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function benpowerServersPayload(): array
    {
        return [
            'status' => true,
            'servers' => [
                [
                    'id' => '50482',
                    'label' => 'Publimedia',
                    'public_ip' => '11.62.111.11',
                    'server_fqdn' => '11111-50482.cloudwaysapps.com',
                    'master_user' => 'master_user',
                    'master_password' => 'master-secret',
                    'apps' => [
                        [
                            'id' => '131933',
                            'label' => 'Benpower',
                            'application' => 'wordpress',
                            'app_version' => '6.7.2',
                            'app_fqdn' => 'wordpress-50482-131933.cloudwaysapps.com',
                            'sys_user' => 'sysuser1',
                            'sys_password' => 'app-secret',
                            'cname' => 'www.benpower.example',
                            'aliases' => [],
                            'server_id' => '50482',
                        ],
                    ],
                ],
            ],
        ];
    }

    private function phpLog(string $message): ?MessageLogged
    {
        foreach ($this->logs as $log) {
            if ($log->message === $message) {
                return $log;
            }
        }

        return null;
    }

    private function assertLogsDoNotContainSecrets(): void
    {
        $encoded = json_encode(array_map(
            fn (MessageLogged $log): array => [
                'message' => $log->message,
                'context' => $log->context,
            ],
            $this->logs,
        ));

        $this->assertIsString($encoded);
        $this->assertStringNotContainsString('master-secret', $encoded);
        $this->assertStringNotContainsString('app-secret', $encoded);
        $this->assertStringNotContainsString(CloudwaysEnvSshFixtures::publimediaSecret(), $encoded);
        $this->assertStringNotContainsString(CloudwaysEnvSshFixtures::publimedia02Secret(), $encoded);
        $this->assertStringNotContainsString('test-token', $encoded);
        $this->assertStringNotContainsString('********', $encoded);
    }
}
