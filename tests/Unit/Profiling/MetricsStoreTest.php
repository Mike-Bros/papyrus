<?php

namespace Tests\Unit\Profiling;

use App\Profiling\MetricsStore;
use Tests\TestCase;

/**
 * The file every profiled process writes to. The cases that matter are the ones a long running
 * host reaches: a value past the last bucket, a store that has hit its series limit, a file that
 * was truncated or hand edited, and a storage directory that cannot be written.
 */
class MetricsStoreTest extends TestCase
{
    private function store(int $maxSeries = 2000): MetricsStore
    {
        return new MetricsStore($this->scratchPath('papyrus-profiling', 'metrics.json'), $maxSeries);
    }

    public function test_counters_add_and_gauges_replace(): void
    {
        $store = $this->store();

        $store->record([['metric' => 'papyrus_http_requests_total', 'labels' => ['route' => 'up'], 'value' => 1]]);
        $store->record([['metric' => 'papyrus_http_requests_total', 'labels' => ['route' => 'up'], 'value' => 2]]);
        $store->record([['metric' => 'papyrus_queue_worker_memory_bytes', 'labels' => ['connection' => 'database'], 'value' => 10]]);
        $store->record([['metric' => 'papyrus_queue_worker_memory_bytes', 'labels' => ['connection' => 'database'], 'value' => 4]]);

        $series = $store->read()['series'];

        $this->assertSame(3.0, $series['papyrus_http_requests_total|route=up']['value']);
        $this->assertSame(4.0, $series['papyrus_queue_worker_memory_bytes|connection=database']['value']);
    }

    public function test_a_histogram_puts_each_value_in_its_bucket_and_one_past_the_end_in_none(): void
    {
        $store = $this->store();

        foreach ([0.004, 0.01, 0.02, 0.02, 99.0] as $seconds) {
            $store->record([['metric' => 'papyrus_http_request_duration_seconds', 'labels' => ['route' => 'up'], 'value' => $seconds]]);
        }

        $entry = $store->read()['series']['papyrus_http_request_duration_seconds|route=up'];

        $this->assertSame(5, $entry['count']);
        $this->assertEqualsWithDelta(99.054, $entry['sum'], 1e-9);
        $this->assertSame(1, $entry['buckets'][0]);
        $this->assertSame(1, $entry['buckets'][1], 'a value equal to a bound belongs to that bucket');
        $this->assertSame(2, $entry['buckets'][2]);
        $this->assertSame(4, array_sum($entry['buckets']));
    }

    public function test_label_order_does_not_create_a_second_series(): void
    {
        $store = $this->store();

        $store->record([['metric' => 'papyrus_http_requests_total', 'labels' => ['route' => 'up', 'method' => 'GET'], 'value' => 1]]);
        $store->record([['metric' => 'papyrus_http_requests_total', 'labels' => ['method' => 'GET', 'route' => 'up'], 'value' => 1]]);

        $this->assertCount(1, $store->read()['series']);
    }

    public function test_a_metric_missing_from_the_catalog_is_ignored(): void
    {
        $store = $this->store();

        $store->record([['metric' => 'papyrus_not_a_metric', 'value' => 1]]);

        $this->assertSame([], $store->read()['series']);
    }

    public function test_a_full_store_counts_what_it_dropped_instead_of_growing(): void
    {
        $store = $this->store(maxSeries: 2);

        foreach (['a', 'b', 'c', 'd'] as $route) {
            $store->record([['metric' => 'papyrus_http_requests_total', 'labels' => ['route' => $route], 'value' => 1]]);
        }

        $series = $store->read()['series'];

        $this->assertArrayHasKey('papyrus_http_requests_total|route=a', $series);
        $this->assertArrayHasKey('papyrus_http_requests_total|route=b', $series);
        $this->assertArrayNotHasKey('papyrus_http_requests_total|route=c', $series);
        $this->assertArrayNotHasKey('papyrus_http_requests_total|route=d', $series);
        $this->assertSame(2.0, $series['papyrus_profiling_dropped_observations_total|']['value']);
    }

    public function test_a_corrupt_file_starts_again_rather_than_failing(): void
    {
        $store = $this->store();
        file_put_contents($store->path(), '{"series": [tru');

        $store->record([['metric' => 'papyrus_http_requests_total', 'labels' => ['route' => 'up'], 'value' => 1]]);

        $this->assertSame(1.0, $store->read()['series']['papyrus_http_requests_total|route=up']['value']);
    }

    public function test_an_unwritable_location_does_not_throw(): void
    {
        $blocker = $this->temporaryFile('papyrus-profiling-blocker-');
        $store = new MetricsStore($blocker.DIRECTORY_SEPARATOR.'metrics.json');

        $store->record([['metric' => 'papyrus_http_requests_total', 'labels' => ['route' => 'up'], 'value' => 1]]);

        $this->assertSame([], $store->read()['series']);
    }

    public function test_reset_empties_the_store_and_moves_its_start(): void
    {
        $store = $this->store();
        $store->record([['metric' => 'papyrus_http_requests_total', 'labels' => ['route' => 'up'], 'value' => 1]]);
        $before = $store->read()['started'];

        usleep(2000);
        $store->reset();

        $this->assertSame([], $store->read()['series']);
        $this->assertGreaterThan($before, $store->read()['started']);
    }
}
