<?php

namespace App\Profiling;

use App\Http\Middleware\ProfileRequests;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Illuminate\Queue\Events\WorkerIdle;
use Illuminate\Support\Facades\Event;

/**
 * Wires the profiling listeners and middleware into a booted application.
 *
 * Called from ProfilingServiceProvider only when PAPYRUS_PROFILING is true, which is what keeps
 * the cost at zero when it is off: no middleware, no query listener and no event listeners exist.
 */
final class Hooks
{
    /** Idle polls are counted in memory and flushed at most this often, so a worker polling every three seconds does not rewrite the store every three seconds. */
    private const IDLE_FLUSH_SECONDS = 60;

    /** @var array<string, float> */
    private array $jobStarts = [];

    /** @var array<string, int> */
    private array $idlePolls = [];

    private float $idleFlushedAt;

    public function __construct(
        private readonly MetricsStore $store,
    ) {
        $this->idleFlushedAt = microtime(true);
    }

    public static function install(Application $app): void
    {
        if ($app->bound('papyrus.profiling.installed')) {
            return;
        }

        $app->instance('papyrus.profiling.installed', true);
        $app->make(self::class)->listen($app);
    }

    private function listen(Application $app): void
    {
        $queries = $app->make(QueryTally::class);
        Event::listen(QueryExecuted::class, fn (QueryExecuted $event) => $queries->add($event->time));

        Event::listen(JobProcessing::class, function (JobProcessing $event): void {
            $this->jobStarts[$this->jobKey($event->job->getJobId(), $event->connectionName)] = microtime(true);
        });
        Event::listen(JobProcessed::class, fn (JobProcessed $event) => $this->finishJob($event->job->getJobId(), $event->connectionName, $event->job->resolveName(), 'processed'));
        Event::listen(JobFailed::class, fn (JobFailed $event) => $this->finishJob($event->job->getJobId(), $event->connectionName, $event->job->resolveName(), 'failed'));
        Event::listen(JobReleasedAfterException::class, fn (JobReleasedAfterException $event) => $this->finishJob($event->job->getJobId(), $event->connectionName, $event->job->resolveName(), 'released'));
        Event::listen(WorkerIdle::class, fn (WorkerIdle $event) => $this->idle($event->queue));

        Event::listen(ScheduledTaskFinished::class, fn (ScheduledTaskFinished $event) => $this->store->record([
            ['metric' => 'papyrus_schedule_task_duration_seconds', 'labels' => ['task' => $this->taskLabel($event->task)], 'value' => $event->runtime],
        ]));
        Event::listen(ScheduledTaskFailed::class, fn (ScheduledTaskFailed $event) => $this->store->record([
            ['metric' => 'papyrus_schedule_task_failures_total', 'labels' => ['task' => $this->taskLabel($event->task)], 'value' => 1],
        ]));

        Event::listen(ResponseReceived::class, function (ResponseReceived $event): void {
            $kind = $this->suwayomiKind($event->request);

            if ($kind === null) {
                return;
            }

            $seconds = $event->response->handlerStats()['total_time'] ?? null;

            if (is_numeric($seconds)) {
                $this->store->record([
                    ['metric' => 'papyrus_suwayomi_request_duration_seconds', 'labels' => [
                        'kind' => $kind,
                        'status' => intdiv($event->response->status(), 100).'xx',
                    ], 'value' => (float) $seconds],
                ]);
            }
        });
        Event::listen(ConnectionFailed::class, function (ConnectionFailed $event): void {
            $kind = $this->suwayomiKind($event->request);

            if ($kind !== null) {
                $this->store->record([
                    ['metric' => 'papyrus_suwayomi_connection_failures_total', 'labels' => ['kind' => $kind], 'value' => 1],
                ]);
            }
        });

        $app->make(HttpKernel::class)->prependMiddleware(ProfileRequests::class);
    }

    private function finishJob(string|int|null $id, string $connection, string $job, string $outcome): void
    {
        $key = $this->jobKey($id, $connection);
        $started = $this->jobStarts[$key] ?? null;
        unset($this->jobStarts[$key]);

        $observations = $this->drainIdlePolls();
        $observations[] = ['metric' => 'papyrus_queue_worker_memory_bytes', 'labels' => ['connection' => $connection], 'value' => memory_get_usage()];

        if ($started !== null) {
            $observations[] = ['metric' => 'papyrus_queue_job_duration_seconds', 'labels' => [
                'job' => $job,
                'outcome' => $outcome,
            ], 'value' => microtime(true) - $started];
        }

        $this->store->record($observations);
    }

    private function idle(string $queue): void
    {
        $this->idlePolls[$queue] = ($this->idlePolls[$queue] ?? 0) + 1;

        if (microtime(true) - $this->idleFlushedAt >= self::IDLE_FLUSH_SECONDS) {
            $this->store->record($this->drainIdlePolls());
        }
    }

    /**
     * @return list<array{metric: string, labels: array<string, string>, value: int}>
     */
    private function drainIdlePolls(): array
    {
        $observations = [];

        foreach ($this->idlePolls as $queue => $count) {
            $observations[] = ['metric' => 'papyrus_queue_worker_idle_polls_total', 'labels' => ['queue' => (string) $queue], 'value' => $count];
        }

        $this->idlePolls = [];
        $this->idleFlushedAt = microtime(true);

        return $observations;
    }

    private function jobKey(string|int|null $id, string $connection): string
    {
        return $connection.':'.($id ?? '');
    }

    /**
     * The task's name rather than its command line, which carries the PHP binary's path.
     */
    private function taskLabel(ScheduledEvent $task): string
    {
        return mb_substr($task->description ?? 'unnamed', 0, 120);
    }

    /**
     * Classifies a call to the configured Suwayomi address. Anything else returns null, so calls
     * to AniList and other hosts are not recorded.
     */
    private function suwayomiKind(ClientRequest $request): ?string
    {
        $base = rtrim((string) config('papyrus.suwayomi.url'), '/');
        $url = $request->url();

        if ($base === '' || ! str_starts_with($url, $base.'/')) {
            return null;
        }

        $path = (string) parse_url($url, PHP_URL_PATH);

        return $path === (string) config('papyrus.suwayomi.graphql_path', '/api/graphql') ? 'graphql' : 'file';
    }
}
