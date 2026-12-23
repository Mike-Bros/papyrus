# Profiling mode

An opt-in mode for people who host Papyrus and want to know what it costs to run: how much CPU and
memory an idle install uses, which requests and jobs use the rest, and how long Suwayomi takes to
answer. It is off by default. With it off nothing is installed and `/metrics` answers 404.

## Turning it on

Set two values in the install's `.env` and restart the containers (or the packaged install):

```bash
PAPYRUS_PROFILING=true
# Generate one: php -r "echo bin2hex(random_bytes(24)), PHP_EOL;"
PAPYRUS_PROFILING_TOKEN=
```

The Docker entrypoint runs `config:cache` on start, so a change to `.env` takes effect only after
the web container restarts. The queue worker reads the same `.env` and records its own metrics once
it restarts too.

| Variable                          | Default                                    | Effect                                                                                       |
| --------------------------------- | ------------------------------------------ | -------------------------------------------------------------------------------------------- |
| `PAPYRUS_PROFILING`               | `false`                                    | Installs the recorder and opens `/metrics`.                                                  |
| `PAPYRUS_PROFILING_TOKEN`         | empty                                      | Bearer token for `/metrics`. With it empty the endpoint stays 404 even when profiling is on. |
| `PAPYRUS_PROFILING_SERVER_TIMING` | `true`                                     | Adds a `Server-Timing` header to every response while profiling is on.                       |
| `PAPYRUS_PROFILING_SLOW_MS`       | `0`                                        | Logs a warning for any request at or over this many milliseconds. `0` is off.                |
| `PAPYRUS_PROFILING_PATH`          | `storage/framework/profiling/metrics.json` | Where the metrics file lives.                                                                |

To stop, set `PAPYRUS_PROFILING=false` and restart. The metrics file stays where it is and can be
deleted.

## What it records

The web server, the queue worker and the scheduler each add to one JSON file under storage. A file
is used because FrankenPHP runs in classic mode, where nothing survives between requests in memory,
and because it needs no PHP extension that the Docker image or the Windows runtime lacks. Each
request takes one locked read and write of that file.

| Metric                                         | Type      | Labels                                                                                                           |
| ---------------------------------------------- | --------- | ---------------------------------------------------------------------------------------------------------------- |
| `papyrus_http_requests_total`                  | counter   | `method`, `route`, `status` (`2xx`, `4xx` and so on)                                                             |
| `papyrus_http_request_duration_seconds`        | histogram | `route`. Measured from `REQUEST_TIME_FLOAT`, so it includes the framework boot classic mode repeats per request. |
| `papyrus_http_request_peak_memory_bytes`       | histogram | `route`                                                                                                          |
| `papyrus_http_request_queries`                 | histogram | `route`                                                                                                          |
| `papyrus_http_request_query_seconds_total`     | counter   | `route`                                                                                                          |
| `papyrus_queue_job_duration_seconds`           | histogram | `job` (class name), `outcome` (`processed`, `failed`, `released`)                                                |
| `papyrus_queue_worker_idle_polls_total`        | counter   | `queue`. Flushed at most once a minute, or with the next job.                                                    |
| `papyrus_queue_worker_memory_bytes`            | gauge     | `connection`                                                                                                     |
| `papyrus_schedule_task_duration_seconds`       | histogram | `task` (the schedule name)                                                                                       |
| `papyrus_schedule_task_failures_total`         | counter   | `task`                                                                                                           |
| `papyrus_suwayomi_request_duration_seconds`    | histogram | `kind` (`graphql` or `file`), `status`                                                                           |
| `papyrus_suwayomi_connection_failures_total`   | counter   | `kind`                                                                                                           |
| `papyrus_profiling_dropped_observations_total` | counter   | none. Counts observations dropped once the file holds 2,000 series.                                              |

Read when `/metrics` is served, describing the process that serves it:

| Metric                                                    | Notes                                                                                                                                                                                  |
| --------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `papyrus_build_info`                                      | `version`, `php`, `sapi`                                                                                                                                                               |
| `papyrus_process_resident_memory_bytes`                   | From `/proc/self/status`. On the web server this is the whole FrankenPHP process. Absent on Windows.                                                                                   |
| `papyrus_php_memory_usage_bytes`                          | The scrape request's own PHP memory.                                                                                                                                                   |
| `papyrus_opcache_*`                                       | `enabled`, shared memory used, free and wasted, interned strings, cached scripts, hits, misses, out of memory restarts. FrankenPHP threads share one opcache, so this is the server's. |
| `papyrus_queue_jobs_pending`, `papyrus_queue_jobs_failed` | Row counts in `jobs` and `failed_jobs`, when the queue driver is `database`.                                                                                                           |
| `papyrus_profiling_started_timestamp_seconds`             | When the file was created or last reset.                                                                                                                                               |

