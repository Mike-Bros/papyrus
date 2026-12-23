<?php

namespace App\Profiling;

use App\Support\Versions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Renders the stored metrics plus a few values read at scrape time in the Prometheus text format.
 *
 * The scrape-time values describe the process that renders them. Served by the web server, that
 * is the FrankenPHP process and its shared opcache; printed by `papyrus:metrics`, it is a CLI
 * process, whose opcache is off by default and whose memory says nothing about the server.
 */
final class Exposition
{
    public function __construct(
        private readonly MetricsStore $store,
        private readonly Versions $versions,
    ) {}

    public function render(): string
    {
        $data = $this->store->read();
        $lines = [];

        foreach ($this->group($data['series']) as $name => $series) {
            $definition = Catalog::definition($name);

            if ($definition === null) {
                continue;
            }

            $lines[] = "# HELP {$name} {$definition['help']}";
            $lines[] = "# TYPE {$name} {$definition['type']}";

            foreach ($series as $entry) {
                $labels = $this->labels($entry['labels'] ?? []);

                if ($definition['type'] !== Catalog::HISTOGRAM) {
                    $lines[] = $name.$this->format($labels).' '.$this->number($entry['value'] ?? 0);

                    continue;
                }

                $cumulative = 0;
                $counts = is_array($entry['buckets'] ?? null) ? $entry['buckets'] : [];

                foreach (Catalog::buckets($name) as $index => $bound) {
                    $cumulative += (int) ($counts[$index] ?? 0);
                    $lines[] = $name.'_bucket'.$this->format($labels + ['le' => $this->number($bound)]).' '.$cumulative;
                }

                $lines[] = $name.'_bucket'.$this->format($labels + ['le' => '+Inf']).' '.(int) ($entry['count'] ?? 0);
                $lines[] = $name.'_sum'.$this->format($labels).' '.$this->number($entry['sum'] ?? 0);
                $lines[] = $name.'_count'.$this->format($labels).' '.(int) ($entry['count'] ?? 0);
            }
        }

        foreach ($this->live($data['started']) as [$name, $type, $help, $labels, $value]) {
            $lines[] = "# HELP {$name} {$help}";
            $lines[] = "# TYPE {$name} {$type}";
            $lines[] = $name.$this->format($this->labels($labels)).' '.$this->number($value);
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  array<string, array<string, mixed>>  $series
     * @return array<string, list<array<string, mixed>>>
     */
    private function group(array $series): array
    {
        $grouped = [];

        foreach ($series as $entry) {
            if (is_string($entry['name'] ?? null)) {
                $grouped[$entry['name']][] = $entry;
            }
        }

        ksort($grouped);

        return $grouped;
    }

    /**
     * @return list<array{0: string, 1: string, 2: string, 3: array<string, string>, 4: float|int}>
     */
    private function live(float $started): array
    {
        $gauges = [
            ['papyrus_build_info', Catalog::GAUGE, 'Papyrus and PHP versions.', [
                'version' => $this->versions->papyrus() ?? 'unknown',
                'php' => PHP_VERSION,
                'sapi' => PHP_SAPI,
            ], 1],
            ['papyrus_profiling_started_timestamp_seconds', Catalog::GAUGE, 'When the metrics store was created or last reset.', [], $started],
            ['papyrus_php_memory_usage_bytes', Catalog::GAUGE, 'PHP memory of the process rendering this response.', [], memory_get_usage()],
        ];

        $resident = $this->residentBytes();

        if ($resident !== null) {
            $gauges[] = ['papyrus_process_resident_memory_bytes', Catalog::GAUGE, 'Resident memory of the process rendering this response, from /proc. On the web server this is the whole FrankenPHP process.', [], $resident];
        }

        foreach ($this->opcache() as $key => [$help, $value]) {
            $gauges[] = ['papyrus_opcache_'.$key, Catalog::GAUGE, $help, [], $value];
        }

        foreach ($this->queueDepth() as [$name, $help, $labels, $value]) {
            $gauges[] = [$name, Catalog::GAUGE, $help, $labels, $value];
        }

        return $gauges;
    }

    private function residentBytes(): ?int
    {
        $status = @file_get_contents('/proc/self/status');

        if (! is_string($status) || preg_match('/^VmRSS:\s+(\d+)\s+kB/m', $status, $match) !== 1) {
            return null;
        }

        return (int) $match[1] * 1024;
    }

    /**
     * @return array<string, array{0: string, 1: float|int}>
     */
    private function opcache(): array
    {
        $status = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;

        if (! is_array($status)) {
            return ['enabled' => ['Whether opcache is active in this process.', 0]];
        }

        $memory = is_array($status['memory_usage'] ?? null) ? $status['memory_usage'] : [];
        $strings = is_array($status['interned_strings_usage'] ?? null) ? $status['interned_strings_usage'] : [];
        $stats = is_array($status['opcache_statistics'] ?? null) ? $status['opcache_statistics'] : [];

        return [
            'enabled' => ['Whether opcache is active in this process.', ($status['opcache_enabled'] ?? false) ? 1 : 0],
            'memory_used_bytes' => ['Opcache shared memory in use.', (int) ($memory['used_memory'] ?? 0)],
            'memory_free_bytes' => ['Opcache shared memory free.', (int) ($memory['free_memory'] ?? 0)],
            'memory_wasted_bytes' => ['Opcache shared memory wasted by invalidated scripts.', (int) ($memory['wasted_memory'] ?? 0)],
            'interned_strings_used_bytes' => ['Opcache interned string buffer in use.', (int) ($strings['used_memory'] ?? 0)],
            'cached_scripts' => ['Scripts held in opcache.', (int) ($stats['num_cached_scripts'] ?? 0)],
            'hits_total' => ['Opcache hits since the cache started.', (int) ($stats['hits'] ?? 0)],
            'misses_total' => ['Opcache misses since the cache started.', (int) ($stats['misses'] ?? 0)],
            'oom_restarts_total' => ['Opcache restarts caused by running out of memory.', (int) ($stats['oom_restarts'] ?? 0)],
        ];
    }

    /**
     * Queue backlog from the database queue tables. Read only, and skipped for other drivers.
     *
     * @return list<array{0: string, 1: string, 2: array<string, string>, 3: int}>
     */
    private function queueDepth(): array
    {
        if (config('queue.default') !== 'database') {
            return [];
        }

        try {
            $table = (string) config('queue.connections.database.table', 'jobs');
            $gauges = [];

            foreach (DB::table($table)->selectRaw('queue, count(*) as total')->groupBy('queue')->get() as $row) {
                $gauges[] = ['papyrus_queue_jobs_pending', 'Jobs waiting in the database queue, by queue.', ['queue' => (string) $row->queue], (int) $row->total];
            }

            if (Schema::hasTable('failed_jobs')) {
                $gauges[] = ['papyrus_queue_jobs_failed', 'Rows in failed_jobs.', [], DB::table('failed_jobs')->count()];
            }

            return $gauges;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param  mixed  $labels
     * @return array<string, string>
     */
    private function labels($labels): array
    {
        if (! is_array($labels)) {
            return [];
        }

        $clean = [];

        foreach ($labels as $key => $value) {
            if (is_string($key) && preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $key) === 1 && is_scalar($value)) {
                $clean[$key] = (string) $value;
            }
        }

        return $clean;
    }

    /**
     * @param  array<string, string>  $labels
     */
    private function format(array $labels): string
    {
        if ($labels === []) {
            return '';
        }

        $pairs = [];

        foreach ($labels as $key => $value) {
            $pairs[] = $key.'="'.str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], $value).'"';
        }

        return '{'.implode(',', $pairs).'}';
    }

    private function number(mixed $value): string
    {
        if (! is_numeric($value)) {
            return '0';
        }

        $float = (float) $value;

        if (floor($float) === $float && abs($float) < 1e15) {
            return (string) (int) $float;
        }

        return rtrim(rtrim(sprintf('%.6F', $float), '0'), '.');
    }
}
