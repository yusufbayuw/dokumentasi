<?php

namespace App\Services;

use App\Support\ServerClockUntrusted;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * The clock authority is the host running the fingerprint worker, not the
 * browser, database timezone or an arbitrary Internet time API.
 * A missing/unreadable kernel synchronization indicator fails closed.
 */
class ServerClockHealth
{
    public function status(): array
    {
        try {
            $value = $this->query();
        } catch (Throwable $e) {
            return ['synchronized' => false, 'message' => 'Status sinkronisasi OS tidak dapat diperiksa.'];
        }

        return match (trim($value)) {
            'yes' => ['synchronized' => true, 'message' => 'OS melaporkan jam sistem tersinkronisasi.'],
            'no' => ['synchronized' => false, 'message' => 'Jam sistem belum tersinkronisasi.'],
            default => ['synchronized' => false, 'message' => 'Indikator sinkronisasi OS tidak dikenal.'],
        };
    }

    public function assertSynchronized(): void
    {
        $status = $this->status();
        if (! $status['synchronized']) {
            throw new ServerClockUntrusted('NTP server: '.$status['message']);
        }
    }

    protected function query(): string
    {
        // Fixed executable and argument vector. No shell, sudo, user input,
        // network request, or attempt to modify host time/NTP configuration.
        $process = new Process(['/usr/bin/timedatectl', 'show', '--property=NTPSynchronized', '--value'],
            null, ['LC_ALL' => 'C'], null, 2.0);
        $process->mustRun();

        return $process->getOutput();
    }
}