`route` is the route name, or the URI template such as `series/{series}` when the route has none,
never the path a reader visited. Livewire sends every component update to one route, so that label
carries the first component's name as well. `route:cache` names unnamed routes
`generated::<random>`, and those are replaced by the template.

## Reading it

### `/metrics`

```bash
curl -H "Authorization: Bearer $PAPYRUS_PROFILING_TOKEN" http://127.0.0.1:8000/metrics
```

The response is Prometheus text format. A missing or wrong token gets 401.

The request's `Host` must be one the app trusts: `127.0.0.1`, `localhost`, or the host in `APP_URL`.
A scrape addressed to a container name such as `papyrus-web:8000` gets 400 from the trusted host
check, which applies to every route. From the Docker host, scrape the published port on
`127.0.0.1`. A Prometheus job looks like this:

```yaml
scrape_configs:
    - job_name: papyrus
      metrics_path: /metrics
      authorization:
          type: Bearer
          credentials_file: /etc/prometheus/papyrus-token
      static_configs:
          - targets: ["127.0.0.1:8000"]
```

If the app is behind a forward-auth proxy, keep the scrape on the published port rather than
sending it through the proxy.

### `php artisan papyrus:metrics`

Prints the same text. Notes go to stderr, so stdout can feed a node exporter textfile collector:

```bash
docker compose exec -T papyrus-web php artisan papyrus:metrics > papyrus.prom
docker compose exec -T papyrus-web php artisan papyrus:metrics --reset
```

The scrape-time values in the command's output describe the CLI process, not the web server. Its
opcache is off (`opcache.enable_cli=0`), so use `/metrics` for opcache and process memory.
`--reset` empties the file after printing it, which is how to measure a fixed window: reset, wait,
read.

### `Server-Timing`

Every response carries a header like this while profiling is on, and browser developer tools show
it in the network panel's timing tab:

```
Server-Timing: boot;dur=4.8, app;dur=28.7, db;dur=20.8;desc="5 queries", mem;desc="1.5 MiB peak"
```

`boot` is PHP start to the first middleware, `app` is the rest of the pipeline, and `db` is the
summed query time. Any reader of the install can see this header, so turn it off with
`PAPYRUS_PROFILING_SERVER_TIMING=false` on a shared install if that matters.

### Slow requests

With `PAPYRUS_PROFILING_SLOW_MS=500`, a request that takes 500ms or more logs a warning with its
method, route, status, duration, peak memory and query count.

## What it does not expose

No path, query string, user id, email, series title or search term reaches a label. Labels are route
names and templates, job class names, schedule names and the two Suwayomi call kinds. The Suwayomi
URL, credentials and tokens are never read by the recorder, and calls to other hosts, AniList for
example, are not recorded at all. The endpoint starts no session, so a scrape writes no session row.

## What it costs

Measured on a local build of the Docker image, 200 requests per run, CPU from the container's
cgroup:

| Request                    | Profiling off       | Profiling on        |
| -------------------------- | ------------------- | ------------------- |
| `GET /up`                  | 7.0 to 8.9 ms CPU   | 7.3 to 10.1 ms CPU  |
| `GET /login` (100 per run) | 26.7 to 28.5 ms CPU | 26.2 to 28.8 ms CPU |

On `/up` the difference is about 0.2 to 0.3ms per request in the two quieter runs. On `/login` it
is inside the run to run noise. With profiling off, the provider reads one config value at boot and
installs nothing: no middleware, no query listener, no event listeners and no file.

## FrankenPHP and Caddy metrics

Caddy and FrankenPHP have their own Prometheus metrics: request counts and latency per server,
`frankenphp_busy_threads`, `frankenphp_total_threads`, `frankenphp_queue_depth` and opcache restart
counts. The shipped Caddyfile turns the admin API off, so they are not exposed. A host can mount its
own Caddyfile that enables them on a second port:

```caddyfile
{
	admin off
	auto_https off
	metrics

	frankenphp {
		max_threads 8
	}
}

http://:8000 {
	root /app/public
	encode zstd br gzip
	php_server
}

http://:9180 {
	metrics
}
```

```yaml
# compose.override.yaml
services:
    papyrus-web:
        volumes:
            - ./Caddyfile.metrics:/etc/caddy/Caddyfile:ro
        ports:
            - "127.0.0.1:9180:9180"
```

Checked against FrankenPHP 1.14 with Caddy 2.11 in the Docker image: `GET :9180/metrics` returned the
`caddy_http_*` and `frankenphp_*` families above. Publish that port to loopback or a private network
only, because it has no authentication.

## Idle findings, December 2026

Measured on one Docker Compose host (6 cores, 29 GiB) running three Papyrus stacks, two on a 1.7.1
build and one on the staging image, with no reader active. These are why this mode exists, and each
follow-up below is a separate change.

### The 3% idle CPU in `docker stats` is the health check

