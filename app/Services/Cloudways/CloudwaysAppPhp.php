<?php

namespace App\Services\Cloudways;

class CloudwaysAppPhp
{
    /**
     * PHP version assigned to a Cloudways application.
     *
     * Official GET /server, GET /apps/flexible and GET /app/{appId} payloads do
     * not include a per-app PHP field. If a live app object still carries
     * `php_version` or `phpVersion`, that value is used. Otherwise the caller
     * should fall back to GET /server/manage/settings.
     *
     * @param  array<string, mixed>  $app
     */
    public static function fromApp(array $app): ?string
    {
        foreach (['php_version', 'phpVersion'] as $key) {
            $version = self::normalize($app[$key] ?? null);
            if ($version !== null) {
                return $version;
            }
        }

        return null;
    }

    /**
     * Server default PHP from GET /server/manage/settings.
     *
     * Official example: settings.package_versions.php = "8.1".
     *
     * @param  array<string, mixed>  $payload
     */
    public static function fromServerSettings(array $payload): ?string
    {
        $settings = $payload['settings'] ?? null;
        if (! is_array($settings)) {
            return null;
        }

        $packages = $settings['package_versions'] ?? null;
        if (! is_array($packages)) {
            return null;
        }

        return self::normalize($packages['php'] ?? null);
    }

    private static function normalize(mixed $value): ?string
    {
        $version = CloudwaysAppUrl::stringValue($value);

        if ($version === '') {
            return null;
        }

        if (preg_match('/^(?:php)?\s*(\d+\.\d+(?:\.\d+)?)$/i', $version, $matches) !== 1) {
            return $version;
        }

        return $matches[1];
    }
}
