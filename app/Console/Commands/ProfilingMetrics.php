<?php

namespace App\Console\Commands;

use App\Profiling\Exposition;
use App\Profiling\MetricsStore;
use Illuminate\Console\Command;

final class ProfilingMetrics extends Command
{
    protected $signature = 'papyrus:metrics
        {--reset : Empty the metrics store after printing it}';

    protected $description = 'Print the profiling metrics in Prometheus text format';

    public function handle(Exposition $exposition, MetricsStore $store): int
    {
        // Notes go to stderr so stdout stays valid exposition text for a textfile collector.
        $notes = $this->output->getErrorStyle();

        if (! (bool) config('papyrus.profiling.enabled', false)) {
            $notes->writeln('Profiling is off. Set PAPYRUS_PROFILING=true to record metrics.');
        }

        $this->output->write($exposition->render());

        if ($this->option('reset')) {
            $store->reset();
            $notes->writeln('Metrics store reset.');
        }

        return self::SUCCESS;
    }
}
