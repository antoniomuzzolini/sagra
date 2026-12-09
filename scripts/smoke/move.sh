#!/bin/sh
# Smoke test (roadmap 8.1): moving to a new server as DEPLOY.md says
# ("Moving to a new server"): the last backup of the old one, restored onto
# empty volumes with the same .env, then scripts/deploy.sh. Volunteers have
# no password, so the move must keep them in:
#
#   - the remember cookie a magic link left on their phone still opens their
#     page, with no session cookie;
#   - a push still reaches a subscription made before the move, signed with
#     the VAPID key it was made with (scripts/smoke/push-service.php stands
#     in for the browsers' push services);
#   - the attachments come back with the database.
#
# And the counter-checks: a regenerated APP_KEY logs every volunteer out
# (unless the old one is in APP_PREVIOUS_KEYS), a regenerated VAPID pair is
# refused by the push service.
#
#   scripts/smoke/move.sh                      # SMOKE_IMAGE=… to pick the image
#
# Variables in single quotes expand inside the containers, on purpose.
# shellcheck disable=SC2016
# shellcheck source=scripts/smoke/lib.sh
. "$(dirname "$0")/lib.sh"

setup

# The old server runs a commit's image, pinned by deploy.sh: here a copy of
# the image under test, in a repository of its own, since deploy.sh removes
# the other images of its repository. Its registry listens nowhere, so pulls
# fail at once. The label makes it an image of its own, which cleanup can
# remove without touching SMOKE_IMAGE.
REPO="localhost:1/sagra-move-$$"
SMOKE_OWN_IMAGES=$REPO
SHA=8181818181818181818181818181818181818181
mkdir "$WORK/build"
printf 'FROM %s\nLABEL org.opencontainers.image.revision=%s\n' "$SMOKE_IMAGE" "$SHA" >"$WORK/build/Dockerfile"
quiet docker build --quiet --tag "$REPO:$SHA" "$WORK/build"
set_env SAGRA_IMAGE "$REPO"
set_env SAGRA_TAG "$SHA"

# keys: a VAPID pair, as DEPLOY.md generates it, as two env lines.
keys() {
	compose run --rm --no-deps -T app php artisan webpush:vapid --show | grep -o 'VAPID_[A-Z]*_KEY=[A-Za-z0-9_-]*'
}
use_keys() {
	set_env VAPID_PUBLIC_KEY "$(echo "$1" | sed -n 's/^VAPID_PUBLIC_KEY=//p')"
	set_env VAPID_PRIVATE_KEY "$(echo "$1" | sed -n 's/^VAPID_PRIVATE_KEY=//p')"
}

# browser [curl args] url: the volunteer's phone, curl inside the app
# container with its cookie jar; prints the HTTP status.
browser() {
	compose exec -T app curl -sS -o /dev/null -w '%{http_code}' -b /tmp/cookies -c /tmp/cookies "$@"
}

# remembered: /me with nothing but the remember cookie saved before the move.
remembered() {
	compose exec -T app sh -c 'cat >/tmp/cookies' <"$WORK/remember"
	browser http://127.0.0.1/me
}

# restore_files: the files archive into the new app_storage volume, before
# anything starts (DEPLOY.md, "On a new machine").
restore_files() {
	compose run --rm --no-deps -T --entrypoint cat backup "/backups/$folder/storage.tar.gz" |
		compose run --rm --no-deps -T --entrypoint sh app -ec 'tar -xzf - -C /app/storage/app; chown -R www-data:www-data /app/storage/app'
}

sql() {
	compose exec -T db sh -c 'psql -At -q -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"'
}

# notify: a test notification to the volunteer, through the queue and the
# worker, as the app sends every push.
notify() {
	compose exec -T app php -r '
		require "vendor/autoload.php";
		$app = require "bootstrap/app.php";
		$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
		App\Models\Person::where("phone", "3330000001")->firstOrFail()->notify(new App\Notifications\TestNotification);
	'
}

# push_service_answers: the worker reaches the push service by its name.
push_service_answers() {
	i=0
	until compose exec -T worker curl -fs -o /dev/null "http://$PUSH:8000/"; do
		i=$((i + 1))
		[ "$i" -le 15 ] || return 1
		sleep 1
	done
}

# pushes: the push service's verdicts so far, one per line.
pushes() {
	docker logs "$PUSH" 2>&1 | grep '^push: ' || true
}

# wait_for_pushes n: until the push service has answered n pushes.
wait_for_pushes() {
	i=0
	until [ "$(pushes | wc -l)" -ge "$1" ]; do
		i=$((i + 1))
		[ "$i" -le 30 ] || return 1
		sleep 2
	done
}

echo "--- the old server"
old_keys=$(keys)
use_keys "$old_keys"
old_app_key=$(sed -n 's/^APP_KEY=//p' "$WORK/env")
check "deploy.sh on the old server exits 0" quiet deploy "$SHA"

# A volunteer with a magic link (phone only, no password), an event whose
# service is a month away, and an attachment with its file.
sql <<'SQL'
insert into tenants (name, slug, created_at, updated_at) values ('Smoke', 'smoke', now(), now());
insert into people (tenant_id, name, phone, created_at, updated_at) select id, 'Volontaria', '3330000001', now(), now() from tenants;
insert into magic_links (tenant_id, person_id, token_hash, expires_at, created_at, updated_at)
    select tenant_id, id, encode(sha256('smoke-magic-link'::bytea), 'hex'), now() + interval '7 days', now(), now() from people;
