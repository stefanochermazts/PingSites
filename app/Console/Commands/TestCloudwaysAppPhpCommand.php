<?php

namespace App\Console\Commands;

use App\Models\Monitor;
use App\Models\StatusPage;
use App\Services\Cloudways\CloudwaysAppPhp;
use App\Services\Cloudways\CloudwaysAppPhpSshReader;
use App\Services\Cloudways\CloudwaysAppUrl;
use App\Services\Cloudways\CloudwaysClient;
use App\Services\Cloudways\CloudwaysException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class TestCloudwaysAppPhpCommand extends Command
{
    protected $signature = 'cloudways:test-app-php {site? : Nome, URL o frammento del monitor Publimedia}';

    protected $description = 'Mostra come viene letta la versione PHP di un monitor Publimedia, senza salvare modifiche';

    public function handle(CloudwaysClient $client, CloudwaysAppPhpSshReader $reader): int
    {
        try {
            $client->resolveToken();
        } catch (CloudwaysException $exception) {
            $this->warn($exception->getMessage());

            return self::FAILURE;
        }

        $site = trim((string) ($this->argument('site') ?: 'benpower'));
        $monitor = $this->findPublimediaMonitor($site);

        if ($monitor === null) {
            $this->error('Nessun monitor Publimedia trovato per "'.$site.'".');

            return self::FAILURE;
        }

        try {
            $servers = $client->listServers();
        } catch (CloudwaysException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $index = $client->indexFromServers($servers);
        $app = $index[$monitor->cloudways_server_id.':'.$monitor->cloudways_app_id] ?? null;
        $server = $this->serverById($servers, (string) $monitor->cloudways_server_id);

        $this->line('Monitor: '.$monitor->name);
        $this->line('URL: '.$monitor->url);
        $this->line('PHP salvato: '.($monitor->php_version ?: '—'));

        if (! is_array($app) || $server === []) {
            $this->line('Credenziali SSH: no');
            $this->line('Percorso: —');
            $this->line('Versione file: —');
            $this->line('Default server: —');
            $this->warn('App Cloudways non trovata per questo monitor.');
            $this->logResult($monitor, [
                'credentials_found' => false,
                'path' => null,
                'paths_tried' => [],
                'version' => null,
                'fallback' => null,
                'reason' => 'app Cloudways non trovata',
                'saved' => $monitor->php_version,
            ], warning: true);
            $reader->disconnect();

            return self::FAILURE;
        }

        $payloadVersion = CloudwaysAppPhp::fromApp($app);
        $probe = $reader->probe($server, $app);
        $reader->disconnect();

        $serverDefault = null;
        $serverDefaultError = null;
        try {
            $serverDefault = $client->serverPhpVersion((string) $monitor->cloudways_server_id);
        } catch (CloudwaysException $exception) {
            $serverDefaultError = $exception->getMessage();
        }

        $fileVersion = $probe->version;
        $fallback = null;
        $reason = $probe->failureReason;

        if ($payloadVersion !== null) {
            $fallback = 'payload app';
            $reason = 'php_version presente nel payload GET /server';
        } elseif ($probe->credentialsMissing()) {
            $fallback = 'php_version già salvato';
        } elseif (! $probe->isFound()) {
            $fallback = $serverDefault !== null ? 'default server' : null;
            if ($serverDefault === null) {
                $reason = trim(($reason ?? 'lettura file fallita').'; default server non letto');
            }
        }

        $this->line('Credenziali SSH: '.($probe->credentialsFound ? 'sì' : 'no'));
        $this->line('Percorso: '.$this->formatPaths($probe->attempts, $probe->path));
        $this->line('Versione file: '.($fileVersion ?: '—'));
        $this->line('Default server: '.($serverDefault ?: '—'));

        if ($payloadVersion !== null) {
            $this->line('PHP nel payload app: '.$payloadVersion);
        }

        if ($fallback !== null) {
            $this->line('Fallback: '.$fallback);
        }

        if ($reason !== null) {
            $this->line('Motivo: '.$reason);
        }

        if ($serverDefaultError !== null) {
            $this->warn($serverDefaultError);
        }

        $this->logResult($monitor, [
            ...$probe->logContext(),
            'version' => $fileVersion ?? $payloadVersion ?? $serverDefault,
            'file_version' => $fileVersion,
            'payload_version' => $payloadVersion,
            'server_default' => $serverDefault,
            'fallback' => $fallback,
            'reason' => $reason,
            'saved' => $monitor->php_version,
        ], warning: $fallback !== null || ! $probe->isFound());

        return self::SUCCESS;
    }

    private function findPublimediaMonitor(string $site): ?Monitor
    {
        $statusPage = StatusPage::query()
            ->where('slug', StatusPage::PUBLIMEDIA_SLUG)
            ->first();

        if ($statusPage === null) {
            return null;
        }

        $needle = mb_strtolower($site);

        $matches = Monitor::query()
            ->where('status_page_id', $statusPage->id)
            ->whereNotNull('cloudways_server_id')
            ->whereNotNull('cloudways_app_id')
            ->orderBy('id')
            ->get()
            ->filter(function (Monitor $monitor) use ($needle): bool {
                return str_contains(mb_strtolower($monitor->name), $needle)
                    || str_contains(mb_strtolower((string) $monitor->public_name), $needle)
                    || str_contains(mb_strtolower($monitor->url), $needle);
            })
            ->values();

        if ($matches->count() > 1) {
            $this->warn('Trovati '.$matches->count().' monitor, uso il primo: '.$matches->first()->name);
        }

        return $matches->first();
    }

    /**
     * @param  list<array<string, mixed>>  $servers
     * @return array<string, mixed>
     */
    private function serverById(array $servers, string $serverId): array
    {
        foreach ($servers as $server) {
            if (! is_array($server)) {
                continue;
            }

            if (CloudwaysAppUrl::stringValue($server['id'] ?? null) === $serverId) {
                return $server;
            }
        }

        return [];
    }

    /**
     * @param  list<array{path: string, source: string, version: string|null}>  $attempts
     */
    private function formatPaths(array $attempts, ?string $usedPath): string
    {
        if ($attempts === []) {
            return '—';
        }

        $paths = array_map(fn (array $attempt): string => $attempt['path'], $attempts);

        if ($usedPath !== null && ! in_array($usedPath, $paths, true)) {
            $paths[] = $usedPath;
        }

        return implode(', ', $paths);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function logResult(Monitor $monitor, array $context, bool $warning = false): void
    {
        $payload = [
            'monitor' => $monitor->name,
            'monitor_id' => $monitor->id,
            'url' => $monitor->url,
            'cloudways_server_id' => $monitor->cloudways_server_id,
            'cloudways_app_id' => $monitor->cloudways_app_id,
            ...$context,
        ];

        if ($warning) {
            Log::warning('Test PHP applicazione Cloudways', $payload);

            return;
        }

        Log::info('Test PHP applicazione Cloudways', $payload);
    }
}
