<?php

namespace Tests\Unit;

use App\Models\FingerprintDeviceSnapshot;
use App\Support\FingerprintHealth;
use Tests\TestCase;

class FingerprintProtocolHealthTest extends TestCase
{
    public function test_ambiguous_old_failure_is_not_offline(): void
    {
        $snapshot = (new FingerprintDeviceSnapshot())->forceFill(['protocol_ok' => false, 'protocol_checked_at' => now()]);
        $this->assertSame('unknown', FingerprintHealth::status($snapshot, 60));
        foreach (['unauthorized' => 'unauthorized', 'rejected' => 'incompatible', 'no_response' => 'offline', 'local_error' => 'error'] as $state => $status) {
            $snapshot->protocol_state = $state;
            $this->assertSame($status, FingerprintHealth::status($snapshot, 60));
        }
    }

    public function test_authorized_handshake_and_failed_clock_are_independent(): void
    {
        $snapshot = (new FingerprintDeviceSnapshot())->forceFill([
            'protocol_ok' => true, 'protocol_state' => 'authorized', 'protocol_checked_at' => now(),
            'clock_ready' => false, 'clock_probe_at' => now(),
        ]);
        $this->assertSame('online', FingerprintHealth::status($snapshot, 60));
        $this->assertSame('failed', FingerprintHealth::clockStatus($snapshot, 60));
        $snapshot->clock_probe_at = now()->subMinutes(61);
        $this->assertSame('stale', FingerprintHealth::clockStatus($snapshot, 60));
    }

    public function test_untrusted_reference_is_distinct_from_device_clock_failure(): void
    {
        $snapshot = (new FingerprintDeviceSnapshot())->forceFill([
            'protocol_ok' => true, 'protocol_state' => 'authorized', 'protocol_checked_at' => now(),
            'clock_ready' => null, 'clock_probe_at' => now(),
            'clock_error' => 'NTP server: synthetic unavailable',
        ]);
        $this->assertSame('online', FingerprintHealth::status($snapshot, 60));
        $this->assertSame('untrusted', FingerprintHealth::clockStatus($snapshot, 60));
        $snapshot->clock_probe_at = now()->subMinutes(61);
        $this->assertSame('stale', FingerprintHealth::clockStatus($snapshot, 60));
    }
}
