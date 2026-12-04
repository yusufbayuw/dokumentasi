<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Services\FingerprintService;
use App\Services\ServerClockHealth;
use App\Support\FingerprintControlClient;
use App\Support\ServerClockUntrusted;
use DateTimeImmutable;
use DateTimeInterface;
use Mockery;
use Tests\TestCase;

class FingerprintSmartTimeSyncTest extends TestCase
{
    private FingerprintControlClient $client;
    private ServerClockHealth $reference;
    private Device $device;
    private FingerprintService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('Asia/Jakarta')->setDate(2026, 12, 4)->setTime(12, 0, 0));
        $this->device = new Device();
        $this->client = Mockery::mock(FingerprintControlClient::class);
        $this->reference = Mockery::mock(ServerClockHealth::class);
        $this->app->instance(ServerClockHealth::class, $this->reference);
        $this->service = new class($this->client) extends FingerprintService {
            public function __construct(private FingerprintControlClient $fixture)
            {
            }

            protected function control(Device $device, callable $callback, bool $disconnect = true): mixed
            {
                return $callback($this->fixture);
            }
        };
    }

    private function timeWithDrift(int $seconds): DateTimeImmutable
    {
        return new DateTimeImmutable('@'.(now()->timestamp + $seconds));
    }

    public function test_tolerance_boundary_is_inclusive_and_never_writes(): void
    {
        $this->reference->shouldReceive('assertSynchronized')->twice();
        $this->client->shouldReceive('readTime')->twice()->andReturn($this->timeWithDrift(3));
        $this->client->shouldNotReceive('writeTime');

        $this->assertSame(['before' => 3, 'after' => 3, 'corrected' => false],
            $this->service->syncClockVerified($this->device, null, 3));
    }

    public function test_forward_drift_is_corrected_once_using_live_wib_time_and_readback(): void
    {
        $this->reference->shouldReceive('assertSynchronized')->times(3);
        $this->client->shouldReceive('readTime')->times(3)->andReturn(
            $this->timeWithDrift(15), $this->timeWithDrift(15), $this->timeWithDrift(1));
        $this->client->shouldReceive('writeTime')->once()->with(Mockery::on(fn (DateTimeInterface $time) =>
            $time->getTimestamp() === now()->timestamp && $time->getTimezone()->getName() === 'Asia/Jakarta'));

        $this->assertSame(['before' => 15, 'after' => 1, 'corrected' => true],
            $this->service->syncClockVerified($this->device));
    }

    public function test_backward_drift_is_corrected_using_configured_tolerance(): void
    {
        $this->reference->shouldReceive('assertSynchronized')->times(3);
        $this->client->shouldReceive('readTime')->times(3)->andReturn(
            $this->timeWithDrift(-10), $this->timeWithDrift(-10), $this->timeWithDrift(-2));
        $this->client->shouldReceive('writeTime')->once();
        $this->assertSame(['before' => -10, 'after' => -2, 'corrected' => true],
            $this->service->syncClockVerified($this->device, null, 5));
    }

    public function test_untrusted_host_blocks_before_connecting_or_reading(): void
    {
        $this->reference->shouldReceive('assertSynchronized')->once()
            ->andThrow(new ServerClockUntrusted('NTP server: synthetic unsynchronized'));
        $this->client->shouldNotReceive('readTime');
        $this->client->shouldNotReceive('writeTime');
        $this->expectException(ServerClockUntrusted::class);
        $this->service->syncClockVerified($this->device);
    }

    public function test_host_loses_sync_after_preflight_and_no_write_is_sent(): void
    {
        $this->reference->shouldReceive('assertSynchronized')->once()->andReturnNull();
        $this->reference->shouldReceive('assertSynchronized')->once()
            ->andThrow(new ServerClockUntrusted('NTP server: synthetic unsynchronized'));
        $this->client->shouldReceive('readTime')->twice()->andReturn($this->timeWithDrift(20));
        $this->client->shouldNotReceive('writeTime');
        $this->expectException(ServerClockUntrusted::class);
        $this->service->syncClockVerified($this->device);
    }

    public function test_host_loses_sync_after_write_so_success_is_not_claimed(): void
    {
        $this->reference->shouldReceive('assertSynchronized')->twice()->andReturnNull();
        $this->reference->shouldReceive('assertSynchronized')->once()
            ->andThrow(new ServerClockUntrusted('NTP server: synthetic unsynchronized'));
        $this->client->shouldReceive('readTime')->times(3)->andReturn($this->timeWithDrift(20));
        $this->client->shouldReceive('writeTime')->once();
        $this->expectException(ServerClockUntrusted::class);
        $this->expectExceptionMessage('Perintah sudah dikirim');
        $this->service->syncClockVerified($this->device);
    }

    public function test_expired_post_reboot_deadline_blocks_write(): void
    {
        $this->reference->shouldReceive('assertSynchronized')->twice();
        $this->client->shouldReceive('readTime')->twice()->andReturn($this->timeWithDrift(20));
        $this->client->shouldNotReceive('writeTime');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Batas tunggu terlampaui');
        $this->service->syncClockVerified($this->device, now()->subSecond());
    }

    public function test_out_of_tolerance_readback_does_not_repeat_write(): void
    {
        $this->reference->shouldReceive('assertSynchronized')->times(3);
        $this->client->shouldReceive('readTime')->times(3)->andReturn(
            $this->timeWithDrift(20), $this->timeWithDrift(20), $this->timeWithDrift(12));
        $this->client->shouldReceive('writeTime')->once();
        $this->assertSame(['before' => 20, 'after' => 12, 'corrected' => true],
            $this->service->syncClockVerified($this->device));
    }
}
