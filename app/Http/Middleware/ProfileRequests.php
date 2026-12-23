<?php

namespace App\Http\Middleware;

use App\Profiling\MetricsStore;
use App\Profiling\QueryTally;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Records request timing, memory and query counts while profiling is on.
 *
 * Only prepended to the global stack by Hooks when PAPYRUS_PROFILING is true, so an install with
 * profiling off never runs it.
 */
final class ProfileRequests
{
    private const METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];

    public function __construct(
        private readonly MetricsStore $store,
        private readonly QueryTally $queries,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->queries->reset();
        $entered = microtime(true);
        $started = $this->requestStart($request, $entered);

        $response = $next($request);

        $finished = microtime(true);
        $route = $this->routeLabel($request);
        $total = max(0.0, $finished - $started);
        $memory = memory_get_peak_usage();
        $labels = [
            'method' => in_array($request->getMethod(), self::METHODS, true) ? $request->getMethod() : 'OTHER',
            'route' => $route,
            'status' => intdiv($response->getStatusCode(), 100).'xx',
        ];

        $this->store->record([
            ['metric' => 'papyrus_http_requests_total', 'labels' => $labels, 'value' => 1],
            ['metric' => 'papyrus_http_request_duration_seconds', 'labels' => ['route' => $route], 'value' => $total],
            ['metric' => 'papyrus_http_request_peak_memory_bytes', 'labels' => ['route' => $route], 'value' => $memory],
            ['metric' => 'papyrus_http_request_queries', 'labels' => ['route' => $route], 'value' => $this->queries->count],
            ['metric' => 'papyrus_http_request_query_seconds_total', 'labels' => ['route' => $route], 'value' => $this->queries->milliseconds / 1000],
        ]);

        if ((bool) config('papyrus.profiling.server_timing', true)) {
            $response->headers->set('Server-Timing', sprintf(
                'boot;dur=%.1f, app;dur=%.1f, db;dur=%.1f;desc="%d queries", mem;desc="%.1f MiB peak"',
                ($entered - $started) * 1000,
                ($finished - $entered) * 1000,
                $this->queries->milliseconds,
                $this->queries->count,
                $memory / 1048576,
            ));
        }

        $slow = (int) config('papyrus.profiling.slow_ms', 0);

        if ($slow > 0 && $total * 1000 >= $slow) {
            Log::warning('Slow request', $labels + [
                'ms' => round($total * 1000, 1),
                'peak_mib' => round($memory / 1048576, 1),
                'queries' => $this->queries->count,
            ]);
        }

        return $response;
    }

    /**
     * REQUEST_TIME_FLOAT is set by the SAPI before PHP runs, so the duration includes the
     * framework boot that classic mode repeats on every request.
     */
    private function requestStart(Request $request, float $fallback): float
    {
        $start = $request->server('REQUEST_TIME_FLOAT');

        return is_numeric($start) && (float) $start <= $fallback ? (float) $start : $fallback;
    }

    /**
     * The route name or URI template, never the concrete path, so ids and search terms stay out.
     * Livewire sends every component update to one route, so the first component's name is added.
     */
    private function routeLabel(Request $request): string
    {
        $route = $request->route();

        if (! $route instanceof Route) {
            return 'unmatched';
        }

        // route:cache names every unnamed route `generated::<random>`, which says nothing.
        $name = $route->getName();
        $label = $name === null || str_starts_with($name, 'generated::') ? $route->uri() : $name;

        if (str_ends_with($label, 'livewire.update')) {
            $component = $this->livewireComponent($request);

            return $component === null ? $label : $label.':'.$component;
        }

        return $label;
    }

    private function livewireComponent(Request $request): ?string
    {
        $components = $request->input('components');

        if (! is_array($components) || ! is_array($components[0] ?? null)) {
            return null;
        }

        $snapshot = $components[0]['snapshot'] ?? null;
        $decoded = is_string($snapshot) ? json_decode($snapshot, true) : null;
        $name = is_array($decoded) ? ($decoded['memo']['name'] ?? null) : null;

        if (! is_string($name) || mb_strlen($name) > 80 || preg_match('/^[\pL\pN\p{So}._:\-]+$/u', $name) !== 1) {
            return null;
        }

        return $name;
    }
}
