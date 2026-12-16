# Deploy (VPS + Docker)

The cheapest production shape: one small VPS (e.g. Hetzner CX22, ~€5/mese)
running the web app, a queue worker and the scheduler from a single image,
plus PostgreSQL — all via `docker compose`. Sessions, cache and the queue live
in Postgres, so there is no Redis to run, and FrankenPHP provides automatic
HTTPS, so there is no separate reverse proxy.

Nothing is built on the server. The image is `ghcr.io/antoniomuzzolini/sagra`,
built and published by CI only for commits whose lint, tests and image smoke
passed (see [Which image](#which-image-sagra_tag)). Self-hosting uses the same
image.

## Prerequisites

- A VPS with Docker + the Compose plugin.
- Ports 80 and 443 open.
- (For HTTPS) a domain with an `A` record pointing at the VPS IP.

## First deploy

```bash
git clone <repo> sagra && cd sagra
cp .env.docker.example .env
```

The checkout brings the Compose file and the backup scripts; the app itself
comes as an image. Fill in `.env`, starting with `SAGRA_TAG`, the image to run
(see [Which image](#which-image-sagra_tag)). Then generate the two secrets it
needs (the first command downloads the image):

```bash
# App key
docker compose run --rm app php artisan key:generate --show   # paste into APP_KEY

# Web push (VAPID) keys — copy both into VAPID_PUBLIC_KEY / VAPID_PRIVATE_KEY
docker compose run --rm app php artisan webpush:vapid --show
```

Generate them only here, once: moving to another server keeps both (see
[Moving to a new server](#moving-to-a-new-server)).

Set `APP_DOMAIN` to your domain (Caddy then provisions HTTPS automatically).
Set `BACKUP_DIR` to a disk other than the server's and create the
`.fieste-backups` file in it (see [Backups](#backups)). Then deploy (see
[Deploying](#deploying-scriptsdeploysh)):

```bash
scripts/deploy.sh main    # or the sha of a commit
```

It migrates the empty database, starts everything, waits until `/up` answers,
and pins `SAGRA_TAG` in `.env` to the commit it deployed. Check it came up:

```bash
docker compose ps
curl -fsS https://your-domain.example/up   # health endpoint
```

Then open `/register` and create your association: you become its organizer.
Sign-up closes as soon as one association exists, because anyone able to
create an association could reach the accounts of the others. To let in
another one, send it an invite (see
[Inviting an association](#inviting-an-association)). Set
`REGISTRATION_ENABLED=true` only if you really want to let other associations
sign up on their own.

## Which image (`SAGRA_TAG`)

CI publishes `ghcr.io/antoniomuzzolini/sagra:<sha>`, `<sha>` being the
commit's full hash, only once lint, tests and the image smoke have passed on
that commit; it pushes the very image the smoke tested. A commit without an
image did not pass, or its CI has not finished yet. `SAGRA_TAG` in `.env`
picks the image for `app`, `worker` and `scheduler`:

- **a commit's sha**, for production: the image never changes until you
  change the tag. The commits list on GitHub shows which ones passed (the
  green check), and the package page lists the published tags;
- **`main`**, the latest commit on `main` that passed: `scripts/deploy.sh
  main` deploys it and writes its sha in `SAGRA_TAG`, so what runs never
  moves by itself.

The image is public, so pulling it needs no login, and it is built for
amd64 (x86-64) only. Docker Compose refuses to start without `SAGRA_TAG`, so
the image is never left to chance.

**Running an image you built yourself** (to try a change to the `Dockerfile`,
say): build it, point `.env` at it with `SAGRA_IMAGE`, and deploy its tag:

```bash
docker build --label org.opencontainers.image.revision="$(git rev-parse HEAD)" -t sagra:dev .
# in .env: SAGRA_IMAGE=sagra
scripts/deploy.sh dev
```

The label, which CI sets too, names the commit: `deploy.sh` pins it as it
does for `main`, and can go back to the build before. Without it, `dev` is
pinned as it is, and once you rebuild it there is no build to go back to.

## Using Neon (managed Postgres) instead of the local DB

1. Remove (or stop) the `db` service in `docker-compose.yml`.
2. In `.env`, point the database at Neon — either `DB_URL` with the Neon
   connection string (`…?sslmode=require`), or `DB_HOST` / `DB_USERNAME` /
   `DB_PASSWORD` with the Neon values. Keep `DB_CONNECTION=pgsql`.
3. The `backup` service reads `DB_HOST`, `DB_PORT`, `DB_DATABASE`,
   `DB_USERNAME` and `DB_PASSWORD` (not `DB_URL`), and needs a few changes:
   remove its `depends_on: db`, add `PGSSLMODE: require` to its
   `environment`, and use the `postgres:N-alpine` image of Neon's major
   version (`pg_dump` refuses a newer server). Neon backs up the database too;
   the service still matters for the uploaded files.

## Self-hosting at home (Cloudflare Tunnel)

Runs on any always-on machine — a mini-PC, or a Windows 11 PC with Docker
Desktop (WSL2). The published image is for amd64 (x86-64) only: on a
Raspberry Pi or another ARM machine, build the image there (see
[Which image](#which-image-sagra_tag)). Home connections rarely have a public IP (CGNAT),
so instead of port-forwarding, a **Cloudflare Tunnel** gives a public HTTPS URL
with nothing opened on the router.

1. In the Cloudflare Zero Trust dashboard, create a **Tunnel** and copy its
   token. Add a **public hostname** (your domain) pointing at `http://app:80`.
2. In `.env`, set `CLOUDFLARE_TUNNEL_TOKEN=<token>`, `TRUSTED_PROXIES=*`,
   `APP_URL=https://your-domain`, and leave `APP_DOMAIN` empty (the app serves
   plain HTTP; the tunnel provides HTTPS).
3. Start everything, tunnel included:

   ```bash
   docker compose --profile tunnel up -d
   ```

   Also add `COMPOSE_PROFILES=tunnel` to `.env`, so that every deploy keeps
   the tunnel running.

Reachability aside, the setup is identical to a VPS. Keep in mind a home box
depends on your power and internet staying up — for the days of the event a
VPS is more dependable (see [Moving to a new server](#moving-to-a-new-server)).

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

## Deploying (`scripts/deploy.sh`)

Every deploy, the first one included, goes through `scripts/deploy.sh`, with
the sha of a commit whose CI passed, or `main` (see
[Which image](#which-image-sagra_tag)):

```bash
git pull                   # the Compose file and the backup scripts
scripts/deploy.sh <sha>
```

In order, it:

1. pulls the image; a sha already on the machine is not downloaded again;
2. checks the **freeze** (below): during an event, it stops here;
3. runs the migrations with it, as a step of their own. If they fail,
   nothing has restarted: the running version keeps running;
4. starts `app`, `worker` and `scheduler` on the new image and waits until
   the app is healthy, i.e. `/up` answers 200. Worker and scheduler start only
   once it is. Then the smoke test: the login page must answer 200 too, which
   `/up` alone doesn't prove (views, built assets, sessions);
5. writes the sha in `SAGRA_TAG` in `.env`, starts the other services, and
   removes the images older than the previous one.

**If the app doesn't turn healthy, or the login page doesn't answer, it goes
back by itself** to the image that ran before, and exits with 1; with 2 if
that one doesn't come back either (then look at `docker compose logs app`).
The migrations stay: every migration must be backward compatible, so that
the previous version runs on the new schema (add first; remove in a later
release).

**The freeze.** No deploy while an association is serving the public, nor
the day before or after: `deploy.sh` refuses, exits with 1 and changes
nothing, as long as any association on this installation has a service
phase (*fruizione*) from yesterday to tomorrow. Preparation and teardown
phases don't count, and the days are Italy's (`APP_TIMEZONE`). To see where
you stand, without deploying:

```bash
docker compose exec app php artisan deploy:allowed
```

**A hotfix that cannot wait** goes past the freeze with `--force`. The
freeze check still runs and prints what it would have said, then the deploy
goes on, with its smoke test and its rollback as usual:

```bash
scripts/deploy.sh --force <sha>
```

Then open the app and try what the hotfix fixes. Keep it to fixes: the
freeze is there because a release that goes wrong during the event costs
the most.

To go back by hand, deploy the previous sha: `scripts/deploy.sh <sha>`. The
previous image stays on the machine for that.

The containers never migrate when they start: a plain `docker compose up -d`
(to apply a change to `.env`, say) starts the version `SAGRA_TAG` names, as
it is.

Run `deploy.sh` by hand, not on a schedule: a release that fails would be
tried again at every run, and the app would go down at each attempt. On
Windows, run it from Git Bash or WSL. Uploaded files survive deploys: they
live in the `app_storage` volume.

## Inviting an association

With sign-up closed, a new association signs up through a single-use link,
bound to the email of its first organizer:

```bash
docker compose exec app php artisan tenants:invite anna@proloco.example
```

It prints the link (`/register?invite=…`) and when it expires, after 14 days
(`--days=7` for another span, up to 90). The link is shown only once, as
only its hash is stored: send it to that person yourself. It opens the
sign-up form with their email already filled in, and works for that email
only. Once the association exists the link no longer opens. A new invite
for the same email replaces the one still pending, so a lost or expired
link is fixed by running the command again. It refuses an email that
already belongs to a person, as the sign-up form would. Invites keep no
personal data longer than they need: a used one drops its email, and
expired ones are deleted the next time the command runs.

## Fieste SaaS: terms, DPA and the privacy notice

Every instance shows its volunteers a privacy notice (`/informativa`,
linked from `/join`, the link recovery, `/me` and the sign-up form). The
association is the controller: the notice names it, and the contact its
organizer sets under *Impostazioni organizzazione*. The text is
`resources/legal/informativa.md`.

On **Fieste SaaS**, where you host associations other than your own, set
in `.env`:

```bash
LEGAL_SAAS=true
```

Every association then accepts the terms (`/termini`) and the data
processing agreement (`/accordo-trattamento`, art. 28 GDPR, with the list
of sub-processors): at sign-up, or, for one that existed before, at the
next request of one of its organizers, who is sent to `/termini/accetta`
until someone accepts. Managers and volunteers carry on meanwhile. The
version, the date and who accepted stay on the association
(`tenants.terms_version`, `terms_accepted_at`, `terms_accepted_by`). When
the terms change in substance, bump `App\Support\Legal::TERMS_VERSION`:
every association accepts again.

**Before setting `LEGAL_SAAS=true`**, fill in every `[da completare: …]` in
`resources/legal/termini.md` and `resources/legal/accordo-trattamento.md`
(who you are, costs, the court, the server and mail providers), have the
texts reviewed, and release them. A self-hosted instance leaves
`LEGAL_SAAS` unset: whoever runs it is the controller, and there are no
terms to accept or to show (`/termini` answers 404).

## Departments: the backfill (once)

From the release that brings them (roadmap step 5.2), every new area gets its
**department**: the association's department of the same name, spaces and
capitals aside, or a new one. The areas made before need the backfill, once,
after that deploy. The app keeps running meanwhile: new areas get their
department from the form, and the old ones join it.

First the dry run. It does all the work in a transaction and rolls it back:
it prints what the real run would do, and writes nothing.

```bash
docker compose exec app php artisan departments:backfill --dry-run
```

It prints one row per department, with the areas that would join it. If it
lists **ambiguous groups**, one name in more departments, an edition has
two areas with the same name (two "Bar"), and the backfill can't tell which
is which across the editions. Rename them in the app, in every edition
listed, so that each name says which one it is ("Bar Nord", "Bar Sud"), and
run the dry run again. Do it before the real run: renaming an area later
keeps its department.

Then the real run, and a dry run to check that it says
`0 areas without a department`:

```bash
docker compose exec app php artisan departments:backfill
docker compose exec app php artisan departments:backfill --dry-run
```

After going back to an older release, the areas it made have no
department: run the backfill again once the newer one is back.

## Account emails: the check before step 6 (once)

The release that brings roadmap step 6 makes an email hold at most one
account (a person with a password) whatever its capitals: its migration
moves the index on account emails to `lower(email)`. Before deploying it,
check with the new image that nothing stands in the way:

```bash
SAGRA_TAG=<sha> docker compose run --rm app php artisan people:credential-conflicts
```

It writes nothing. If it prints `No credential conflicts.` (exit code 0),
deploy. Otherwise it exits with 1 and lists, with association and person:

- **accounts sharing an email** in different capitals: the migration stops
  on them. Leave one account per email: the others get another email, or
  lose their password;
- **one email twice in an association**, in different capitals: keep one
  of the two people;
- **emails stored with capitals or spaces**: their people can't sign in as
  they type them. Every write normalises emails, so none is expected; if
  some show up, they need a corrective migration first (roadmap step 6).

Settle them with the associations involved, then run the check again. If
you deploy anyway, the migration stops on shared accounts, without naming
the emails, and the running version keeps running (see
[Deploying](#deploying-scriptsdeploysh)).

## Uploaded files (the `app_storage` volume)

Attachments (supply invoices and notes) are stored under
`/app/storage/app` in the `app_storage` volume, mounted by `app`, `worker`
and `scheduler`. They survive updates and `up --force-recreate`, and the
image never contains them. `docker compose down -v` deletes the volume:
never run it in production.

To check that every attachment still has its file:

```bash
docker compose exec app php artisan attachments:orphans
```

It lists the attachments whose file is missing and exits with 1 if there
are any.

### Moving existing attachments into the volume (once)

Installs from before the volume keep their attachments inside the `app`
container, and the first deploy with the volume replaces that container. Move
the files over by hand, once:

1. Turn off the auto-deploy, if you still have one (cron or Task
   Scheduler): it must not recreate the container halfway through. Set up `BACKUP_DIR` first (see
   [Backups](#backups)), since the deploy also starts the backup service.
2. Stop uploads, then copy the files out of the running container to a folder
   that does not exist yet (an existing one gets the copy nested inside it),
   outside the checkout (inside it, the files could end up in a commit or
   in an image you build):

   ```bash
   docker compose exec app php artisan down
   docker compose cp app:/app/storage/app/private ../attachments-before-volume
   ```

   Compare the number of files on both sides; they must match:

   ```bash
   docker compose exec app find /app/storage/app/private -type f | wc -l
   find ../attachments-before-volume -type f | wc -l
   ```

   (PowerShell: `(Get-ChildItem -Recurse -File ..\attachments-before-volume).Count`.)
3. Deploy (see [Deploying](#deploying-scriptsdeploysh)). The new `app`
   container starts on the new, empty volume and out of maintenance mode:

   ```bash
   git pull
   scripts/deploy.sh <sha>
   ```

4. Copy the files into the volume and give them back to the web server's
   user:

   ```bash
   docker compose cp ../attachments-before-volume/. app:/app/storage/app/private
   docker compose exec app chown -R www-data:www-data /app/storage/app/private
   ```

5. Check, then prove it sticks: `attachments:orphans` must report every file
   present (rows listed here lost their file before the move), an attachment
   must download from the app, and both must still hold after a recreate:

   ```bash
   docker compose exec app php artisan attachments:orphans
   docker compose up -d --force-recreate app
   docker compose exec app php artisan attachments:orphans
   ```

6. Delete `../attachments-before-volume` once the first backup has run: it
   holds personal data.

## Backups

The `backup` service saves the database and the uploaded files every night at
03:30, Italian time (`BACKUP_CRON`). Each run writes one folder in
`BACKUP_DIR`, named `sagra-YYYYMMDD-HHMMSS`:

- `db.dump`: the whole database (`pg_dump`, custom format);
- `storage.tar.gz`: everything under `/app/storage/app`;
- `SHA256SUMS`: checksums of the two.

The folder is written under a `.partial-` name and renamed only once both
files have been read back, so a `sagra-*` folder is always complete. Folders
older than `BACKUP_KEEP_DAYS` (30) are deleted after each successful run,
never after a failed one. When the service starts and there is no backup from
the last 24 hours, it takes one straight away.

**Where.** `BACKUP_DIR` must be a disk other than the server's: an external
drive, a NAS share, or a folder synced off the machine. The service does not
upload anything by itself; a NAS or a synced folder is how the backups leave
the machine. The folder must contain an empty file named `.fieste-backups`:

```bash
mkdir -p /mnt/usb/sagra-backups
touch /mnt/usb/sagra-backups/.fieste-backups
```

(PowerShell: `New-Item -ItemType File D:\sagra-backups\.fieste-backups`, then
`BACKUP_DIR=D:/sagra-backups`; Docker Desktop must be allowed to use that
drive.) Then set `BACKUP_DIR` in `.env` and run `docker compose up -d backup`.
Without that file every backup fails, on purpose: a drive that is not plugged
in would otherwise leave the backups on the server's own disk without anyone
noticing.

On Linux the backups belong to root and only root can read them (they hold
personal data). For a sync client running as your user, set `BACKUP_UID`
(and `BACKUP_GID` if different) to that user's ids.

**Run one now, check them:**

```bash
docker compose exec backup sh /opt/backup/backup.sh
docker compose ps backup        # healthy / unhealthy
docker compose logs backup      # "backup: OK …" or "backup: FAILED" per run
```

The service turns *unhealthy* after a failed run, and also when its newest
backup is older than `BACKUP_MAX_AGE_HOURS` (26): a run that never happened
shows up too.

**Keep `.env` safe as well, off the server.** The backups don't contain it,
and without the same `APP_KEY` and VAPID keys the restored app can't read
sessions or send push notifications to the browsers already subscribed.

**Personal data.** People who asked to be deleted are anonymized in the
database right away, but remain in the backups until those are rotated, i.e.
for up to `BACKUP_KEEP_DAYS` days. The privacy notice must say so (ADR-010).
The rotation applies to backups only: the attachments themselves stay in the
volume, which is their archive.

## Restore

Pick a folder, `sagra-YYYYMMDD-HHMMSS` below. Each procedure checks the
checksums first: if `sha256sum -c` reports anything but `OK`, stop and pick
another folder. The database commands stop by themselves at the first
error.

**Database**, on the same machine (it replaces the current one):

```bash
docker compose stop app worker scheduler
docker compose exec backup sh -ec '
  cd /backups/sagra-YYYYMMDD-HHMMSS
  sha256sum -c SHA256SUMS
  dropdb --force "$PGDATABASE"
  createdb "$PGDATABASE"
  pg_restore --exit-on-error --no-owner --dbname="$PGDATABASE" db.dump
'
docker compose run --rm app php artisan migrate --force   # a backup older than the release
docker compose up -d
```

**Uploaded files**, through a copy outside the checkout (the backup service
only reads the volume):

```bash
docker compose exec backup sh -c 'cd /backups/sagra-YYYYMMDD-HHMMSS && sha256sum -c SHA256SUMS'
docker compose cp backup:/backups/sagra-YYYYMMDD-HHMMSS/storage.tar.gz ../storage-restore.tar.gz
docker compose cp ../storage-restore.tar.gz app:/tmp/storage.tar.gz
docker compose exec app sh -ec 'tar -xzf /tmp/storage.tar.gz -C /app/storage/app; chown -R www-data:www-data /app/storage/app; rm /tmp/storage.tar.gz'
docker compose exec app php artisan attachments:orphans
```

Delete `../storage-restore.tar.gz` afterwards.

**On a new machine** (e.g. moving to a VPS, see
[Moving to a new server](#moving-to-a-new-server)): bring the checkout, the
same `.env` (same `APP_KEY` and VAPID keys) and the backup folder. Prepare
`BACKUP_DIR` with its `.fieste-backups` file and put the backup folder in it.
Restore the database and the files before anything else starts, with one-off
containers (the backup service would first take a backup of the empty
database, and delete a folder older than `BACKUP_KEEP_DAYS`):

```bash
docker compose up -d --wait db
docker compose run --rm --no-deps --entrypoint sh backup -ec '
  cd /backups/sagra-YYYYMMDD-HHMMSS
  sha256sum -c SHA256SUMS
  pg_restore --exit-on-error --no-owner --dbname="$PGDATABASE" db.dump
'
docker compose run --rm --no-deps -T --entrypoint cat backup /backups/sagra-YYYYMMDD-HHMMSS/storage.tar.gz |
  docker compose run --rm --no-deps -T --entrypoint sh app -ec 'tar -xzf - -C /app/storage/app; chown -R www-data:www-data /app/storage/app'
docker compose run --rm app php artisan attachments:orphans
scripts/deploy.sh "$(sed -n 's/^SAGRA_TAG=//p' .env)"
```

`deploy.sh` runs the commit pinned in `.env`, the one the backup comes
from: it migrates a backup older than the release, then starts everything.
During a service phase it refuses: a restore that can't wait takes
`--force`. `scripts/smoke/move.sh` runs these very commands.

## Moving to a new server

From the home box (Cloudflare Tunnel) to a VPS, or from one VPS to another:
same domain, same `.env`, the last backup. Only the DNS changes.

**Copy `APP_KEY` and the VAPID keys, never regenerate them** (unlike in
[First deploy](#first-deploy)). Volunteers have no password: a magic link
leaves a remember cookie on their phone, sealed with `APP_KEY`, and their
browser subscribed to notifications with the VAPID public key.

- A new `APP_KEY` signs every volunteer out: each of them needs a new link.
- A new VAPID pair kills every subscription: each phone has to turn
  notifications on again.

If `APP_KEY` must change all the same (it leaked), put the old one in
`APP_PREVIOUS_KEYS` (comma-separated if more), and leave it there for a
year, as long as a remember cookie lasts: cookies sealed with it still open.

`scripts/smoke/move.sh` rehearses the move in CI: a volunteer's remember
cookie and push subscription from before the move, a backup, empty volumes,
the restore below. It also checks what a regenerated `APP_KEY` or VAPID pair
would do.

**Before the day**

1. Pick a day well away from the associations' service phases. On the old
   server, `docker compose run --rm app php artisan deploy:allowed` must
   allow it (`deploy.sh` asks the same on the new one).
2. Prepare the VPS as in [Prerequisites](#prerequisites) and
   [First deploy](#first-deploy), up to `.env` and no further: copy the old
   `.env` **as it is**, then change only these lines:
   - `APP_DOMAIN=your-domain`: Caddy gets the HTTPS certificate itself;
   - `TRUSTED_PROXIES=` and `CLOUDFLARE_TUNNEL_TOKEN=` empty, and no
     `COMPOSE_PROFILES=tunnel`: there is no proxy in front any more;
   - `BACKUP_DIR`: the VPS's backup disk, with its `.fieste-backups` file
     (see [Backups](#backups)).

   `APP_URL`, `APP_KEY`, `VAPID_*` and `SAGRA_TAG` stay as they are.
3. Run the image smoke scripts on the VPS, with the image production runs.
   They use their own Compose projects, and remove everything they create:

   ```bash
   docker pull ghcr.io/antoniomuzzolini/sagra:<SAGRA_TAG>
   export SMOKE_IMAGE=ghcr.io/antoniomuzzolini/sagra:<SAGRA_TAG>
   for s in boot storage-persistence backup-restore move deploy-rollback; do
     scripts/smoke/$s.sh || break
   done
   ```

4. Get the two checks of the day ready, on your phone:
   - a volunteer session: add a test volunteer in Volontari, create their
     link, and open it in a browser where you aren't signed in as organizer;
   - notifications: in Impostazioni organizzazione, turn them on and send a
     test one ("Invia notifica di prova"); it must arrive.
5. A day ahead, lower the TTL of the domain's DNS record to 5 minutes, if it
   is longer. A record proxied by Cloudflare already has 5 minutes.

**On the day**

1. On the old server, stop what writes and take the last backup. From here
   on the site is down until the VPS answers:

   ```bash
   docker compose stop app worker scheduler
   docker compose exec backup sh /opt/backup/backup.sh
   ```

2. Copy the newest backup folder (`sagra-YYYYMMDD-HHMMSS`) into the VPS's
   `BACKUP_DIR`, over SSH (`scp -r` or `rsync`; the folder belongs to root
   unless `BACKUP_UID` is set). It holds personal data: never send it
   through a chat or a shared link.
3. On the VPS, restore the database and the files as in
   [On a new machine](#restore), up to `attachments:orphans`. Don't run
   `deploy.sh` yet.
4. Point the domain at the VPS. In Cloudflare, remove the tunnel's public
   hostname, delete its `CNAME` record (`….cfargotunnel.com`) if it is still
   among the DNS records, and add an `A` record with the VPS's IP, set to
   **DNS only** (grey cloud). Caddy then gets its own
   certificate and sees the volunteers' IPs. Proxied (orange cloud),
   Cloudflare would decrypt every request: it would be one more
   sub-processor (annex B of the data processing agreement), and
   `TRUSTED_PROXIES` would have to list its addresses. Check:
   `dig +short your-domain` answers the VPS's IP.
5. Start the commit that ran on the old server:

   ```bash
   scripts/deploy.sh "$(sed -n 's/^SAGRA_TAG=//p' .env)"
   ```

   Caddy asks for the certificate as it starts: ports 80 and 443 must be
   open, and the DNS already pointing at the VPS. Otherwise Let's Encrypt
   fails and Caddy retries after longer and longer pauses: once the DNS is
   right, `docker compose restart app` tries again at once.

**Check**

- `curl -fsS https://your-domain/up` answers, with a valid certificate.
- The volunteer session on your phone opens without a new link.
- "Invia notifica di prova" in Impostazioni organizzazione reaches the phone
  that subscribed before the move.
- `/health?token=…` answers `ok` (see [Monitoring](#monitoring)); the
  external monitor needs no change, the URL is the same.
- `docker compose exec backup sh /opt/backup/backup.sh` logs `backup: OK`.
- `docker compose exec app php artisan fieste:test-alert` mails you. Some
  providers block outgoing mail ports on new servers: ask yours to open the
  one your mailer uses.

If something is wrong and nobody has used the VPS yet, go back: point the
DNS at the tunnel again and run `docker compose up -d` on the old server,
whose data hasn't changed. Once volunteers have used the VPS, go back only
with a backup taken there.

**After**

- Turn the tunnel off: `docker compose --profile tunnel down` on the old
  server, then delete the tunnel in the Cloudflare Zero Trust dashboard
  (its token stops working).
- Keep the old server's data for a week, in case you have to go back. Then
  delete it, as it holds personal data: `docker compose down -v` (the
  `pgdata` and `app_storage` volumes), the backups on its disk, and the
  copies of the old `.env`.
- Write the server's provider and where it is in annex B of
  `resources/legal/accordo-trattamento.md` and in
  `docs/legale/registro-dei-trattamenti.md`. If associations have already
  accepted the agreement (`LEGAL_SAAS=true`), a new provider is a new
  sub-processor: tell them 30 days ahead (section 5 of the agreement).

## Monitoring

Three things tell you something is wrong before a volunteer does: a mail
for every error, a health endpoint for an external monitor, and logs that
don't fill the disk.

**Error alerts.** Set `ALERT_EMAIL` in `.env` to an address only the
maintainer reads, and the mail settings to a real mailer (`MAIL_MAILER=smtp`
and the `MAIL_*` lines). Every error the app logs is then mailed there too,
at most once an hour for the same error (same class, file and line): an
incident that fails every request sends one mail, and the log has every
occurrence. The mail names the route, not the URL, as links carry tokens;
the error message may still hold personal data. Check that alerts arrive:

```bash
docker compose exec app php artisan fieste:test-alert
```

It mails a made-up error at once (no hourly limit), and says why if it
can't.

**Health.** Every minute the scheduler records a heartbeat and queues a job
that records the worker's: the worker's beat proves the scheduler, the queue
and the worker all run. `/health` reports them, for an external monitor.
Generate a token (`openssl rand -hex 32`), set it as `HEALTH_TOKEN` in
`.env`, deploy, and check:

```bash
curl -s "https://your-domain.example/health?token=YOUR_TOKEN"
```

It answers 200 with `"status": "ok"`, or **503** with `"status": "fail"`
and the reason in `problems` when the scheduler or the worker has been
silent for more than 5 minutes. It also reports `oldest_job_age` (seconds
the oldest due job has waited) and `failed_jobs`. Without the token it
answers 404. The token can also go in an `Authorization: Bearer` header,
which keeps it out of access logs, if the monitor supports headers.

Then add a free external monitor (UptimeRobot, Better Stack, or similar)
on that URL, every 5 minutes, alerting you when the answer is not 200: a
stopped worker then reaches you within 10 minutes, and so does a server
that is down altogether. To try it, stop the worker
(`docker compose stop worker`), wait for the alert, then start it again.
A 503 means: `docker compose ps` and `docker compose logs --tail 100
worker scheduler`.

**Logs.** Each container keeps at most 3 log files of 10 MB (the
`logging` section of `docker-compose.yml`): `docker compose logs` reads
them, and the disk doesn't fill up.

## Notes

- **Logs**: `docker compose logs -f app` (and `worker`, `scheduler`).
  Laravel logs to stderr, so they show up there.
- **State**: the database lives in the `pgdata` volume and the uploaded files
  in `app_storage`; both are backed up every night (see [Backups](#backups)).
- **Scaling**: sessions, cache and the queue are in Postgres, but uploaded
  files sit in a local volume: replicating the web/worker containers across
  machines needs shared storage for them first (e.g. S3).
- **Tinker and the associations' records**: a query of an association's
  records (editions, phases, areas and sub-areas, departments, shifts and
  signups, roles, and the modules' suppliers, supplies, tills, products,
  orders and telemetry) sees only one association, and in
  `php artisan tinker` there is none, so it fails with
  `TenantContextException` instead of returning every association's rows.
  People, tenants and their links and tokens are not scoped. For
  maintenance across associations, run it inside a bypass; for one
  association, within it:

  ```php
  app(App\Support\TenantContext::class)->bypass(fn () => App\Models\Event::query()->count());
  app(App\Support\TenantContext::class)->within(3, fn () => App\Models\Event::query()->pluck('name'));
  ```

  The app's own commands (`shifts:send-reminders`, `deploy:allowed`,
  `departments:backfill`, `people:managers-without-email`,
  `people:anonymize-trashed`, `attachments:orphans`) already do.
- **Language**: the framework's messages (validation errors, the password
  reset mail, error pages) come from `lang/it` with `APP_LOCALE=it`, the
  default since roadmap step 13. A `.env` written before then may still say
  `APP_LOCALE=en`: set it to `it`, or remove the line, then
  `scripts/deploy.sh <sha>` (the containers read `.env` when they start).
