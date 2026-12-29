<?php

namespace Tests\Feature;

use App\Enums\MonitorStatus;
use App\Models\Monitor;
use App\Models\StatusPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SyncCloudwaysMonitorUrlsCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedMonitorSettings();
        config(['cloudways.access_token' => 'test-token']);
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
}
