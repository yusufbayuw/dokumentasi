<?php

namespace Tests\Unit;

use App\Services\FingerprintFleetService;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class FingerprintFleetScheduleTest extends TestCase
{
    public function test_new_automation_and_legacy_post_reboot_are_opt_in(): void
    {
        $settings = FingerprintFleetService::defaults();
        $this->assertFalse($settings['enabled']);
        $this->assertFalse($settings['post_reboot']);
        foreach ($settings['schedules'] as $schedule) {
            $this->assertFalse($schedule['enabled']);
        }
    }

    public function test_schedule_normalization_prevents_reboot_intervals_and_invalid_timeouts(): void
    {
        $settings = FingerprintFleetService::normalize([
            'initial_delay' => 120, 'probe_interval' => 120, 'max_wait' => 60,
            'schedules' => ['reboot' => ['frequency' => 'interval', 'time' => '99:99'], 'connection' => ['interval' => 17]],
        ]);
        $this->assertSame('daily', $settings['schedules']['reboot']['frequency']);
        $this->assertSame('03:00', $settings['schedules']['reboot']['time']);
        $this->assertSame(15, $settings['schedules']['connection']['interval']);
        $this->assertSame(240, $settings['max_wait']);
    }

    public function test_due_checks_the_selected_weekdays_and_minute(): void
    {
        $schedule = FingerprintFleetService::normalize(['schedules' => ['clock' => [
            'enabled' => true, 'frequency' => 'daily', 'time' => '04:00', 'days' => [5],
        ]]])['schedules']['clock'];
        $this->assertTrue(FingerprintFleetService::due($schedule, CarbonImmutable::parse('2026-12-04 04:00', 'Asia/Jakarta')));
        $this->assertFalse(FingerprintFleetService::due($schedule, CarbonImmutable::parse('2026-12-05 04:00', 'Asia/Jakarta')));
        $this->assertFalse(FingerprintFleetService::due($schedule, CarbonImmutable::parse('2026-12-04 04:01', 'Asia/Jakarta')));
    }

    public function test_new_clock_schedule_defaults_to_15_minutes_but_saved_schedule_is_preserved(): void
    {
        $default = FingerprintFleetService::defaults()['schedules']['clock'];
        $this->assertFalse($default['enabled']);
        $this->assertSame('interval', $default['frequency']);
        $this->assertSame(15, $default['interval']);
        $saved = FingerprintFleetService::normalize(['schedules' => ['clock' => [
            'enabled' => true, 'frequency' => 'daily', 'time' => '04:00', 'interval' => 60,
        ]]])['schedules']['clock'];
        $this->assertSame('daily', $saved['frequency']);
        $this->assertSame(60, $saved['interval']);
        $this->assertTrue($saved['enabled']);
    }

    public function test_recovery_requires_global_enable_schedule_day_and_included_target(): void
    {
        $settings = FingerprintFleetService::normalize(['enabled' => true, 'schedules' => [
            'clock' => ['enabled' => true, 'days' => [5], 'exclude' => [2]],
        ]]);
        $friday = CarbonImmutable::parse('2026-12-04 08:00', 'Asia/Jakarta');
        $this->assertTrue(FingerprintFleetService::clockRecoveryEnabled($settings, 1, $friday));
        $this->assertFalse(FingerprintFleetService::clockRecoveryEnabled($settings, 2, $friday));
        $this->assertFalse(FingerprintFleetService::clockRecoveryEnabled($settings, 1, $friday->addDay()));
        $settings['clock_on_reconnect'] = false;
        $this->assertFalse(FingerprintFleetService::clockRecoveryEnabled($settings, 1, $friday));
        $settings['clock_on_reconnect'] = true;
        $settings['enabled'] = false;
        $this->assertFalse(FingerprintFleetService::clockRecoveryEnabled($settings, 1, $friday));
    }
}
