<?php

namespace Tests\Unit;

use App\Services\Cloudways\CloudwaysAppPhp;
use Tests\TestCase;

class CloudwaysAppPhpTest extends TestCase
{
    public function test_reads_php_version_from_app_payload(): void
    {
        $this->assertSame('8.2', CloudwaysAppPhp::fromApp([
            'id' => '200',
            'php_version' => '8.2',
        ]));
    }

    public function test_normalizes_php_prefixed_version(): void
    {
        $this->assertSame('8.3', CloudwaysAppPhp::fromApp([
            'php_version' => 'php8.3',
        ]));
    }

    public function test_returns_null_when_app_payload_has_no_php_version(): void
    {
        $this->assertNull(CloudwaysAppPhp::fromApp([
            'id' => '200',
            'app_version' => '6.7.2',
        ]));
    }
}
