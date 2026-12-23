<?php

namespace App\Providers;

use App\Profiling\Hooks;
use App\Profiling\MetricsStore;
use App\Profiling\QueryTally;
use Illuminate\Support\ServiceProvider;

final class ProfilingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(MetricsStore::class, fn (): MetricsStore => new MetricsStore(
            (string) (config('papyrus.profiling.path') ?: storage_path('framework/profiling/metrics.json')),
        ));
        $this->app->singleton(QueryTally::class);
        $this->app->singleton(Hooks::class);
    }

    public function boot(): void
    {
        if ((bool) config('papyrus.profiling.enabled', false)) {
            Hooks::install($this->app);
        }
    }
}
