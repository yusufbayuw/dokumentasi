<?php

namespace Tests\Unit;

use App\Services\ServerClockHealth;
use App\Support\ServerClockUntrusted;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ServerClockHealthTest extends TestCase
{
    private function health(?string $output): ServerClockHealth
    {
        return new class($output) extends ServerClockHealth {
            public function __construct(private ?string $output)
            {
            }

            protected function query(): string
            {
                if ($this->output === null) {
                    throw new RuntimeException('Synthetic process failure');
                }
                return $this->output;
            }
        };
    }

    public function test_only_positive_os_sync_indicator_is_trusted(): void
    {
        $health = $this->health("yes\n");
        $this->assertTrue($health->status()['synchronized']);
        $health->assertSynchronized();
        foreach (["no\n", 'unknown', '', 'yes extra', null] as $output) {
            $this->assertFalse($this->health($output)->status()['synchronized']);
            try {
                $this->health($output)->assertSynchronized();
                $this->fail('Unverified OS time must not be accepted.');
            } catch (ServerClockUntrusted $e) {
                $this->assertStringStartsWith('NTP server: ', $e->getMessage());
            }
        }
    }
}
