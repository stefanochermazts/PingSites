<?php

namespace Tests\Feature;

use App\Enums\MonitorStatus;
use App\Models\Check;
use App\Models\Monitor;
use App\Models\StatusPage;
use App\Services\Cloudways\CloudwaysSftpClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\CloudwaysEnvSshFixtures;
use Tests\Support\FakeCloudwaysSftpClient;
use Tests\TestCase;

class SyncCloudwaysMonitorUrlsCommandTest extends TestCase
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

    public function test_updates_monitor_url_when_cloudways_url_changed(): void
    {
        $statusPage = StatusPage::query()->where('is_default', true)->firstOrFail();

        $monitor = Monitor::query()->create([
            'name' => 'Sito Cliente',
            'url' => 'https://old.example.com',
            'status' => MonitorStatus::Unknown,
            'valid_status_codes' => [200],
            'status_page_id' => $statusPage->id,
            'cloudways_server_id' => '100',
            'cloudways_app_id' => '200',
        ]);

        Http::fake([
            'https://api.cloudways.com/api/v2/server' => Http::response([
                'servers' => [
                    [
                        'id' => '100',
                        'label' => 'Publimedia01',
                        'apps' => [
                            [
                                'id' => '200',
                                'label' => 'Sito Cliente',
                                'cname' => 'www.example.com',
                                'app_fqdn' => 'wordpress-200-100.cloudwaysapps.com',
                            ],
                        ],
                    ],
                ],
            ]),
        ]);

        $this->artisan('cloudways:sync-monitor-urls')
            ->assertSuccessful()
            ->expectsOutputToContain('aggiornati: 1');

        $this->assertSame('https://www.example.com', $monitor->fresh()->url);
    }

    public function test_leaves_url_unchanged_when_cloudways_url_is_the_same(): void
    {
        $statusPage = StatusPage::query()->where('is_default', true)->firstOrFail();

        Monitor::query()->create([
            'name' => 'Sito Cliente',
            'url' => 'https://www.example.com',
            'status' => MonitorStatus::Unknown,
            'valid_status_codes' => [200],
            'status_page_id' => $statusPage->id,
            'cloudways_server_id' => '100',
            'cloudways_app_id' => '200',
        ]);

        Http::fake([
            'https://api.cloudways.com/api/v2/server' => Http::response([
                'servers' => [
                    [
                        'id' => '100',
                        'label' => 'Publimedia01',
                        'apps' => [
                            [
                                'id' => '200',
                                'label' => 'Sito Cliente',
                                'cname' => 'www.example.com',
                            ],
                        ],
                    ],
                ],
            ]),
        ]);

        $this->artisan('cloudways:sync-monitor-urls')
            ->assertSuccessful()
            ->expectsOutputToContain('invariati: 1');

        $this->assertDatabaseHas('monitors', [
            'cloudways_app_id' => '200',
            'url' => 'https://www.example.com',
        ]);
    }

    public function test_creates_new_apps_from_the_same_imported_server(): void
    {
        $statusPage = StatusPage::query()->where('is_default', true)->firstOrFail();

        Monitor::query()->create([
            'name' => 'Sito Cliente',
            'url' => 'https://www.example.com',
            'status' => MonitorStatus::Unknown,
            'valid_status_codes' => [200],
            'status_page_id' => $statusPage->id,
            'published' => true,
            'cloudways_server_id' => '100',
            'cloudways_app_id' => '200',
        ]);

        Http::fake([
            'https://api.cloudways.com/api/v2/server' => Http::response([
                'servers' => [
                    [
                        'id' => '100',
                        'label' => 'Publimedia01',
                        'apps' => [
                            [
                                'id' => '200',
                                'label' => 'Sito Cliente',
                                'cname' => 'www.example.com',
                            ],
                            [
                                'id' => '202',
                                'label' => 'Nuovo Sito',
                                'cname' => 'example.org',
                            ],
                        ],
                    ],
                    [
                        'id' => '999',
                        'label' => 'Altro Server',
                        'apps' => [
                            [
                                'id' => '1',
                                'label' => 'Altro App',
                                'cname' => 'other.example.com',
                            ],
                        ],
                    ],
                ],
            ]),
        ]);

        $this->artisan('cloudways:sync-monitor-urls')
            ->assertSuccessful()
            ->expectsOutputToContain('creati: 1');

        $this->assertDatabaseHas('monitors', [
            'name' => 'Nuovo Sito',
            'url' => 'https://example.org',
            'cloudways_server_id' => '100',
            'cloudways_app_id' => '202',
            'status_page_id' => $statusPage->id,
            'published' => true,
            'check_frequency' => 10,
            'timeout' => 10,
        ]);

        $this->assertDatabaseMissing('monitors', [
            'cloudways_server_id' => '999',
        ]);
        $this->assertDatabaseCount('monitors', 2);
    }

    public function test_removes_temporary_url_when_custom_domain_monitor_already_exists(): void
    {
        $statusPage = StatusPage::query()->where('is_default', true)->firstOrFail();

        $temporary = Monitor::query()->create([
            'name' => 'La nuova energia',
            'url' => 'https://wordpress-1633639-6599077.cloudwaysapps.com',
            'status' => MonitorStatus::Down,
            'valid_status_codes' => [200],
            'status_page_id' => $statusPage->id,
            'published' => true,
            'cloudways_server_id' => '1633639',
            'cloudways_app_id' => '6599077',
        ]);

        $canonical = Monitor::query()->create([
            'name' => 'La nuova energia',
            'url' => 'https://www.lanuovaenergia.com',
            'status' => MonitorStatus::Online,
            'valid_status_codes' => [200],
            'status_page_id' => $statusPage->id,
            'published' => true,
        ]);

        Http::fake([
            'https://api.cloudways.com/api/v2/server' => Http::response([
                'servers' => [
                    [
                        'id' => '1633639',
                        'label' => 'Publimedia01',
                        'apps' => [
                            [
                                'id' => '6599077',
                                'label' => 'La nuova energia',
                                'cname' => 'www.lanuovaenergia.com',
                                'app_fqdn' => 'wordpress-1633639-6599077.cloudwaysapps.com',
                            ],
                        ],
                    ],
                ],
            ]),
        ]);

        $this->artisan('cloudways:sync-monitor-urls')
            ->assertSuccessful()
            ->expectsOutputToContain('rimossi: 1');

        $this->assertDatabaseMissing('monitors', ['id' => $temporary->id]);
        $this->assertDatabaseHas('monitors', [
            'id' => $canonical->id,
            'url' => 'https://www.lanuovaenergia.com',
            'cloudways_server_id' => '1633639',
            'cloudways_app_id' => '6599077',
        ]);
        $this->assertDatabaseCount('monitors', 1);
    }

    public function test_removes_orphan_temporary_url_when_linked_monitor_already_has_custom_domain(): void
    {
        $statusPage = StatusPage::query()->where('is_default', true)->firstOrFail();

        Monitor::query()->create([
            'name' => 'La nuova energia',
            'url' => 'https://www.lanuovaenergia.com',
            'status' => MonitorStatus::Online,
            'valid_status_codes' => [200],
            'status_page_id' => $statusPage->id,
            'cloudways_server_id' => '1633639',
            'cloudways_app_id' => '6599077',
        ]);

        $orphan = Monitor::query()->create([
            'name' => 'La nuova energia',
            'url' => 'https://wordpress-1633639-6599077.cloudwaysapps.com',
            'status' => MonitorStatus::Down,
            'valid_status_codes' => [200],
            'status_page_id' => $statusPage->id,
        ]);

        Http::fake([
            'https://api.cloudways.com/api/v2/server' => Http::response([
                'servers' => [
                    [
                        'id' => '1633639',
                        'label' => 'Publimedia01',
                        'apps' => [
                            [
                                'id' => '6599077',
                                'label' => 'La nuova energia',
                                'cname' => 'www.lanuovaenergia.com',
                                'app_fqdn' => 'wordpress-1633639-6599077.cloudwaysapps.com',
                            ],
                        ],
                    ],
                ],
            ]),
        ]);

        $this->artisan('cloudways:sync-monitor-urls')
            ->assertSuccessful()
            ->expectsOutputToContain('rimossi: 1');

        $this->assertDatabaseMissing('monitors', ['id' => $orphan->id]);
        $this->assertDatabaseCount('monitors', 1);
    }

    public function test_keeps_temporary_url_when_it_is_still_the_public_address(): void
    {
        $statusPage = StatusPage::query()->where('is_default', true)->firstOrFail();

        $monitor = Monitor::query()->create([
            'name' => 'Staging WP',
            'url' => 'https://wordpress-201-100.cloudwaysapps.com',
            'status' => MonitorStatus::Online,
            'valid_status_codes' => [200],
            'status_page_id' => $statusPage->id,
            'cloudways_server_id' => '100',
            'cloudways_app_id' => '201',
        ]);

        Http::fake([
            'https://api.cloudways.com/api/v2/server' => Http::response([
                'servers' => [
                    [
                        'id' => '100',
                        'label' => 'Publimedia01',
                        'apps' => [
                            [
                                'id' => '201',
                                'label' => 'Staging WP',
                                'app_fqdn' => 'wordpress-201-100.cloudwaysapps.com',
                            ],
                        ],
                    ],
                ],
            ]),
        ]);

        $this->artisan('cloudways:sync-monitor-urls')
            ->assertSuccessful()
            ->expectsOutputToContain('invariati: 1');

        $this->assertDatabaseHas('monitors', [
            'id' => $monitor->id,
            'url' => 'https://wordpress-201-100.cloudwaysapps.com',
        ]);
    }

    public function test_saves_php_version_only_on_publimedia_monitors(): void
    {
        $publimedia = StatusPage::query()->create([
            'name' => 'Publimedia',
            'title' => 'Publimedia Status',
            'slug' => 'publimedia',
            'is_default' => false,
        ]);
        $default = StatusPage::query()->where('is_default', true)->firstOrFail();

        $publimediaMonitor = Monitor::query()->create([
            'name' => 'Sito Publimedia',
            'url' => 'https://www.example.com',
            'status' => MonitorStatus::Unknown,
            'valid_status_codes' => [200],
            'status_page_id' => $publimedia->id,
            'cloudways_server_id' => '100',
            'cloudways_app_id' => '200',
        ]);

        $devisiaMonitor = Monitor::query()->create([
            'name' => 'Sito Devisia',
            'url' => 'https://devisia.example.com',
            'status' => MonitorStatus::Unknown,
            'valid_status_codes' => [200],
            'status_page_id' => $default->id,
            'cloudways_server_id' => '100',
            'cloudways_app_id' => '201',
        ]);

        Http::fake([
            'https://api.cloudways.com/api/v2/server' => Http::response([
                'servers' => [
                    [
                        'id' => '100',
                        'label' => 'Publimedia01',
                        'apps' => [
                            [
                                'id' => '200',
                                'label' => 'Sito Publimedia',
                                'cname' => 'www.example.com',
                                'php_version' => '8.2',
                            ],
                            [
                                'id' => '201',
                                'label' => 'Sito Devisia',
                                'cname' => 'devisia.example.com',
                                'php_version' => '8.3',
                            ],
                        ],
                    ],
                ],
            ]),
        ]);

        $this->artisan('cloudways:sync-monitor-urls')
            ->assertSuccessful();

        $this->assertSame('8.2', $publimediaMonitor->fresh()->php_version);
        $this->assertNull($devisiaMonitor->fresh()->php_version);
        Http::assertSentCount(1);
    }

    public function test_saves_php_version_from_app_symlink_over_ssh(): void
    {
        $publimedia = StatusPage::query()->create([
            'name' => 'Publimedia',
            'title' => 'Publimedia Status',
            'slug' => 'publimedia',
            'is_default' => false,
        ]);

        $first = Monitor::query()->create([
            'name' => 'Sito Publimedia',
            'url' => 'https://www.example.com',
            'status' => MonitorStatus::Unknown,
            'valid_status_codes' => [200],
            'status_page_id' => $publimedia->id,
            'cloudways_server_id' => '50482',
            'cloudways_app_id' => '131933',
        ]);

        $second = Monitor::query()->create([
            'name' => 'Altro Sito Publimedia',
            'url' => 'https://altro.example.com',
            'status' => MonitorStatus::Unknown,
            'valid_status_codes' => [200],
            'status_page_id' => $publimedia->id,
            'cloudways_server_id' => '50482',
            'cloudways_app_id' => '131934',
        ]);

        $this->sftp->links['/home/master/applications/sysuser1/.cw/bin/php'] = '/usr/bin/php8.4';
        $this->sftp->links['/home/master/applications/sysuser2/.cw/bin/php'] = '/usr/bin/php8.2';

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

            return Http::response($this->publimediaServersPayload());
        });

        $this->artisan('cloudways:sync-monitor-urls')
            ->assertSuccessful();

        $this->assertSame('8.4', $first->fresh()->php_version);
        $this->assertSame('8.2', $second->fresh()->php_version);
        Http::assertSentCount(1);
        $this->assertCount(1, $this->sftp->connections);
        $this->assertSame('master_user', $this->sftp->connections[0]['username']);
    }

    public function test_saves_php_version_from_server_settings_when_app_file_read_fails(): void
    {
        $publimedia = StatusPage::query()->create([
            'name' => 'Publimedia',
            'title' => 'Publimedia Status',
            'slug' => 'publimedia',
            'is_default' => false,
        ]);

        $first = Monitor::query()->create([
            'name' => 'Sito Publimedia',
            'url' => 'https://www.example.com',
            'status' => MonitorStatus::Unknown,
            'valid_status_codes' => [200],
            'status_page_id' => $publimedia->id,
            'cloudways_server_id' => '50482',
            'cloudways_app_id' => '131933',
        ]);

        $second = Monitor::query()->create([
            'name' => 'Altro Sito Publimedia',
            'url' => 'https://altro.example.com',
            'status' => MonitorStatus::Unknown,
            'valid_status_codes' => [200],
            'status_page_id' => $publimedia->id,
            'cloudways_server_id' => '50482',
            'cloudways_app_id' => '131934',
        ]);

        Http::fake(function ($request) {
            if (str_contains($request->url(), '/server/manage/settings')) {
                return Http::response([
                    'status' => true,
                    'settings' => [
                        'package_versions' => [
                            'php' => '8.1',
                            'platform' => 'debian11',
                            'mariadb' => '10.6',
                            'redis' => 'latest',
                            'elasticsearch' => '7.17',
                            'imunify360' => 'enable',
                        ],
                    ],
                ]);
            }

            return Http::response($this->publimediaServersPayload());
        });

        $this->artisan('cloudways:sync-monitor-urls')
            ->assertSuccessful();

        $this->assertSame('8.1', $first->fresh()->php_version);
        $this->assertSame('8.1', $second->fresh()->php_version);

        Http::assertSent(function ($request): bool {
            return str_contains($request->url(), '/server/manage/settings')
                && (string) $request['server_id'] === '50482';
        });
        Http::assertSentCount(2);
    }

    public function test_leaves_previous_php_version_when_ssh_credentials_are_missing(): void
    {
        $publimedia = StatusPage::query()->create([
            'name' => 'Publimedia',
            'title' => 'Publimedia Status',
            'slug' => 'publimedia',
            'is_default' => false,
        ]);

        $monitor = Monitor::query()->create([
            'name' => 'Sito Publimedia',
            'url' => 'https://www.example.com',
            'status' => MonitorStatus::Unknown,
            'valid_status_codes' => [200],
            'status_page_id' => $publimedia->id,
            'cloudways_server_id' => '50482',
            'cloudways_app_id' => '131933',
            'php_version' => '8.3',
        ]);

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

            $payload = $this->publimediaServersPayload();
            $payload['servers'][0]['master_password'] = '********';

            return Http::response($payload);
        });

        $this->artisan('cloudways:sync-monitor-urls')
            ->assertSuccessful();

        $this->assertSame('8.3', $monitor->fresh()->php_version);
        Http::assertNotSent(function ($request): bool {
            return str_contains($request->url(), '/server/manage/settings');
        });
        $this->assertSame([], $this->sftp->connections);
    }

    public function test_reads_php_version_with_env_ssh_credentials_when_api_passwords_are_masked(): void
    {
        $publimedia = StatusPage::query()->create([
            'name' => 'Publimedia',
            'title' => 'Publimedia Status',
            'slug' => 'publimedia',
            'is_default' => false,
        ]);

        $monitor = Monitor::query()->create([
            'name' => 'Sito Publimedia',
            'url' => 'https://www.example.com',
            'status' => MonitorStatus::Unknown,
            'valid_status_codes' => [200],
            'status_page_id' => $publimedia->id,
            'cloudways_server_id' => '50482',
            'cloudways_app_id' => '131933',
            'php_version' => '8.3',
        ]);

        config([
            'cloudways.ssh_credentials' => CloudwaysEnvSshFixtures::credentials(),
        ]);

        $this->sftp->links['/home/master/applications/sysuser1/.cw/bin/php'] = '/usr/bin/php8.4';

        Http::fake(function ($request) {
            if (str_contains($request->url(), '/app/creds')) {
                return Http::response(['app_creds' => []]);
            }

            $payload = $this->publimediaServersPayload();
            $payload['servers'][0]['master_password'] = '********';

            return Http::response($payload);
        });

        $this->artisan('cloudways:sync-monitor-urls')
            ->assertSuccessful();

        $this->assertSame('8.4', $monitor->fresh()->php_version);
        $this->assertSame(CloudwaysEnvSshFixtures::publimediaUser(), $this->sftp->connections[0]['username']);
        $this->assertSame(CloudwaysEnvSshFixtures::publimediaSecret(), $this->sftp->connections[0]['password']);
        $this->assertSame('11.62.111.11', $this->sftp->connections[0]['host']);
    }

    public function test_leaves_php_version_empty_when_get_server_omits_it_and_settings_fail(): void
    {
        $publimedia = StatusPage::query()->create([
            'name' => 'Publimedia',
            'title' => 'Publimedia Status',
            'slug' => 'publimedia',
            'is_default' => false,
        ]);

        $monitor = Monitor::query()->create([
            'name' => 'Sito Publimedia',
            'url' => 'https://www.example.com',
            'status' => MonitorStatus::Unknown,
            'valid_status_codes' => [200],
            'status_page_id' => $publimedia->id,
            'cloudways_server_id' => '50482',
            'cloudways_app_id' => '131933',
        ]);

        Http::fake(function ($request) {
            if (str_contains($request->url(), '/server/manage/settings')) {
                return Http::response(['message' => 'Unauthorized'], 401);
            }

            $payload = $this->publimediaServersPayload();
            $payload['servers'][0]['apps'] = [$payload['servers'][0]['apps'][0]];

            return Http::response($payload);
        });

        $this->artisan('cloudways:sync-monitor-urls')
            ->assertSuccessful();

        $this->assertNull($monitor->fresh()->php_version);
    }

    public function test_imports_publimedia02_server_apps_onto_publimedia_page_without_touching_devisia(): void
    {
        $devisia = StatusPage::query()->where('is_default', true)->firstOrFail();
        $publimedia = StatusPage::query()->create([
            'name' => 'Publimedia',
            'title' => 'Publimedia Status',
            'slug' => 'publimedia',
            'is_default' => false,
        ]);

        $devisiaMonitor = Monitor::query()->create([
            'name' => 'Sito Devisia',
            'url' => 'https://devisia.example.com',
            'status' => MonitorStatus::Online,
            'valid_status_codes' => [200],
            'status_page_id' => $devisia->id,
            'published' => true,
            'cloudways_server_id' => '50',
            'cloudways_app_id' => '90',
        ]);

        Http::fake([
            'https://api.cloudways.com/api/v2/server' => Http::response([
                'servers' => [
                    [
                        'id' => '50',
                        'label' => 'Devisia',
                        'apps' => [
                            [
                                'id' => '90',
                                'label' => 'Sito Devisia',
                                'cname' => 'devisia.example.com',
                            ],
                        ],
                    ],
                    [
                        'id' => '200',
                        'label' => 'publimedia02',
                        'apps' => [
                            [
                                'id' => '301',
                                'label' => 'Sito Publimedia02',
                                'cname' => 'nuovo.publimedia.example',
                            ],
                            [
                                'id' => '302',
                                'label' => 'Staging Publimedia02',
                                'app_fqdn' => 'wordpress-302-200.cloudwaysapps.com',
                            ],
                        ],
                    ],
                    [
                        'id' => '999',
                        'label' => 'Altro Server',
                        'apps' => [
                            [
                                'id' => '1',
                                'label' => 'Altro App',
                                'cname' => 'other.example.com',
                            ],
                        ],
                    ],
                ],
            ]),
        ]);

        $this->artisan('cloudways:sync-monitor-urls')
            ->assertSuccessful()
            ->expectsOutputToContain('creati: 2');

        $this->assertDatabaseHas('monitors', [
            'name' => 'Sito Publimedia02',
            'url' => 'https://nuovo.publimedia.example',
            'cloudways_server_id' => '200',
            'cloudways_app_id' => '301',
            'status_page_id' => $publimedia->id,
            'published' => true,
        ]);
        $this->assertDatabaseHas('monitors', [
            'name' => 'Staging Publimedia02',
            'url' => 'https://wordpress-302-200.cloudwaysapps.com',
            'cloudways_server_id' => '200',
            'cloudways_app_id' => '302',
            'status_page_id' => $publimedia->id,
        ]);

        $this->assertDatabaseHas('monitors', [
            'id' => $devisiaMonitor->id,
            'name' => 'Sito Devisia',
            'url' => 'https://devisia.example.com',
            'status_page_id' => $devisia->id,
            'cloudways_server_id' => '50',
            'cloudways_app_id' => '90',
        ]);
        $this->assertDatabaseMissing('monitors', [
            'cloudways_server_id' => '999',
        ]);
        $this->assertSame(1, Monitor::query()->where('status_page_id', $devisia->id)->count());
        $this->assertSame(2, Monitor::query()->where('status_page_id', $publimedia->id)->count());
        $this->assertDatabaseCount('monitors', 3);
    }

    public function test_skips_when_access_token_is_missing(): void
    {
        config(['cloudways.access_token' => null]);

        $this->artisan('cloudways:sync-monitor-urls')
            ->assertSuccessful()
            ->expectsOutputToContain('Access token Cloudways mancante');

        Http::assertNothingSent();
    }

    public function test_archives_missing_publimedia_app_and_keeps_checks(): void
    {
        $devisia = StatusPage::query()->where('is_default', true)->firstOrFail();
        $publimedia = StatusPage::query()->create([
            'name' => 'Publimedia',
            'title' => 'Publimedia Status',
            'slug' => 'publimedia',
            'is_default' => false,
        ]);

        $missing = Monitor::query()->create([
            'name' => 'Sito Rimosso',
            'url' => 'https://rimosso.example.com',
            'status' => MonitorStatus::Online,
            'valid_status_codes' => [200],
            'status_page_id' => $publimedia->id,
            'published' => true,
            'cloudways_server_id' => '100',
            'cloudways_app_id' => '200',
        ]);

        $kept = Monitor::query()->create([
            'name' => 'Sito Attivo',
            'url' => 'https://attivo.example.com',
            'status' => MonitorStatus::Online,
            'valid_status_codes' => [200],
            'status_page_id' => $publimedia->id,
            'published' => true,
            'cloudways_server_id' => '100',
            'cloudways_app_id' => '201',
        ]);

        $unlinked = Monitor::query()->create([
            'name' => 'Sito Senza Cloudways',
            'url' => 'https://manuale.example.com',
            'status' => MonitorStatus::Online,
            'valid_status_codes' => [200],
            'status_page_id' => $publimedia->id,
            'published' => true,
        ]);

        $devisiaMonitor = Monitor::query()->create([
            'name' => 'Sito Devisia',
            'url' => 'https://devisia.example.com',
            'status' => MonitorStatus::Online,
            'valid_status_codes' => [200],
            'status_page_id' => $devisia->id,
            'published' => true,
            'cloudways_server_id' => '50',
            'cloudways_app_id' => '90',
        ]);

        $check = Check::query()->create([
            'monitor_id' => $missing->id,
            'success' => true,
            'http_code' => 200,
            'response_time_ms' => 80,
            'checked_at' => now()->subMinute(),
        ]);

        Http::fake([
            'https://api.cloudways.com/api/v2/server' => Http::response([
                'servers' => [
                    [
                        'id' => '100',
                        'label' => 'Publimedia01',
                        'apps' => [
                            [
                                'id' => '201',
                                'label' => 'Sito Attivo',
                                'cname' => 'attivo.example.com',
                            ],
                        ],
                    ],
                    [
                        'id' => '50',
                        'label' => 'Devisia',
                        'apps' => [],
                    ],
                ],
            ]),
        ]);

        $this->artisan('cloudways:sync-monitor-urls')
            ->assertSuccessful()
            ->expectsOutputToContain('archiviati: 1');

        $this->assertSoftDeleted('monitors', ['id' => $missing->id]);
        $this->assertDatabaseHas('checks', ['id' => $check->id, 'monitor_id' => $missing->id]);
        $this->assertNull($kept->fresh()->deleted_at);
        $this->assertNull($unlinked->fresh()->deleted_at);
        $this->assertNull($devisiaMonitor->fresh()->deleted_at);
        $this->assertDatabaseHas('monitors', [
            'id' => $devisiaMonitor->id,
            'cloudways_app_id' => '90',
            'deleted_at' => null,
        ]);
    }

    public function test_does_not_archive_when_cloudways_api_fails(): void
    {
        $publimedia = StatusPage::query()->create([
            'name' => 'Publimedia',
            'title' => 'Publimedia Status',
            'slug' => 'publimedia',
            'is_default' => false,
        ]);

        $monitor = Monitor::query()->create([
            'name' => 'Sito Publimedia',
            'url' => 'https://www.example.com',
            'status' => MonitorStatus::Online,
            'valid_status_codes' => [200],
            'status_page_id' => $publimedia->id,
            'published' => true,
            'cloudways_server_id' => '100',
            'cloudways_app_id' => '200',
        ]);

        Http::fake([
            'https://api.cloudways.com/api/v2/server' => Http::response(['error' => 'unavailable'], 500),
        ]);

        $this->artisan('cloudways:sync-monitor-urls')
            ->assertFailed();

        $this->assertNull($monitor->fresh()->deleted_at);
        $this->assertDatabaseHas('monitors', [
            'id' => $monitor->id,
            'cloudways_app_id' => '200',
            'deleted_at' => null,
        ]);
    }

    public function test_restores_publimedia_monitor_when_app_returns(): void
    {
        $publimedia = StatusPage::query()->create([
            'name' => 'Publimedia',
            'title' => 'Publimedia Status',
            'slug' => 'publimedia',
            'is_default' => false,
        ]);

        $monitor = Monitor::query()->create([
            'name' => 'Sito Publimedia',
            'url' => 'https://www.example.com',
            'status' => MonitorStatus::Online,
            'valid_status_codes' => [200],
            'status_page_id' => $publimedia->id,
            'published' => true,
            'cloudways_server_id' => '100',
            'cloudways_app_id' => '200',
        ]);

        Http::fake([
            'https://api.cloudways.com/api/v2/server' => Http::sequence()
                ->push([
                    'servers' => [
                        [
                            'id' => '100',
                            'label' => 'Publimedia01',
                            'apps' => [],
                        ],
                    ],
                ])
                ->push([
                    'servers' => [
                        [
                            'id' => '100',
                            'label' => 'Publimedia01',
                            'apps' => [
                                [
                                    'id' => '200',
                                    'label' => 'Sito Publimedia',
                                    'cname' => 'www.example.com',
                                ],
                            ],
                        ],
                    ],
                ]),
        ]);

        $this->artisan('cloudways:sync-monitor-urls')
            ->assertSuccessful()
            ->expectsOutputToContain('archiviati: 1');

        $this->assertSoftDeleted('monitors', ['id' => $monitor->id]);

        $this->artisan('cloudways:sync-monitor-urls')
            ->assertSuccessful()
            ->expectsOutputToContain('creati: 0, collegati: 0, rimossi: 0, archiviati: 0');

        $this->assertDatabaseHas('monitors', [
            'id' => $monitor->id,
            'cloudways_server_id' => '100',
            'cloudways_app_id' => '200',
            'deleted_at' => null,
        ]);
        $this->assertSame(1, Monitor::withTrashed()->count());
        $this->assertFalse($monitor->fresh()->trashed());
    }

    /**
     * @return array<string, mixed>
     */
    private function publimediaServersPayload(): array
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
                            'label' => 'Sito Publimedia',
                            'application' => 'wordpressmu',
                            'app_version' => '4.5.2',
                            'app_fqdn' => 'wordpressmu-1442-50482-131933.cloudwaysapps.com',
                            'sys_user' => 'sysuser1',
                            'cname' => 'www.example.com',
                            'aliases' => [],
                            'server_id' => '50482',
                        ],
                        [
                            'id' => '131934',
                            'label' => 'Altro Sito Publimedia',
                            'application' => 'wordpress',
                            'app_version' => '6.7.2',
                            'app_fqdn' => 'wordpress-50482-131934.cloudwaysapps.com',
                            'sys_user' => 'sysuser2',
                            'cname' => 'altro.example.com',
                            'aliases' => [],
                            'server_id' => '50482',
                        ],
                    ],
                ],
            ],
        ];
    }
}