`docker stats` showed `papyrus-web` at 3.2% and the staging web container at 3.9%. Over 120 seconds,
read from each container's cgroup `cpu.stat`, the averages were:

| Container                   | CPU over 120s    | Share of one core |
| --------------------------- | ---------------- | ----------------- |
| web (three stacks)          | 0.169 to 0.216 s | 0.14 to 0.18%     |
| queue worker (three stacks) | 0.129 to 0.141 s | 0.11 to 0.12%     |
| Suwayomi (three stacks)     | 0.266 to 0.470 s | 0.22 to 0.39%     |

Sampling the web container's counter once a second for 70 seconds, the only seconds with more than
2ms of CPU were three, 30 seconds apart, at 38ms, 46ms and 43ms, each at a health check's start
time. Running `docker stats --no-stream` in a loop for 65 seconds gave 33 readings: 31 at 0.02% or
less and two at 3.74% and 4.02%, during the two health checks in that window. A one second sample
that contains a 40ms burst reads as 4%.

So an idle web container costs about 40ms of CPU every 30 seconds, and nearly all of it is the
Compose health check (`curl -fsS http://127.0.0.1:8000/up` every 30s). Ten runs of each part, twice:

| Step                                                      | CPU in the container's cgroup |
| --------------------------------------------------------- | ----------------------------- |
| `docker exec` of `true`                                   | 20.1 to 21.3 ms               |
| `docker exec` of `sh -c true`                             | 20.8 to 21.9 ms               |
| `docker exec` of `curl --version`                         | 30.6 to 33.3 ms               |
| `docker exec` of `curl /up` without `sh`                  | 41.9 ms                       |
| `docker exec` of `sh -c 'curl /up'`, the configured check | 39.1 to 39.5 ms               |
| `GET /up` from the host, no exec                          | 8.7 to 9.5 ms                 |

About half is the container runtime starting a process in the container, a quarter is curl starting,
and a quarter is PHP booting Laravel to answer `/up`. The `sh` wrapper costs about 1ms. At 2,880
checks a day that is about 115 CPU seconds a day per web container.

The worker's check, `grep -q queue:work /proc/1/cmdline`, pays the same exec cost of about 20ms
every 30 seconds. The rest of the worker's idle CPU is `queue:work --sleep=3` polling SQLite, about
1ms a poll by subtraction. That figure is inferred, not measured directly;
`papyrus_queue_worker_idle_polls_total` exists to measure it.

### Other things checked

- FrankenPHP 1.14.1, PHP 8.4, classic mode with `max_threads 8`. No worker mode, so every request
  boots the framework. `config:cache`, `route:cache` and `view:cache` run at start; `event:cache`
  does not.
- Opcache is on with `validate_timestamps=0`, `memory_consumption=128` and JIT off. The web
  container's cgroup showed 32 MiB of shared memory, which is opcache, and 34 MiB anonymous.
- Every `wire:poll` in the views is conditional on work in progress and carries `.visible`, so no
  page polls when nothing is running or no tab is open.
- No access log is written, and the web container logged nothing in the 10 minutes checked.
- The Compose file has no scheduler service, so `schedule:work` never runs in Docker. The download
  sync, the hourly library check, the nightly database snapshot and the import review expiry are
  not running on Docker installs. That is a functional gap rather than a cost, but adding a
  scheduler will add idle CPU, because `SyncDownloads` is scheduled every ten seconds.
- Suwayomi is the largest memory user at 320 to 394 MiB idle, with a cgroup peak of 1,402 MiB in one
  stack. The image sets `-XX:TrimNativeHeapInterval`, `-XX:G1PeriodicGCInterval` and the heap free
  ratios but no `-Xmx`, so the JVM's ceiling is a quarter of host RAM.

### Follow-ups

Each of these is small and separate, and each should be checked with this mode on before and after.

1. **Health check interval.** 30s to 120s, with `start_interval: 2s` so a new container still turns
   healthy quickly (needs Docker Engine 25 or later). Measured cost per check is about 40ms, so this
   cuts the web container's idle CPU by about three quarters.
2. **Drop or slow the worker's health check.** PID 1 is `queue:work` for as long as the container is
   up, so the `grep` only repeats what `restart: unless-stopped` already knows, for about 20ms every
   30 seconds.
3. **Add the missing scheduler service**, measured with this mode on, since it will be the largest
   idle cost once it exists.
4. **Worker sleep.** `--sleep=3` against `--sleep=10`, measured with
   `papyrus_queue_worker_idle_polls_total`, traded against how quickly a queued job starts.
5. **Suwayomi heap ceiling.** Document a `JAVA_TOOL_OPTIONS=-Xmx...` value once a peak has been
   measured under a real library refresh. Not yet measured.
6. **`event:cache` in the entrypoint.** Not yet measured; Laravel's event discovery may be cheap here.
