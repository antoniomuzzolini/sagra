#!/bin/sh
# Smoke test (roadmap S.3): the backup service takes a complete backup, fails
# loudly, rotates, and its backup restores: same row counts in every table,
# no pending migration, every attachment with its file.
#
#   scripts/smoke/backup-restore.sh            # SMOKE_IMAGE=… to pick the image
#
# Variables in single quotes expand inside the containers, on purpose.
# shellcheck disable=SC2016
# shellcheck source=scripts/smoke/lib.sh
. "$(dirname "$0")/lib.sh"

# Row count of every table of database $1, one "table count" per line.
counts() {
	compose exec -T db sh -c 'psql -At -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$1"' sh "$1" <<'SQL'
select table_name || ' ' || (xpath('/row/c/text()', query_to_xml(
    format('select count(*) as c from public.%I', table_name), false, true, '')))[1]::text
from information_schema.tables
where table_schema = 'public' and table_type = 'BASE TABLE'
order by table_name;
SQL
}

backup_now() {
	compose exec -T "$@" backup sh /opt/backup/backup.sh >"$WORK/run.log" 2>&1
}

folders() {
	compose exec -T backup sh -c 'cd /backups && ls -1A' | grep "$1" || true
}

setup

quiet compose up -d --no-build db app
wait_for_app
quiet migrate
database=$(sed -n 's/^DB_DATABASE=//p' "$WORK/env")

# A small but complete event, an attachment with its file included.
compose exec -T db sh -c 'psql -q -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"' <<'SQL'
insert into tenants (name, slug, created_at, updated_at) values ('Smoke', 'smoke', now(), now());
insert into people (tenant_id, name, email, created_at, updated_at)
    select t.id, 'Volontario ' || g, 'v' || g || '@example.com', now(), now() from tenants t, generate_series(1, 5) g;
insert into events (tenant_id, name, created_at, updated_at) select id, 'Sagra', now(), now() from tenants;
insert into phases (tenant_id, event_id, type, starts_on, ends_on, created_at, updated_at)
    select tenant_id, id, 'service', current_date, current_date + 2, now(), now() from events;
insert into areas (tenant_id, event_id, name, created_at, updated_at) select tenant_id, id, 'Cucina', now(), now() from events;
insert into shifts (tenant_id, area_id, starts_at, ends_at, needed_people, created_at, updated_at)
    select tenant_id, id, now(), now() + interval '4 hours', 3, now(), now() from areas;
insert into shift_signups (tenant_id, shift_id, person_id, status, created_at, updated_at)
    select s.tenant_id, s.id, p.id, 'available', now(), now() from shifts s join people p on p.tenant_id = s.tenant_id;
insert into supplies (tenant_id, event_id, type, description, created_at, updated_at)
    select tenant_id, id, 'purchase', 'Gas', now(), now() from events;
insert into supply_attachments (tenant_id, supply_id, path, name, size, created_at, updated_at)
    select tenant_id, id, 'supplies/smoke/fattura.txt', 'fattura.txt', 7, now(), now() from supplies;
SQL
canary="fattura-$$"
compose exec -T app sh -c "mkdir -p storage/app/private/supplies/smoke && echo $canary > storage/app/private/supplies/smoke/fattura.txt"

# Nothing writes to the database from here on.
quiet compose stop app
counts "$database" >"$WORK/before"

# The service takes a first backup as it starts, since there is none yet.
quiet compose up -d --no-build backup
check "the service takes a first backup at start and turns healthy" wait_for_health backup healthy
first=$(folders '^sagra-' | head -1)
check "the first backup is one complete folder" test -n "$first"
check "its checksums match" compose exec -T backup sh -c "cd /backups/$first && sha256sum -c -s SHA256SUMS"

# A failing run: wrong password.
if backup_now -e PGPASSWORD=wrong; then fail "a run with a wrong password exits non-zero"; else pass "a run with a wrong password exits non-zero"; fi
check "it logs backup: FAILED" grep -q 'backup: FAILED' "$WORK/run.log"
check "it leaves no folder behind" test "$(folders 'sagra-' | wc -l)" -eq 1
check "the service turns unhealthy" wait_for_health backup unhealthy

# A missing backup disk: no marker file, no backup.
compose exec -T backup rm /backups/.fieste-backups
if backup_now; then fail "a run without .fieste-backups exits non-zero"; else pass "a run without .fieste-backups exits non-zero"; fi
check "it says why" grep -q '.fieste-backups is missing' "$WORK/run.log"
compose exec -T backup touch /backups/.fieste-backups

# Rotation: an expired folder and an expired leftover go, a foreign one stays.
compose exec -T backup sh -c 'mkdir /backups/sagra-20000101-000000 /backups/.partial-sagra-20000101-000000 /backups/keep-me'
sleep 1
check "a good run succeeds" backup_now
check "it logs backup: OK" grep -q 'backup: OK' "$WORK/run.log"
check "the service is healthy again" wait_for_health backup healthy
check "expired folders are rotated away" test -z "$(folders '20000101')"
check "a folder it didn't write is left alone" test -n "$(folders '^keep-me$')"
check "both recent backups are kept" test "$(folders '^sagra-' | wc -l)" -eq 2
latest=$(folders '^sagra-' | tail -1)

# Restore the database into a scratch database and compare.
compose exec -T db sh -c 'createdb -U "$POSTGRES_USER" restore_check'
check "the dump restores" compose exec -T backup pg_restore --exit-on-error --no-owner --dbname=restore_check "/backups/$latest/db.dump"
counts restore_check >"$WORK/after"
check "row counts match in every table ($(wc -l <"$WORK/before") tables)" cmp -s "$WORK/before" "$WORK/after"
check "the counts cover real data" grep -q '^shift_signups 5$' "$WORK/after"

status=$(compose run --rm --no-deps -T -e DB_DATABASE=restore_check -e RUN_MIGRATIONS=false app php artisan migrate:status 2>&1 || true)
check "migrate:status on the restore lists migrations as Ran" sh -c 'echo "$1" | grep -q Ran' sh "$status"
check "migrate:status on the restore has none Pending" sh -c '! echo "$1" | grep -q Pending' sh "$status"

# Restore the files and check the attachment is whole.
restored=$(compose exec -T backup sh -c "mkdir -p /tmp/r && tar -xzf /backups/$latest/storage.tar.gz -C /tmp/r && cat /tmp/r/private/supplies/smoke/fattura.txt" || true)
check "the files archive restores the attachment" test "$restored" = "$canary"
check "attachments:orphans on the restore finds every file" \
	quiet compose run --rm --no-deps -T -e DB_DATABASE=restore_check -e RUN_MIGRATIONS=false app php artisan attachments:orphans
