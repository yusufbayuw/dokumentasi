<?php

namespace App\Console\Commands;

use App\Support\CctvDevice;
use Illuminate\Database\Eloquent\Builder;

class CctvPing extends PingMonitoring
{
    protected $signature = 'cctv:ping {--device= : ID perangkat CCTV tertentu} {--dry-run : Lihat target tanpa ping}';
    protected $description = 'Jalankan ping sinkron khusus CCTV dari inventaris monitoring aktif';

    protected function devices(): Builder
    {
        return CctvDevice::query();
    }
}
