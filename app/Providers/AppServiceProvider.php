<?php

namespace App\Providers;

use App\Support\OperationalSettings;
use Illuminate\Support\Facades\Event;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(OperationalSettings::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Model::unguard();

        // Do not bake database values into Laravel config:cache or retain
        // old settings in a long-lived queue worker.
        Event::listen(\Illuminate\Queue\Events\JobProcessing::class,
            fn () => app(OperationalSettings::class)->enter());
        Event::listen(\Illuminate\Queue\Events\JobProcessed::class,
            function (\Illuminate\Queue\Events\JobProcessed $event): void {
                \App\Support\OperationalStatus::recordMonitoringWorker($event);
                app(OperationalSettings::class)->leave();
            });
        Event::listen(\Illuminate\Queue\Events\JobExceptionOccurred::class,
            fn () => app(OperationalSettings::class)->leave());

    }
}
