<?php

namespace App\Profiling;

/**
 * Every metric the profiling mode records, with its type, help text and histogram buckets.
 *
 * Labels are limited to values the code defines (route names, job classes, request kinds), never
 * paths, query strings or anything a reader typed, so the series count stays bounded and the
 * endpoint cannot leak library contents.
 */
final class Catalog
{
    public const COUNTER = 'counter';

    public const GAUGE = 'gauge';

    public const HISTOGRAM = 'histogram';

    private const SECONDS_FAST = [0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1, 2.5, 5, 10, 30];

    private const SECONDS_SLOW = [0.01, 0.05, 0.1, 0.5, 1, 5, 10, 30, 60, 300, 900, 3600];

    private const BYTES = [2097152, 4194304, 8388608, 16777216, 33554432, 67108864, 134217728, 268435456];

    private const COUNT = [0, 1, 2, 5, 10, 25, 50, 100, 250, 1000];

    /**
     * @var array<string, array{type: string, help: string, buckets?: list<float|int>}>
     */
    private const METRICS = [
        'papyrus_http_requests_total' => [
            'type' => self::COUNTER,
            'help' => 'HTTP requests handled, by method, route and status class.',
        ],
        'papyrus_http_request_duration_seconds' => [
            'type' => self::HISTOGRAM,
            'help' => 'Wall time from the PHP request start, including framework boot, to the response.',
            'buckets' => self::SECONDS_FAST,
        ],
        'papyrus_http_request_peak_memory_bytes' => [
            'type' => self::HISTOGRAM,
            'help' => 'PHP peak memory of a request, as memory_get_peak_usage() reports it.',
            'buckets' => self::BYTES,
        ],
        'papyrus_http_request_queries' => [
            'type' => self::HISTOGRAM,
            'help' => 'Database queries run by a request.',
            'buckets' => self::COUNT,
        ],
        'papyrus_http_request_query_seconds_total' => [
            'type' => self::COUNTER,
            'help' => 'Time spent in database queries, summed over requests.',
        ],
        'papyrus_queue_job_duration_seconds' => [
            'type' => self::HISTOGRAM,
            'help' => 'Queue job run time, by job class and outcome.',
            'buckets' => self::SECONDS_SLOW,
        ],
        'papyrus_queue_worker_idle_polls_total' => [
            'type' => self::COUNTER,
            'help' => 'Times a queue worker polled and found no job.',
        ],
        'papyrus_queue_worker_memory_bytes' => [
            'type' => self::GAUGE,
            'help' => 'PHP memory of a queue worker after its last recorded event.',
        ],
        'papyrus_schedule_task_duration_seconds' => [
            'type' => self::HISTOGRAM,
            'help' => 'Scheduled task run time, by task.',
            'buckets' => self::SECONDS_SLOW,
        ],
        'papyrus_schedule_task_failures_total' => [
            'type' => self::COUNTER,
            'help' => 'Scheduled tasks that threw.',
        ],
        'papyrus_suwayomi_request_duration_seconds' => [
            'type' => self::HISTOGRAM,
            'help' => 'Suwayomi call latency as the HTTP client measured it, by kind and status class.',
            'buckets' => self::SECONDS_FAST,
        ],
        'papyrus_suwayomi_connection_failures_total' => [
            'type' => self::COUNTER,
            'help' => 'Suwayomi calls that failed before a response arrived.',
        ],
        'papyrus_profiling_dropped_observations_total' => [
            'type' => self::COUNTER,
            'help' => 'Observations dropped because the store reached its series limit.',
        ],
    ];

    /**
     * @return array{type: string, help: string, buckets?: list<float|int>}|null
     */
    public static function definition(string $name): ?array
    {
        return self::METRICS[$name] ?? null;
    }

    /**
     * @return list<float|int>
     */
    public static function buckets(string $name): array
    {
        return self::METRICS[$name]['buckets'] ?? [];
    }

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return array_keys(self::METRICS);
    }
}
