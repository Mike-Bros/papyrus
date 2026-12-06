# Staging deployment

`staging` is the deployment branch for the home lab. `main` remains the release branch.

A push to `staging`, or a manual `deploy-staging` workflow run, builds the staging container,
pushes it to GitHub Container Registry, and optionally calls a webhook on the staging host to
pull the new image and restart the stack.

## What the workflow publishes

`.github/workflows/deploy-staging.yml` builds the repository `Dockerfile` and pushes:

- `ghcr.io/<owner>/papyrus:staging`
- `ghcr.io/<owner>/papyrus:staging-<sha>`

The workflow refuses to run from any branch other than `staging`. It only calls the deploy
webhook when the staging environment has a webhook URL configured.

These are staging tags. Production releases use `docker-release.yml` and publish the versioned
image; see [DOCKER.md](DOCKER.md#published-images).

## Repository setup

Create an environment named `staging` under **Settings > Environments**, then add these
environment secrets:

- `STAGING_DEPLOY_WEBHOOK_URL`: the HTTPS endpoint on the staging host.
- `STAGING_DEPLOY_TOKEN`: the Bearer token that endpoint expects.

Optionally set **Deployment branches and tags** to allow only `staging`. The workflow already
checks the branch, and this adds a second layer at the environment.

The GHCR package is public for this repository. If it is made private under the package
settings, authenticate the staging host to `ghcr.io` with a token that has `read:packages`.

## Webhook contract

The workflow sends:

```http
POST <STAGING_DEPLOY_WEBHOOK_URL>
Authorization: Bearer <STAGING_DEPLOY_TOKEN>
Content-Type: application/json

{"ref":"staging","sha":"<commit>","image":"ghcr.io/<owner>/papyrus:staging"}
```

The endpoint should verify the token, pull the image, recreate the staging containers, and
return a 2xx response. If the pull and restart take longer than the reverse proxy timeout,
return `202 Accepted` immediately and do the work in the background, or raise
`proxy_read_timeout` for that route. A synchronous pull that exceeds the proxy timeout makes
the workflow report a 504 even when the deploy eventually finishes.

A health check on the staging address before returning is useful. The staging host should not
be exposed without the proxy and the token.

## Host layout

Use a separate checkout and a separate Compose project from production:

```bash
git clone https://github.com/graynb25/papyrus.git /srv/papyrus-staging
cd /srv/papyrus-staging
git switch staging
cp .env.example .env
```

The staging `.env` needs its own `APP_KEY`, `APP_URL`, database path, Suwayomi data path, and
`SUWAYOMI_PASSWORD`. Set `SESSION_SECURE_COOKIE=true` and `TRUSTED_PROXIES` for the reverse
proxy. Keep SQLite and Suwayomi's H2 database on local disk, not on NFS or SMB.

Start the stack under its own project name so it cannot collide with production:

```bash
docker compose -p papyrus-staging up -d
```

Point the staging hostname at the published web port and add the staging application to the
reverse proxy and Authentik configuration.

## Deploying main to staging

Fast-forward the branch, which triggers the workflow:

```bash
git fetch origin main
git switch staging
git merge --ff-only origin/main
git push origin staging
```

To redeploy the current staging commit without a new commit:

```bash
gh workflow run deploy-staging.yml --ref staging
```

## Rollback

Every build keeps an immutable `:staging-<sha>` tag. Pin the Compose image to the previous
commit tag, or revert the change on `main` and fast-forward `staging` again. The database is
separate from production, so a staging rollback cannot touch the reader's library.

## Repository access

The repository is public, so the host can fetch `staging` over HTTPS without a deploy key. If
a deploy key is used, it is repository-level, read-only, generated on the host, and registered
under **Settings > Deploy keys**. It can read every branch; the deployment script chooses
`staging`.

## Not the Windows release

This document covers the server deployment only. The Windows installer and portable remain the
desktop path and are built from the release process described in
[RELEASE-STATUS.md](RELEASE-STATUS.md) and [DISTRIBUTION.md](DISTRIBUTION.md).
