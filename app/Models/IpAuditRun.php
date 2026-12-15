<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class IpAuditRun extends Model
{
    protected $guarded = [];
    protected $casts = ['scope' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];

    public const ACTIVE = ['queued', 'running'];
    public const LABELS = ['queued' => 'Dalam antrean', 'running' => 'Memindai', 'completed' => 'Selesai', 'failed' => 'Gagal', 'cancelled' => 'Dibatalkan'];

    public function results(): HasMany
    {
        return $this->hasMany(IpAuditResult::class);
    }

    public function counts(): array
    {
        $counts = $this->results()->selectRaw('classification, COUNT(*) as total')
            ->groupBy('classification')->pluck('total', 'classification')->map(fn ($n) => (int) $n)->all();
        $counts['pending'] = max(0, $this->total - array_sum(array_diff_key($counts, ['pending' => true])));
        return array_replace(array_fill_keys(array_keys(IpAuditResult::CLASSES), 0), $counts);
    }
}
