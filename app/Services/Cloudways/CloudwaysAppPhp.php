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
     * should read the application files over SSH, then fall back to
     * GET /server/manage/settings.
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

    /**
     * PHP version from the Cloudways `.cw/bin/php` symlink target.
     *
     * Example: `/usr/bin/php8.4` → `8.4`.
     */
    public static function fromBinaryPath(string $path): ?string
    {
        $base = basename(str_replace('\\', '/', trim($path)));
        if ($base === '' || $base === '.' || $base === '..') {
            return null;
        }

        if (preg_match('/^php(?:-fpm)?(\d+)\.(\d+)(?:\.(\d+))?$/i', $base, $matches) === 1) {
            return isset($matches[3]) && $matches[3] !== ''
                ? $matches[1].'.'.$matches[2].'.'.$matches[3]
                : $matches[1].'.'.$matches[2];
        }

        if (preg_match('/^php(\d)(\d)$/i', $base, $matches) === 1) {
            return $matches[1].'.'.$matches[2];
        }

        $normalized = self::normalize($base);

        return $normalized !== $base ? $normalized : null;
    }

    /**
     * PHP version from the Cloudways `.php_version` file.
     */
    public static function fromPhpVersionFile(string $contents): ?string
    {
        $line = trim(strtok($contents, "\r\n") ?: '');
        if ($line === '') {
            return null;
        }

        if (preg_match('/^(?:php)?\s*(\d)(\d)$/i', $line, $matches) === 1) {
            return $matches[1].'.'.$matches[2];
        }

        return self::fromBinaryPath($line) ?? self::normalize($line);
    }

    public static function usableSecret(mixed $value): ?string
    {
        $secret = CloudwaysAppUrl::stringValue($value);
        if ($secret === '' || preg_match('/^\*+$/', $secret) === 1) {
            return null;
        }

        return $secret;
    }

    public static function normalize(mixed $value): ?string
    {
        $version = CloudwaysAppUrl::stringValue($value);

        if ($version === '') {
            return null;
        }

        if (preg_match('/^(?:php)?\s*(\d+\.\d+(?:\.\d+)?)$/i', $version, $matches) === 1) {
            return $matches[1];
        }

        if (preg_match('/^(?:php)?\s*(\d)(\d)$/i', $version, $matches) === 1) {
            return $matches[1].'.'.$matches[2];
        }

        return $version;
    }
}
