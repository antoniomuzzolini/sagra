# Deploy (VPS + Docker)

The cheapest production shape: one small VPS (e.g. Hetzner CX22, ~€5/mese)
running the web app, a queue worker and the scheduler from a single image,
plus PostgreSQL — all via `docker compose`. Sessions, cache and the queue live
in Postgres, so there is no Redis to run, and FrankenPHP provides automatic
HTTPS, so there is no separate reverse proxy.

## Prerequisites

- A VPS with Docker + the Compose plugin.
- Ports 80 and 443 open.
- (For HTTPS) a domain with an `A` record pointing at the VPS IP.

## First deploy

```bash
git clone <repo> sagra && cd sagra
cp .env.docker.example .env
```

Fill in `.env`, then generate the two secrets it needs:

```bash
# App key
docker compose run --rm app php artisan key:generate --show   # paste into APP_KEY

# Web push (VAPID) keys — copy both into VAPID_PUBLIC_KEY / VAPID_PRIVATE_KEY
docker compose run --rm app php artisan webpush:vapid
```

Set `APP_DOMAIN` to your domain (Caddy then provisions HTTPS automatically).
Then:

```bash
docker compose up -d --build
```

The `app` container runs the migrations on boot (`RUN_MIGRATIONS=true`). Check
it came up:

```bash
docker compose ps
curl -fsS https://your-domain.example/up   # health endpoint
```

## Using Neon (managed Postgres) instead of the local DB

1. Remove (or stop) the `db` service in `docker-compose.yml`.
2. In `.env`, point the database at Neon — either `DB_URL` with the Neon
   connection string (`…?sslmode=require`), or `DB_HOST` / `DB_USERNAME` /
   `DB_PASSWORD` with the Neon values. Keep `DB_CONNECTION=pgsql`.

## Self-hosting at home (Cloudflare Tunnel)

Runs on any always-on machine — a mini-PC, a Raspberry Pi, or a Windows 11 PC
with Docker Desktop (WSL2). Home connections rarely have a public IP (CGNAT),
so instead of port-forwarding, a **Cloudflare Tunnel** gives a public HTTPS URL
with nothing opened on the router.

1. In the Cloudflare Zero Trust dashboard, create a **Tunnel** and copy its
   token. Add a **public hostname** (your domain) pointing at `http://app:80`.
2. In `.env`, set `CLOUDFLARE_TUNNEL_TOKEN=<token>`, `TRUSTED_PROXIES=*`,
   `APP_URL=https://your-domain`, and leave `APP_DOMAIN` empty (the app serves
   plain HTTP; the tunnel provides HTTPS).
3. Start everything, tunnel included:

   ```bash
   docker compose --profile tunnel up -d --build
   ```

If another service on the same machine already publishes ports 80/443 (the
`app` container fails with "port is already allocated"), move this app to free
ones in `.env` — the tunnel doesn't care which host ports are used:

```
APP_HTTP_PORT=8080
APP_HTTPS_PORT=8443
```

Reachability aside, the setup is identical to a VPS. Keep in mind a home box
depends on your power and internet staying up — for the days of the event a
VPS is more dependable.

### Just trying it out, with no domain (quick tunnel)

Without a domain there's no token and no fixed hostname, but Cloudflare hands
out a throwaway one:

```bash
docker compose --profile quick up -d
docker compose logs cloudflared-quick     # the https://<random>.trycloudflare.com URL
```

**The URL changes every time the tunnel restarts** (a reboot included), and the
old one dies with it. After each change, put the new one in `.env` and restart:

```
APP_URL=https://<the-new-url>.trycloudflare.com
TRUSTED_PROXIES=*
```

```bash
docker compose up -d
```

`APP_URL` matters more than it looks: links built while browsing take the host
from the request, but **notifications are sent from the queue worker**, outside
any request — those build their links from `APP_URL`, so a stale value sends
volunteers to a dead address.

Fine for a demo, unusable for a real event: anyone who saved the link to their
home screen loses the app at the next restart. For that, get a domain and use
the token tunnel above.

## Updating

```bash
git pull
docker compose up -d --build
```

Old images pile up over time; `docker image prune -f` reclaims the space.

## Auto-deploy on push

`scripts/deploy.ps1` (Windows) and `scripts/deploy.sh` (Linux/macOS) pull
`origin/main` and, only if there are new commits, rebuild and restart the
containers. Run them on a schedule for hands-off redeploys (poll interval =
how quickly a push goes live).

If you self-host with the tunnel, add `COMPOSE_PROFILES=tunnel` to `.env` so the
rebuild keeps the tunnel running.

**Windows (Task Scheduler), every 5 minutes:**

```powershell
schtasks /Create /SC MINUTE /MO 5 /TN "Sagra Auto Deploy" `
  /TR "powershell -NoProfile -ExecutionPolicy Bypass -File C:\path\to\sagra\scripts\deploy.ps1" /F
```

**Linux (cron), every 5 minutes:**

```bash
*/5 * * * * /path/to/sagra/scripts/deploy.sh >> /var/log/sagra-deploy.log 2>&1
```

Notes:
- The machine needs read access to the repo (a private repo needs a stored
  credential — Git Credential Manager on Windows remembers it after the first
  `git clone`/login, or use an SSH deploy key).
- Keep the checkout clean; the script uses `git pull --ff-only`, so only `.env`
  (git-ignored) should differ locally.
- A rebuild spikes CPU for a couple of minutes while assets/deps compile —
  harmless on a PC, slow on a Raspberry Pi.

## Notes

- **PHP version**: the image runs **PHP 8.4** (`dunglas/frankenphp:1-php8.4`),
  the same as CI and local development, and `composer.lock` is resolved for
  it (`config.platform.php` in `composer.json`). Composer installs the
  dependencies on the image's own PHP and checks them there, so a lock that
  needs a newer PHP fails the build instead of the running app. To move to
  another PHP version, change the Dockerfile, `composer.json` and the CI
  workflows together (decision D22). Up to December 2026 the image ran PHP 8.3.
- **Logs**: `docker compose logs -f app` (and `worker`, `scheduler`).
  Laravel logs to stderr, so they show up there.
- **Backups**: the local Postgres lives in the `pgdata` volume — schedule a
  `pg_dump` to off-box storage, or let Neon handle backups.
- **Scaling**: everything is DB-backed and stateless, so the web/worker
  containers can be replicated behind a load balancer when the time comes.