insert into events (tenant_id, name, created_at, updated_at) select id, 'Sagra', now(), now() from tenants;
insert into phases (tenant_id, event_id, type, starts_on, ends_on, created_at, updated_at)
    select tenant_id, id, 'service', current_date + 30, current_date + 32, now(), now() from events;
insert into supplies (tenant_id, event_id, type, description, created_at, updated_at)
    select tenant_id, id, 'purchase', 'Gas', now(), now() from events;
insert into supply_attachments (tenant_id, supply_id, path, name, size, created_at, updated_at)
    select tenant_id, id, 'supplies/smoke/fattura.txt', 'fattura.txt', 7, now(), now() from supplies;
SQL
canary="fattura-$$"
compose exec -T app sh -c "mkdir -p storage/app/private/supplies/smoke && echo $canary > storage/app/private/supplies/smoke/fattura.txt"

check "the magic link signs the volunteer in" test "$(browser http://127.0.0.1/v/smoke-magic-link)" = 302
check "her page opens" test "$(browser http://127.0.0.1/me)" = 200

# Push subscription, as the browser posts it: a P-256 key and a secret of
# its own, an endpoint at the push service.
PUSH="$PROJECT-push"
browser_keys=$(compose exec -T app php -r '
	$key = openssl_pkey_new(["curve_name" => "prime256v1", "private_key_type" => OPENSSL_KEYTYPE_EC]);
	$ec = openssl_pkey_get_details($key)["ec"];
	$b64 = fn ($bytes) => rtrim(strtr(base64_encode($bytes), "+/", "-_"), "=");
	echo $b64("\x04".str_pad($ec["x"], 32, "\0", STR_PAD_LEFT).str_pad($ec["y"], 32, "\0", STR_PAD_LEFT)), " ", $b64(random_bytes(16));
')
xsrf=$(compose exec -T app php -r '
	foreach (file("/tmp/cookies") as $line) {
		$field = explode("\t", trim($line));
		if (($field[5] ?? "") === "XSRF-TOKEN") echo urldecode($field[6]);
	}
')
check "she subscribes to push notifications" test "$(browser -H "X-XSRF-TOKEN: $xsrf" \
	--data-urlencode "endpoint=http://$PUSH:8000/push/smoke" \
	--data-urlencode "keys[p256dh]=${browser_keys% *}" \
	--data-urlencode "keys[auth]=${browser_keys#* }" \
	http://127.0.0.1/me/push-subscriptions)" = 302
check "her subscription is saved" test "$(echo 'select count(*) from push_subscriptions' | sql)" = 1

# The phone keeps the cookies; the session cookie is dropped, as a session
# that expired: only the remember cookie can let her in after the move.
compose exec -T app cat /tmp/cookies | grep 'remember_web_' >"$WORK/remember" || true
check "the magic link left a remember cookie" test -s "$WORK/remember"

# DEPLOY.md, "Moving to a new server": stop what writes, last backup.
quiet compose stop app worker scheduler
check "the backup service is healthy" wait_for_health backup healthy
check "the last backup on the old server" quiet compose exec -T backup sh /opt/backup/backup.sh
folder=$(compose exec -T backup sh -c 'cd /backups && ls -1d sagra-*' | tail -1)

echo "--- the new server: empty volumes, the same .env and the backup folder"
quiet compose down -v
check "the database comes up" quiet compose up -d --no-build --wait db
check "the database restores" quiet compose run --rm --no-deps -T --entrypoint sh backup -ec "
	cd /backups/$folder
	sha256sum -c SHA256SUMS
	pg_restore --exit-on-error --no-owner --dbname=\"\$PGDATABASE\" db.dump
"
check "the uploaded files restore" quiet restore_files
check "attachments:orphans finds every file" quiet compose run --rm -T app php artisan attachments:orphans
check "deploy.sh on the new server exits 0" quiet deploy "$SHA"
restored=$(compose exec -T app cat storage/app/private/supplies/smoke/fattura.txt 2>/dev/null || true)
check "the attachment came back" test "$restored" = "$canary"

echo "--- the volunteers are still in"
check "the remember cookie from before the move opens her page" test "$(remembered)" = 200

compose run -d --no-deps --name "$PUSH" -e EXPECTED_VAPID_KEY="$(echo "$old_keys" | sed -n 's/^VAPID_PUBLIC_KEY=//p')" \
	-v "$ROOT/scripts/smoke/push-service.php:/push-service.php:ro" --entrypoint php app -S 0.0.0.0:8000 /push-service.php >/dev/null
check "the push service answers on the stack's network" push_service_answers
notify
check "a push is sent" wait_for_pushes 1
verdict=$(pushes | tail -1)
check "the push service accepts it, same VAPID key as the subscription (${verdict:-no answer})" test "$verdict" = "push: accepted"

echo "--- what regenerating the keys would do"
set_env APP_KEY "base64:$(head -c 32 /dev/urandom | base64)"
quiet compose up -d --no-build --wait app
check "a new APP_KEY: the remember cookie no longer opens her page" test "$(remembered)" = 302
set_env APP_PREVIOUS_KEYS "$old_app_key"
quiet compose up -d --no-build --wait app
check "the old key in APP_PREVIOUS_KEYS: it opens again" test "$(remembered)" = 200

use_keys "$(keys)"
quiet compose up -d --no-build --wait app worker
notify
check "a push is sent with the new VAPID pair" wait_for_pushes 2
verdict=$(pushes | tail -1)
check "the push service refuses it (${verdict:-no answer})" sh -c 'echo "$1" | grep -q "^push: rejected (signed with another VAPID key"' sh "$verdict"
