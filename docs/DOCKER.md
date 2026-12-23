# Running Papyrus with Docker

This setup runs Papyrus (web + queue worker) alongside Suwayomi-Server (`v2.4+` preview) on a private Docker network. Suwayomi is not published on any host port; only `papyrus-web` is exposed.

## Quick start

1. Copy `.env.example` to `.env` and fill in the required values:

   ```bash
   cp .env.example .env
   ```

   At minimum, set:
   - `APP_ENV=production` and `APP_DEBUG=false`
   - `APP_URL=https://manga.example.com` (or `http://localhost:8000` for local testing)
   - `APP_KEY=` generated with `echo "base64:$(openssl rand -base64 32)"`
   - `SUWAYOMI_USERNAME=papyrus` and `SUWAYOMI_PASSWORD=` generated with `openssl rand -hex 24`
   - `PAPYRUS_DEPLOYMENT_MODE=shared` (for multi-user) or `single` (one reader)
   - `LOG_CHANNEL=stderr`

2. Start the stack:

   ```bash
   docker compose up -d --build
   ```

3. Verify the Suwayomi connection:

   ```bash
   docker compose exec papyrus-web php artisan suwayomi:check
   ```

## Published images

Stable releases publish the server image to GitHub Container Registry:

| Tag | Meaning |
| --- | --- |
| `ghcr.io/graynb25/papyrus:1.7.1` | the exact 1.7.1 release |
| `ghcr.io/graynb25/papyrus:1.7` | the newest 1.7.x release |
| `ghcr.io/graynb25/papyrus:1` | the newest 1.x release |
| `ghcr.io/graynb25/papyrus:latest` | the newest stable release |

The exact version is built once from the release tag. The moving tags change only when a
newer stable release is published. A prerelease publishes only its exact version. Images are
`linux/amd64`. The 1.7.1 image digest is
`sha256:97ba918de6e3763dc245e5bf5e766e8a9ec95dccbe63478e81a85cddcd5173c1`.

The release job is [`docker-release.yml`](../.github/workflows/docker-release.yml). It
refuses a tag that is not on `main` and a tag whose name does not match `VERSION`.

The GHCR package is public, so no login is needed to pull it. If the package is made
private, authenticate with a token that can read packages before pulling.

```bash
export PAPYRUS_IMAGE=ghcr.io/graynb25/papyrus:1.7.1
docker compose pull papyrus-web papyrus-worker
docker compose up -d --no-build
```

Leave `PAPYRUS_IMAGE` unset to build from the checkout with
`docker compose up -d --build`. Pin the exact version or digest when a restart must use the
same image.

## Install as an app

When the stack is behind HTTPS, Chrome, Edge and Android can install Papyrus as a progressive
web app, and iPhone and iPad can add it to the Home Screen. The installed app needs the server
and caches only public shell assets and an offline page, never the library. See
[PWA.md](PWA.md) for the browser steps and the cache boundary.

## Storage notes

- Keep `PAPYRUS_DB_DIR` (SQLite) and `SUWAYOMI_DATA_DIR` (H2 database and extensions) on local disk, not on NFS or SMB. Both databases use file locking that breaks over network shares.
- `SUWAYOMI_DOWNLOADS_DIR` holds downloaded chapters (CBZ files by default) and is safe to point at a NAS or larger media volume.

## Running behind a reverse proxy

When terminating TLS at Nginx, Caddy, or Traefik:

1. Set `APP_URL` to the public HTTPS address and set `SESSION_SECURE_COOKIE=true`.
2. Set `TRUSTED_PROXIES=*` (or your proxy IP/CIDR) in `.env` so Laravel trusts `X-Forwarded-Proto` and `X-Forwarded-Host` for Livewire signed URLs, cookies, and passkeys.
3. Raise your proxy upload limit (for example `client_max_body_size 64M;` in Nginx) if readers upload `.tmb` or `.tachibk` backups through the browser.

## Profiling

Hosts who want to measure what the stack costs can set `PAPYRUS_PROFILING=true` and a
`PAPYRUS_PROFILING_TOKEN`, restart, and read request, queue, scheduler and Suwayomi timings from
`/metrics` in Prometheus format. It is off by default and installs nothing while off. See
[PROFILING.md](PROFILING.md), which also records what an idle stack was measured to cost.

## Staging

The `staging` branch uses the same image and Compose stack with its own `.env`, database, Suwayomi data, and Compose project name. See [STAGING.md](STAGING.md) for the container workflow, environment secrets, deploy webhook contract, and rollback.
