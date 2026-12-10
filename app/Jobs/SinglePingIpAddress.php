<?php

namespace App\Jobs;

use App\Models\Device;
use App\Models\DeviceMonitoringCheck;
use App\Models\IpAddress;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Throwable;

class SinglePingIpAddress implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;
    public int $timeout = 10;

    public function __construct(
        public string $ipAddress,
        public int $ipId,
    ) {
    }

    public function handle(): ?bool
    {
        $ipAddress = IpAddress::find($this->ipId);

        // Queued IPs can become stale after an inventory edit. Do not probe
        // a retired address or a target no longer assigned to monitoring.
        if (! $ipAddress || $ipAddress->nama !== $this->ipAddress || ! $this->monitoredDevices($ipAddress)->exists()) {
            return null;
        }

        if (filter_var($this->ipAddress, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            Log::warning('Ping dibatalkan karena alamat IPv4 tidak valid.', ['ip_address_id' => $this->ipId]);

            throw new \RuntimeException('Alamat IPv4 inventaris tidak valid.');
        }

        try {
            $count = (int) config('cmdb.monitoring.ping_count');
            $timeout = (int) config('cmdb.monitoring.ping_timeout_seconds');
            $result = Process::timeout(max(5, $count * $timeout + 1))->run([
                'ping',
                '-c',
                (string) $count,
                '-W',
                (string) $timeout,
                $this->ipAddress,
            ]);

            $successful = $result->successful();
            $output = trim($result->output() . "\n" . $result->errorOutput());
            $latency = $successful ? $this->extractLatency($output) : null;
        } catch (Throwable $exception) {
            Log::warning('Proses ping gagal dijalankan.', ['ip_address_id' => $this->ipId]);
            // A local execution error is not proof that the device is offline.
            // Preserve the old result, which will become stale.
            throw new \RuntimeException('Proses ping gagal dijalankan.');
        }

        if ($result->exitCode() !== 0 && $result->exitCode() !== 1) {
            throw new \RuntimeException('Perintah ping gagal pada server (exit '.$result->exitCode().').');
        }
        $current = IpAddress::find($this->ipId);
        if (! $current || $current->nama !== $this->ipAddress || ! $this->monitoredDevices($current)->exists()) {
            return null;
        }
        $current->update(['status' => $successful]);
        $this->recordDeviceChecks($current, $successful, $latency, $successful ? null : $this->summarizeMessage($output));

        return $successful;
    }

    private function monitoredDevices(IpAddress $ipAddress): \Illuminate\Database\Eloquent\Builder
    {
        return Device::query()->where('monitoring_enabled', true)
            ->where(function ($query) use ($ipAddress): void {
                $query->where('ip_address_id', $ipAddress->id)
                    ->orWhereHas('interfaces', fn ($interfaceQuery) => $interfaceQuery
                        ->where('is_management', true)->where('ip_address_id', $ipAddress->id));
            });
    }

    private function recordDeviceChecks(
        IpAddress $ipAddress,
        bool $successful,
        ?float $latency,
        ?string $message,
    ): void {
        $checkedAt = now();
        $failureThreshold = max(1, (int) config('cmdb.monitoring.offline_after_failures', 3));

        $this->monitoredDevices($ipAddress)
            ->get()
            ->each(function (Device $device) use (
                $ipAddress,
                $successful,
                $latency,
                $message,
                $checkedAt,
                $failureThreshold,
            ): void {
                DeviceMonitoringCheck::create([
                    'device_id' => $device->id,
                    'device_name' => $device->nama,
                    'ip_address' => $ipAddress->nama,
                    'check_type' => 'icmp',
                    'status' => $successful ? 'online' : 'offline',
                    'latency_ms' => $latency,
                    'message' => $message,
                    'checked_at' => $checkedAt,
                ]);

                $updates = ['last_checked_at' => $checkedAt];

                if ($successful) {
                    $updates['last_seen_at'] = $checkedAt;
                    $updates['monitoring_status'] = 'online';
                    $updates['consecutive_failures'] = 0;

                    if ($latency !== null) {
                        $updates['last_latency_ms'] = $latency;
                    }
                } else {
                    $failures = ((int) $device->consecutive_failures) + 1;
                    $updates['consecutive_failures'] = $failures;
                    $updates['monitoring_status'] = $failures >= $failureThreshold
                        ? 'offline'
                        : 'unknown';
                }

                $device->forceFill($updates)->saveQuietly();
            });
    }

    private function extractLatency(string $output): ?float
    {
        if (preg_match('/time[=<]([0-9.]+)\s*ms/i', $output, $matches) !== 1) {
            return null;
        }

        return round((float) $matches[1], 2);
    }

    private function summarizeMessage(string $output): ?string
    {
        $message = trim(preg_replace('/\s+/', ' ', $output) ?? '');

        return $message === '' ? null : mb_substr($message, 0, 1000);
    }
}
