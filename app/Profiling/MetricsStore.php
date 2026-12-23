<?php

namespace App\Profiling;

use Throwable;

/**
 * A small JSON file that every PHP process adds its observations to under an exclusive lock.
 *
 * FrankenPHP runs in classic mode, so nothing survives between requests in memory, and the queue
 * worker is a separate process. A file under storage is the one place web, worker and scheduler
 * already share, it needs no extension (APCu is absent from both the Docker image and the packaged
 * Windows runtime), and it costs one locked read and write per request only while profiling is on.
 */
final class MetricsStore
{
    /** Exempt from the series limit, so a full store can still say that it is full. */
    private const DROPPED = 'papyrus_profiling_dropped_observations_total';

    public function __construct(
        private readonly string $path,
        private readonly int $maxSeries = 2000,
    ) {}

    /**
     * Apply several observations in one locked read-modify-write.
     *
     * Failure is swallowed on purpose: a full disk or an unwritable storage directory must never
     * turn a profiled request into an error.
     *
     * @param  list<array{metric: string, labels?: array<string, string>, value: float|int}>  $observations
     */
    public function record(array $observations): void
    {
        if ($observations === []) {
            return;
        }

        try {
            $this->withLock(function (array $data) use ($observations): array {
                foreach ($observations as $observation) {
                    $data = $this->apply($data, $observation['metric'], $observation['labels'] ?? [], (float) $observation['value']);
                }

                return $data;
            });
        } catch (Throwable) {
        }
    }

    /**
     * @return array{started: float, series: array<string, array<string, mixed>>}
     */
    public function read(): array
    {
        if (! is_file($this->path)) {
            return $this->empty();
        }

        $handle = @fopen($this->path, 'r');

        if ($handle === false) {
            return $this->empty();
        }

        try {
            flock($handle, LOCK_SH);

            return $this->decode((string) stream_get_contents($handle));
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public function reset(): void
    {
        $this->withLock(fn (): array => $this->empty());
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * @param  callable(array{started: float, series: array<string, array<string, mixed>>}): array{started: float, series: array<string, array<string, mixed>>}  $mutate
     */
    private function withLock(callable $mutate): void
    {
        $directory = dirname($this->path);

        if (! is_dir($directory)) {
            @mkdir($directory, 0o775, true);
        }

        $handle = fopen($this->path, 'c+');

        if ($handle === false) {
            return;
        }

        try {
            flock($handle, LOCK_EX);
            $data = $mutate($this->decode((string) stream_get_contents($handle)));
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
            fflush($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * @param  array{started: float, series: array<string, array<string, mixed>>}  $data
     * @param  array<string, string>  $labels
     * @return array{started: float, series: array<string, array<string, mixed>>}
     */
    private function apply(array $data, string $metric, array $labels, float $value): array
    {
        $definition = Catalog::definition($metric);

        if ($definition === null) {
            return $data;
        }

        ksort($labels);
        $key = $metric.'|'.http_build_query($labels);

        if (! isset($data['series'][$key])) {
            if ($metric !== self::DROPPED && count($data['series']) >= $this->maxSeries) {
                return $this->apply($data, self::DROPPED, [], 1);
            }

            $data['series'][$key] = ['name' => $metric, 'labels' => $labels] + match ($definition['type']) {
                Catalog::HISTOGRAM => ['count' => 0, 'sum' => 0.0, 'buckets' => array_fill(0, count(Catalog::buckets($metric)), 0)],
                default => ['value' => 0.0],
            };
        }

        $series = $data['series'][$key];

        switch ($definition['type']) {
            case Catalog::COUNTER:
                $series['value'] = (float) $series['value'] + $value;
                break;
            case Catalog::GAUGE:
                $series['value'] = $value;
                break;
            case Catalog::HISTOGRAM:
                $series['count'] = (int) $series['count'] + 1;
                $series['sum'] = (float) $series['sum'] + $value;
                $buckets = is_array($series['buckets']) ? $series['buckets'] : [];

                foreach (Catalog::buckets($metric) as $index => $bound) {
                    if ($value <= $bound) {
                        $buckets[$index] = (int) ($buckets[$index] ?? 0) + 1;
                        break;
                    }
                }

                $series['buckets'] = $buckets;
                break;
        }

        $data['series'][$key] = $series;

        return $data;
    }

    /**
     * @return array{started: float, series: array<string, array<string, mixed>>}
     */
    private function decode(string $contents): array
    {
        $decoded = $contents === '' ? null : json_decode($contents, true);

        if (! is_array($decoded) || ! is_array($decoded['series'] ?? null) || ! is_numeric($decoded['started'] ?? null)) {
            return $this->empty();
        }

        return ['started' => (float) $decoded['started'], 'series' => $decoded['series']];
    }

    /**
     * @return array{started: float, series: array<string, array<string, mixed>>}
     */
    private function empty(): array
    {
        return ['started' => microtime(true), 'series' => []];
    }
}
