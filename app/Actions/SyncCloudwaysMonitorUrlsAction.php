<?php

namespace App\Actions;

use App\Models\Monitor;
use App\Models\StatusPage;
use App\Services\Cloudways\CloudwaysAppPhp;
use App\Services\Cloudways\CloudwaysAppPhpSshReader;
use App\Services\Cloudways\CloudwaysAppUrl;
use App\Services\Cloudways\CloudwaysClient;
use App\Services\Cloudways\CloudwaysException;
use App\Support\SsrfGuard;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class SyncCloudwaysMonitorUrlsAction
{
    /**
     * Server labels imported onto the Publimedia status page even when they have no linked monitors yet.
     *
     * @var list<string>
     */
    private const PUBLIMEDIA_SERVER_LABELS = ['publimedia', 'publimedia02'];

    public function __construct(
        private readonly CloudwaysClient $client,
        private readonly ImportCloudwaysAppsAction $import,
        private readonly SsrfGuard $ssrfGuard,
        private readonly CloudwaysAppPhpSshReader $appPhpReader,
    ) {}

    /**
     * @return array{updated: int, unchanged: int, missing: int, failed: int, created: int, linked: int, removed: int, archived: int}
     */
    public function handle(?string $accessToken = null): array
    {
        $monitors = Monitor::query()
            ->whereNotNull('cloudways_server_id')
            ->whereNotNull('cloudways_app_id')
            ->get();

        $result = [
            'updated' => 0,
            'unchanged' => 0,
            'missing' => 0,
            'failed' => 0,
            'created' => 0,
            'linked' => 0,
            'removed' => 0,
            'archived' => 0,
        ];

        $publimediaPage = StatusPage::query()
            ->where('slug', StatusPage::PUBLIMEDIA_SLUG)
            ->first();

        if ($monitors->isEmpty() && $publimediaPage === null) {
            return $result;
        }

        $servers = $this->client->listServers($accessToken);
        $index = $this->client->indexFromServers($servers);

        foreach ($monitors as $monitor) {
            $key = $monitor->cloudways_server_id.':'.$monitor->cloudways_app_id;
            $app = $index[$key] ?? null;

            if (! is_array($app)) {
                $result['missing']++;

                continue;
            }

            $url = CloudwaysAppUrl::fromApp($app);
            if ($url === null) {
                $result['failed']++;

                continue;
            }

            try {
                $this->ssrfGuard->validateUrl($url);
            } catch (InvalidArgumentException $exception) {
                Log::warning('URL Cloudways non valido, monitor non aggiornato', [
                    'monitor_id' => $monitor->id,
                    'url' => $url,
                    'error' => $exception->getMessage(),
                ]);
                $result['failed']++;

                continue;
            }

            $duplicate = $this->monitorWithUrl($url, $monitor->id);
            if ($duplicate !== null) {
                $this->mergeInto($duplicate, $monitor);
                $result['removed']++;

                continue;
            }

            if ($monitor->url === $url) {
                $result['unchanged']++;

                continue;
            }

            $previousUrl = $monitor->url;
            $monitor->url = $url;
            $monitor->save();

            Log::info('URL monitor aggiornato da Cloudways', [
                'monitor_id' => $monitor->id,
                'from' => $previousUrl,
                'to' => $url,
            ]);

            $result['updated']++;
        }

        if ($monitors->isNotEmpty()) {
            $result['removed'] += $this->removeReplacedTemporaryUrls($index);
        }

        if ($publimediaPage !== null) {
            $result['archived'] = $this->archiveMissingPublimediaMonitors($index, $publimediaPage);
            $this->restoreReturnedPublimediaMonitors($index, $publimediaPage);
        }

        if ($publimediaPage !== null) {
            $importedLabeled = $this->importPublimediaLabeledServers($servers, $publimediaPage);
            $result['created'] += $importedLabeled['created'];
            $result['linked'] += $importedLabeled['linked'];
            $result['failed'] += $importedLabeled['failed'];
        }

        $imported = $this->importNewApps(
            Monitor::query()
                ->whereNotNull('cloudways_server_id')
                ->whereNotNull('cloudways_app_id')
                ->get(),
            $index,
        );
        $result['created'] += $imported['created'];
        $result['linked'] += $imported['linked'];
        $result['failed'] += $imported['failed'];

        $this->syncPublimediaPhpVersions($servers, $index, $accessToken);

        return $result;
    }

    /**
     * @param  list<array<string, mixed>>  $servers
     * @param  array<string, array<string, mixed>>  $index
     */
    private function syncPublimediaPhpVersions(array $servers, array $index, ?string $accessToken = null): void
    {
        $statusPage = StatusPage::query()
            ->where('slug', StatusPage::PUBLIMEDIA_SLUG)
            ->first();

        if ($statusPage === null) {
            return;
        }

        $monitors = Monitor::query()
            ->where('status_page_id', $statusPage->id)
            ->whereNotNull('cloudways_server_id')
            ->whereNotNull('cloudways_app_id')
            ->get();

        $serversById = $this->serversById($servers);

        /** @var array<string, string|null> $serverPhpVersions */
        $serverPhpVersions = [];

        try {
            foreach ($monitors as $monitor) {
                $app = $index[$monitor->cloudways_server_id.':'.$monitor->cloudways_app_id] ?? null;
                if (! is_array($app)) {
                    continue;
                }

                $payloadVersion = CloudwaysAppPhp::fromApp($app);
                if ($payloadVersion !== null) {
                    $this->logPublimediaPhpSync($monitor, [
                        'credentials_found' => null,
                        'path' => null,
                        'paths_tried' => [],
                        'version' => $payloadVersion,
                        'fallback' => 'payload app',
                        'reason' => 'php_version presente nel payload GET /server',
                        'saved' => $monitor->php_version,
                    ]);
                    $this->savePublimediaPhpVersion($monitor, $payloadVersion);

                    continue;
                }

                $server = $serversById[(string) $monitor->cloudways_server_id] ?? [];
                $probe = $this->appPhpReader->probe($server, $app, $accessToken);

                if ($probe->credentialsMissing()) {
                    $this->logPublimediaPhpSync($monitor, [
                        ...$probe->logContext(),
                        'fallback' => 'php_version già salvato',
                        'saved' => $monitor->php_version,
                    ], warning: true);

                    continue;
                }

                $phpVersion = $probe->isFound() ? $probe->version : null;
                $fallback = null;
                $reason = $probe->failureReason;

                if ($phpVersion === null) {
                    $phpVersion = $this->publimediaServerPhpVersion(
                        (string) $monitor->cloudways_server_id,
                        $serverPhpVersions,
                    );
                    $fallback = $phpVersion !== null ? 'default server' : null;
                    if ($phpVersion === null) {
                        $reason = trim(($reason ?? 'lettura file fallita').'; default server non letto');
                    }
                }

                $this->logPublimediaPhpSync($monitor, [
                    ...$probe->logContext(),
                    'version' => $phpVersion,
                    'fallback' => $fallback,
                    'reason' => $reason,
                    'saved' => $monitor->php_version,
                ], warning: $fallback !== null || $phpVersion === null);

                $this->savePublimediaPhpVersion($monitor, $phpVersion);
            }
        } finally {
            $this->appPhpReader->disconnect();
        }
    }

    /**
     * @param  list<array<string, mixed>>  $servers
     * @return array<string, array<string, mixed>>
     */
    private function serversById(array $servers): array
    {
        $indexed = [];

        foreach ($servers as $server) {
            if (! is_array($server)) {
                continue;
            }

            $serverId = CloudwaysAppUrl::stringValue($server['id'] ?? null);
            if ($serverId === '') {
                continue;
            }

            $indexed[$serverId] = $server;
        }

        return $indexed;
    }

    /**
     * @param  array<string, string|null>  $serverPhpVersions
     */
    private function publimediaServerPhpVersion(string $serverId, array &$serverPhpVersions): ?string
    {
        if ($serverId === '') {
            return null;
        }

        if (array_key_exists($serverId, $serverPhpVersions)) {
            return $serverPhpVersions[$serverId];
        }

        try {
            $serverPhpVersions[$serverId] = $this->client->serverPhpVersion($serverId);
        } catch (CloudwaysException $exception) {
            Log::warning('Versione PHP Cloudways non letta dalle impostazioni server', [
                'cloudways_server_id' => $serverId,
                'error' => $exception->getMessage(),
            ]);
            $serverPhpVersions[$serverId] = null;
        }

        return $serverPhpVersions[$serverId];
    }

    private function savePublimediaPhpVersion(Monitor $monitor, ?string $phpVersion): void
    {
        if ($phpVersion === null || $monitor->php_version === $phpVersion) {
            return;
        }

        $monitor->php_version = $phpVersion;
        $monitor->save();
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function logPublimediaPhpSync(Monitor $monitor, array $context, bool $warning = false): void
    {
        $payload = [
            'monitor' => $monitor->name,
            'monitor_id' => $monitor->id,
            'cloudways_server_id' => $monitor->cloudways_server_id,
            'cloudways_app_id' => $monitor->cloudways_app_id,
            ...$context,
        ];

        if ($warning) {
            Log::warning('Versione PHP applicazione Cloudways', $payload);

            return;
        }

        Log::info('Versione PHP applicazione Cloudways', $payload);
    }

    /**
     * @param  array<string, array<string, mixed>>  $index
     */
    private function removeReplacedTemporaryUrls(array $index): int
    {
        $removed = 0;

        foreach ($index as $app) {
            $canonical = CloudwaysAppUrl::fromApp($app);
            $temporary = CloudwaysAppUrl::temporaryUrl($app);

            if ($canonical === null || $temporary === null || $canonical === $temporary) {
                continue;
            }

            $keeper = $this->monitorWithUrl($canonical);
            if ($keeper === null) {
                continue;
            }

            foreach ($this->monitorsWithUrl($temporary) as $stale) {
                if ($stale->id === $keeper->id) {
                    continue;
                }

                $this->mergeInto($keeper, $stale);
                $removed++;
            }
        }

        return $removed;
    }

    private function mergeInto(Monitor $keeper, Monitor $stale): void
    {
        if (! filled($keeper->cloudways_server_id) || ! filled($keeper->cloudways_app_id)) {
            $keeper->cloudways_server_id = $stale->cloudways_server_id;
            $keeper->cloudways_app_id = $stale->cloudways_app_id;
        }

        $stale->cloudways_server_id = null;
        $stale->cloudways_app_id = null;
        $stale->save();

        if ($keeper->isDirty()) {
            $keeper->save();
        }

        Log::info('Monitor Cloudways temporaneo rimosso dopo il passaggio al dominio proprio', [
            'kept_monitor_id' => $keeper->id,
            'removed_monitor_id' => $stale->id,
            'url' => $keeper->url,
        ]);

        $stale->forceDelete();
    }

    private function monitorWithUrl(string $url, ?int $exceptId = null): ?Monitor
    {
        return $this->monitorsWithUrl($url, $exceptId)->first();
    }

    /**
     * @return Collection<int, Monitor>
     */
    private function monitorsWithUrl(string $url, ?int $exceptId = null): Collection
    {
        return Monitor::query()
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->whereIn('url', [$url, $url.'/'])
            ->get();
    }

    /**
     * @param  Collection<int, Monitor>  $monitors
     * @param  array<string, array<string, mixed>>  $index
     * @return array{created: int, linked: int, failed: int}
     */
    private function importNewApps(Collection $monitors, array $index): array
    {
        $imported = [
            'created' => 0,
            'linked' => 0,
            'failed' => 0,
        ];

        $monitorsByServer = $monitors->groupBy('cloudways_server_id');

        foreach ($monitorsByServer as $serverId => $serverMonitors) {
            $statusPage = $this->statusPageForServer($serverMonitors);
            if ($statusPage === null) {
                continue;
            }

            $apps = [];
            $prefix = $serverId.':';

            foreach ($index as $key => $app) {
                if (str_starts_with($key, $prefix)) {
                    $apps[] = $app;
                }
            }

            if ($apps === []) {
                continue;
            }

            $result = $this->import->importApps((string) $serverId, $statusPage, $apps);
            $imported['created'] += $result['created'];
            $imported['linked'] += $result['linked'];
            $imported['failed'] += $result['failed'];
        }

        return $imported;
    }

    /**
     * @param  Collection<int, Monitor>  $serverMonitors
     */
    private function statusPageForServer(Collection $serverMonitors): ?StatusPage
    {
        $statusPageId = $serverMonitors
            ->pluck('status_page_id')
            ->filter()
            ->countBy()
            ->sortDesc()
            ->keys()
            ->first();

        if ($statusPageId === null) {
            return null;
        }

        return StatusPage::query()->find((int) $statusPageId);
    }

    /**
     * @param  array<string, array<string, mixed>>  $index
     */
    private function archiveMissingPublimediaMonitors(array $index, StatusPage $publimediaPage): int
    {
        $archived = 0;

        $monitors = Monitor::query()
            ->where('status_page_id', $publimediaPage->id)
            ->whereNotNull('cloudways_server_id')
            ->whereNotNull('cloudways_app_id')
            ->get()
            ->filter(fn (Monitor $monitor): bool => filled($monitor->cloudways_server_id) && filled($monitor->cloudways_app_id));

        foreach ($monitors as $monitor) {
            $key = $monitor->cloudways_server_id.':'.$monitor->cloudways_app_id;
            if (isset($index[$key]) && is_array($index[$key])) {
                continue;
            }

            $monitor->delete();
            $archived++;

            Log::info('Monitor Publimedia archiviato: app Cloudways non più presente', [
                'monitor_id' => $monitor->id,
                'cloudways_server_id' => $monitor->cloudways_server_id,
                'cloudways_app_id' => $monitor->cloudways_app_id,
            ]);
        }

        return $archived;
    }

    /**
     * @param  array<string, array<string, mixed>>  $index
     */
    private function restoreReturnedPublimediaMonitors(array $index, StatusPage $publimediaPage): void
    {
        $monitors = Monitor::onlyTrashed()
            ->where('status_page_id', $publimediaPage->id)
            ->whereNotNull('cloudways_server_id')
            ->whereNotNull('cloudways_app_id')
            ->get()
            ->filter(fn (Monitor $monitor): bool => filled($monitor->cloudways_server_id) && filled($monitor->cloudways_app_id));

        foreach ($monitors as $monitor) {
            $key = $monitor->cloudways_server_id.':'.$monitor->cloudways_app_id;
            if (! isset($index[$key]) || ! is_array($index[$key])) {
                continue;
            }

            $monitor->restore();

            Log::info('Monitor Publimedia ripristinato: app Cloudways di nuovo presente', [
                'monitor_id' => $monitor->id,
                'cloudways_server_id' => $monitor->cloudways_server_id,
                'cloudways_app_id' => $monitor->cloudways_app_id,
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $servers
     * @return array{created: int, linked: int, failed: int}
     */
    private function importPublimediaLabeledServers(array $servers, StatusPage $publimediaPage): array
    {
        $imported = [
            'created' => 0,
            'linked' => 0,
            'failed' => 0,
        ];

        foreach ($servers as $server) {
            if (! is_array($server) || ! $this->isPublimediaServerLabel($server['label'] ?? null)) {
                continue;
            }

            $serverId = CloudwaysAppUrl::stringValue($server['id'] ?? null);
            if ($serverId === '') {
                continue;
            }

            $result = $this->import->importApps(
                $serverId,
                $publimediaPage,
                $this->client->appsFromServer($server),
            );
            $imported['created'] += $result['created'];
            $imported['linked'] += $result['linked'];
            $imported['failed'] += $result['failed'];
        }

        return $imported;
    }

    private function isPublimediaServerLabel(mixed $label): bool
    {
        $normalized = mb_strtolower(CloudwaysAppUrl::stringValue($label));

        return in_array($normalized, self::PUBLIMEDIA_SERVER_LABELS, true);
    }
}
