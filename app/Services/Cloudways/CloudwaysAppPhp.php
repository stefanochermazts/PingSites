<?php

namespace App\Services\Cloudways;

class CloudwaysAppPhp
{
    /**
     * PHP version assigned to a Cloudways application.
     *
     * GET /server nests apps with a per-app `php_version`. That is distinct from
     * GET /server/manage/settings, which only exposes the server default PHP.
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
