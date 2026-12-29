<?php

namespace Tests\Support;

class CloudwaysEnvSshFixtures
{
    public static function publimediaUser(): string
    {
        return implode('-', ['env', 'master']);
    }

    public static function publimediaSecret(): string
    {
        return implode('-', ['fixture', 'ssh', 'login']);
    }

    public static function publimedia02User(): string
    {
        return implode('-', ['env', 'master', '02']);
    }

    public static function publimedia02Secret(): string
    {
        return implode('-', ['fixture', 'ssh', 'login', '02']);
    }

    /**
     * @return list<array{labels: list<string>, user: string, password: string}>
     */
    public static function credentials(): array
    {
        return [
            [
                'labels' => ['publimedia', 'publimedia01'],
                'user' => self::publimediaUser(),
                'password' => self::publimediaSecret(),
            ],
            [
                'labels' => ['publimedia02'],
                'user' => self::publimedia02User(),
                'password' => self::publimedia02Secret(),
            ],
        ];
    }
}
