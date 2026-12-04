<?php

namespace App\Jobs;

use App\Services\AaaInventoryReader;
use App\Services\AaaInventoryService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class RefreshAaaInventory implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 180;
    public bool $failOnTimeout = true;

    public function __construct(public int $runId)
    {
        $this->onConnection('aaa')->onQueue('aaa');
    }

    public function handle(AaaInventoryService $service, AaaInventoryReader $reader): void
    {
        if (! $service->execute($this->runId, $reader)) {
            $this->release(15);
        }
    }

    public function failed(Throwable $e): void
    {
        app(AaaInventoryService::class)->failed($this->runId);
    }
}
