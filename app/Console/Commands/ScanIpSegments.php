<?php

namespace App\Console\Commands;

use App\Services\IpAuditService;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class ScanIpSegments extends Command
{
    protected $signature = 'dokumentasi:scan {--network= : ID segmen} {--ip= : Satu IPv4 dalam segmen}';
    protected $description = 'Antrekan audit ICMP read-only untuk seluruh host segmen jaringan terdaftar';

    public function handle(IpAuditService $service): int
    {
        $network = $this->option('network');
        if ($network !== null && (! ctype_digit((string) $network) || (int) $network < 1)) {
            $this->error('ID segmen tidak valid.');
            return self::FAILURE;
        }
        try {
            $run = $service->start($network === null ? null : (int) $network, $this->option('ip'));
        } catch (ValidationException $e) {
            $this->error(collect($e->errors())->flatten()->first());
            return self::FAILURE;
        }
        $this->info('Audit #'.$run->id.' diantrikan: '.$run->total.' IP. Pantau menu Audit IP & Segmen.');
        return self::SUCCESS;
    }
}
