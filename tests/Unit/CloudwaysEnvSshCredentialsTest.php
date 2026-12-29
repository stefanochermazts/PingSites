<?php

namespace Tests\Unit;

use App\Services\Cloudways\CloudwaysEnvSshCredentials;
use Tests\Support\CloudwaysEnvSshFixtures;
use Tests\TestCase;

class CloudwaysEnvSshCredentialsTest extends TestCase
{
    public function test_resolves_publimedia_and_publimedia01_labels(): void
    {
        $this->configureEnvCredentials();

        $expected = [
            'user' => CloudwaysEnvSshFixtures::publimediaUser(),
            'password' => CloudwaysEnvSshFixtures::publimediaSecret(),
        ];

        $this->assertSame($expected, CloudwaysEnvSshCredentials::forServer(['label' => 'Publimedia']));
        $this->assertSame($expected, CloudwaysEnvSshCredentials::forServer(['label' => 'Publimedia01']));
    }

    public function test_resolves_publimedia02_label_case_insensitively(): void
    {
        $this->configureEnvCredentials();

        $credentials = CloudwaysEnvSshCredentials::forServer(['label' => 'PUBLIMEDIA02']);

        $this->assertSame([
            'user' => CloudwaysEnvSshFixtures::publimedia02User(),
            'password' => CloudwaysEnvSshFixtures::publimedia02Secret(),
        ], $credentials);
    }

    public function test_returns_null_when_password_is_missing_or_masked(): void
    {
        config([
            'cloudways.ssh_credentials' => [
                [
                    'labels' => ['publimedia', 'publimedia01'],
                    'user' => CloudwaysEnvSshFixtures::publimediaUser(),
                    'password' => '********',
                ],
            ],
        ]);

        $this->assertNull(CloudwaysEnvSshCredentials::forServer(['label' => 'Publimedia']));
    }

    public function test_returns_null_for_unrelated_labels(): void
    {
        $this->configureEnvCredentials();

        $this->assertNull(CloudwaysEnvSshCredentials::forServer(['label' => 'Devisia']));
        $this->assertNull(CloudwaysEnvSshCredentials::forServer(['label' => '']));
    }

    private function configureEnvCredentials(): void
    {
        config([
            'cloudways.ssh_credentials' => CloudwaysEnvSshFixtures::credentials(),
        ]);
    }
}
