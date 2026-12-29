<?php

namespace App\Services\Cloudways;

class CloudwaysEnvSshCredentials
{
    /**
     * SSH login from .env for a Cloudways server label.
     *
     * Publimedia / Publimedia01 use CLOUDWAYS_PUBLIMEDIA_SSH_*.
     * Publimedia02 uses CLOUDWAYS_PUBLIMEDIA02_SSH_*.
     * Matching is case-insensitive. Host and sys_user still come from the API.
     *
     * @param  array<string, mixed>  $server
     * @return array{user: string, password: string}|null
     */
    public static function forServer(array $server): ?array
    {
        $label = mb_strtolower(CloudwaysAppUrl::stringValue($server['label'] ?? null));
        if ($label === '') {
            return null;
        }

        $entries = config('cloudways.ssh_credentials', []);
        if (! is_array($entries)) {
            return null;
        }

        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $labels = $entry['labels'] ?? [];
            if (! is_array($labels) || ! self::labelMatches($label, $labels)) {
                continue;
            }

            $user = CloudwaysAppPhp::usableSecret($entry['user'] ?? null);
            $password = CloudwaysAppPhp::usableSecret($entry['password'] ?? null);
            if ($user === null || $password === null) {
                return null;
            }

            return [
                'user' => $user,
                'password' => $password,
            ];
        }

        return null;
    }

    /**
     * @param  list<mixed>  $labels
     */
    private static function labelMatches(string $normalizedLabel, array $labels): bool
    {
        foreach ($labels as $label) {
            if (! is_string($label) && ! is_numeric($label)) {
                continue;
            }

            if (mb_strtolower(trim((string) $label)) === $normalizedLabel) {
                return true;
            }
        }

        return false;
    }
}
