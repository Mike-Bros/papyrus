<?php

namespace Tests\Feature;

use App\Http\Middleware\ProfileRequests;
use App\Profiling\Exposition;
use App\Profiling\Hooks;
use App\Profiling\MetricsStore;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\TransferStats;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Queue\Events\WorkerIdle;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The opt-in profiling mode.
 *
 * Two promises are tested here because a host relies on both: with the flag off nothing is
 * installed and the endpoint does not exist, and with it on the endpoint is closed to anyone
 * without the token and records route templates rather than the paths readers visited.
 */
class ProfilingTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'a-long-enough-test-token-for-profiling';

    private MetricsStore $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = new MetricsStore($this->scratchPath('papyrus-profiling', 'metrics.json'));
        $this->app->instance(MetricsStore::class, $this->store);
    }

    private function enable(): void
    {
        config([
            'papyrus.profiling.enabled' => true,
            'papyrus.profiling.token' => self::TOKEN,
        ]);

        Hooks::install($this->app);
    }

    private function scrape(): string
    {
        return (string) $this->withToken(self::TOKEN)->get('/metrics')->assertOk()->getContent();
    }

    public function test_nothing_is_installed_when_profiling_is_off(): void
    {
        $this->assertFalse(config('papyrus.profiling.enabled'));
        $this->assertFalse($this->app->make(Kernel::class)->hasMiddleware(ProfileRequests::class));

        $response = $this->get('/up');

        $response->assertOk();
        $response->assertHeaderMissing('Server-Timing');
        $this->assertFileDoesNotExist($this->store->path());
    }

    public function test_the_endpoint_does_not_exist_when_profiling_is_off_even_with_a_token(): void
    {
        config(['papyrus.profiling.token' => self::TOKEN]);

        $this->withToken(self::TOKEN)->get('/metrics')->assertNotFound();
    }

    public function test_the_endpoint_does_not_exist_when_profiling_is_on_without_a_token(): void
    {
        $this->enable();
        config(['papyrus.profiling.token' => '']);

        $this->withToken('')->get('/metrics')->assertNotFound();
    }

    public function test_the_endpoint_refuses_a_missing_or_wrong_token(): void
    {
        $this->enable();

        $this->get('/metrics')->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer');
        $this->withToken('not-the-token')->get('/metrics')->assertUnauthorized();
    }

    public function test_a_profiled_request_is_counted_timed_and_reported_in_server_timing(): void
    {
        $this->enable();

        $this->get('/up')->assertOk()->assertHeader('Server-Timing');

        $body = $this->scrape();

        $this->assertStringContainsString('papyrus_http_requests_total{method="GET",route="up",status="2xx"} 1', $body);
        $this->assertStringContainsString('papyrus_http_request_duration_seconds_count{route="up"} 1', $body);
        $this->assertStringContainsString('papyrus_build_info{', $body);
        $this->assertStringContainsString('papyrus_opcache_enabled ', $body);
    }

    public function test_server_timing_can_be_turned_off_while_recording_continues(): void
    {
        $this->enable();
        config(['papyrus.profiling.server_timing' => false]);

        $this->get('/up')->assertOk()->assertHeaderMissing('Server-Timing');

        $this->assertStringContainsString('route="up"', $this->scrape());
    }

    public function test_a_route_is_labelled_by_its_template_and_never_by_the_path_visited(): void
    {
        Route::get('profiling-probe/{secret}', fn () => 'ok');
        $this->enable();

        $this->get('/profiling-probe/reader-typed-this')->assertOk();
        $this->get('/no-such-page-reader-typed-this')->assertNotFound();

        $body = $this->scrape();

        $this->assertStringContainsString('route="profiling-probe/{secret}"', $body);
        $this->assertStringNotContainsString('reader-typed-this', $body);
    }

    public function test_a_name_invented_by_route_cache_is_replaced_by_the_template(): void
    {
        Route::get('profiling-cached', fn () => 'ok')->name('generated::Q1w2E3r4T5y6U7i8');
        $this->enable();

        $this->get('/profiling-cached')->assertOk();

        $body = $this->scrape();

        $this->assertStringContainsString('route="profiling-cached"', $body);
        $this->assertStringNotContainsString('generated::', $body);
    }

    public function test_a_queue_job_is_timed_by_class_and_outcome(): void
    {
        $this->enable();

        Queue::connection('sync')->push(new ProfilingProbeJob);

        $this->assertStringContainsString(
            'papyrus_queue_job_duration_seconds_count{job="'.str_replace('\\', '\\\\', ProfilingProbeJob::class).'",outcome="processed"} 1',
            $this->scrape(),
        );
    }

    public function test_idle_polls_are_held_in_memory_until_a_job_flushes_them(): void
    {
        $this->enable();
        $options = new WorkerOptions;

        foreach (range(1, 3) as $poll) {
            Event::dispatch(new WorkerIdle('database', 'default', $options));
        }

        $this->assertStringNotContainsString('papyrus_queue_worker_idle_polls_total', $this->scrape());

        Queue::connection('sync')->push(new ProfilingProbeJob);

        $this->assertStringContainsString('papyrus_queue_worker_idle_polls_total{queue="default"} 3', $this->scrape());
    }

    public function test_a_scheduled_task_is_timed_by_its_name(): void
    {
        $this->enable();
        $task = (new ScheduledEvent($this->app->make(CacheEventMutex::class), 'php artisan inspire'))->name('library-check');

        Event::dispatch(new ScheduledTaskFinished($task, 1.5));

        $this->assertStringContainsString('papyrus_schedule_task_duration_seconds_sum{task="library-check"} 1.5', $this->scrape());
    }

    public function test_suwayomi_calls_are_timed_and_other_hosts_are_not(): void
    {
        config(['papyrus.suwayomi.url' => 'http://suwayomi.test:4567']);
        $this->enable();

        $this->receive('http://suwayomi.test:4567/api/graphql', 0.125);
        $this->receive('http://suwayomi.test:4567/api/v1/manga/1/thumbnail', 0.5);
        $this->receive('https://graphql.anilist.co/', 2.0);

        $body = $this->scrape();

        $this->assertStringContainsString('papyrus_suwayomi_request_duration_seconds_sum{kind="graphql",status="2xx"} 0.125', $body);
        $this->assertStringContainsString('papyrus_suwayomi_request_duration_seconds_sum{kind="file",status="2xx"} 0.5', $body);
        $this->assertStringNotContainsString('anilist', $body);
        $this->assertStringNotContainsString('manga/1', $body);
    }

    public function test_the_command_prints_the_same_metrics_and_can_reset_them(): void
    {
        $this->enable();
        $this->get('/up')->assertOk();

        $this->artisan('papyrus:metrics', ['--reset' => true])
            ->expectsOutputToContain('papyrus_http_requests_total{method="GET",route="up",status="2xx"} 1')
            ->assertSuccessful();

        $this->assertSame([], $this->store->read()['series']);
    }

    public function test_label_values_are_escaped(): void
    {
        $this->store->record([['metric' => 'papyrus_http_requests_total', 'labels' => ['route' => "a\"b\\c\nd"], 'value' => 1]]);

        $this->assertStringContainsString('route="a\\"b\\\\c\\nd"', $this->app->make(Exposition::class)->render());
    }

    private function receive(string $url, float $seconds): void
    {
        $psrRequest = new PsrRequest('GET', $url);
        $psrResponse = new PsrResponse(200);
        $response = new ClientResponse($psrResponse);
        $response->transferStats = new TransferStats($psrRequest, $psrResponse, $seconds, null, ['total_time' => $seconds]);

        Event::dispatch(new ResponseReceived(new ClientRequest($psrRequest), $response));
    }
}

class ProfilingProbeJob implements ShouldQueue
{
    public function handle(): void {}
}
