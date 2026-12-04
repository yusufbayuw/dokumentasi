<?php

namespace App\Jobs;

use App\Services\AaaLocalChangeService;
use App\Services\AaaRouterLocalWriter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class ApplyAaaLocalChange implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 180;
    public bool $failOnTimeout = true;

    public function __construct(public int $changeId)
    {
        $this->onConnection('aaa')->onQueue('aaa');
    }

    public function handle(AaaLocalChangeService $service,AaaRouterLocalWriter $adapter): void
    {
        // Only lock contention before claim may release. No mutation is retried.
        if (! $service->execute($this->changeId,$adapter)) {
            $this->release(15);
        }
    }

    public function failed(Throwable $e): void
    {
        app(AaaLocalChangeService::class)->failed($this->changeId);
    }
}
