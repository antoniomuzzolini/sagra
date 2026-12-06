#!/bin/sh
# Smoke test (roadmap 2.2b and 2.3): scripts/deploy.sh deploys by tag, with
# the migrations as a step of their own, and goes back by itself to the image
# that ran before when the new one does not turn healthy or fails the smoke.
# It deploys nothing while an association is in service, unless forced. Five
# images derived from the one under test, each labelled with its own fake
# commit (and E, a tag that doesn't exist):
#
#   A  as it is;
#   B  /up broken;
#   C  an additive migration (a nullable column on sessions);
#   D  C's migration, and /up broken;
#   F  no built assets: /up answers, /login does not.
#
# A first, then B, F and D, which must all come back to A, D leaving its
# migration behind: A must still answer on the new schema, writing a session
# row. Then main, pointing at C: refused while a service phase is on, then
# deployed with --force, and pinned to C's commit.
#
#   scripts/smoke/deploy-rollback.sh           # SMOKE_IMAGE=… to pick the image
#
# Variables in single quotes expand inside the containers, on purpose.
# shellcheck disable=SC2016
# shellcheck source=scripts/smoke/lib.sh
. "$(dirname "$0")/lib.sh"

setup

# A registry nobody listens on: pulls fail at once, and deploy.sh falls back
# to the copies built here, without asking Docker Hub.
REPO="localhost:1/sagra-deploy-$$"
SMOKE_OWN_IMAGES=$REPO
A=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa
B=bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb
C=cccccccccccccccccccccccccccccccccccccccc
D=dddddddddddddddddddddddddddddddddddddddd
F=ffffffffffffffffffffffffffffffffffffffff

mkdir "$WORK/build"
cat >"$WORK/build/smoke_migration.php" <<'PHP'
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sessions', function (Blueprint $table) {
            $table->string('smoke_note')->nullable();
        });
    }
};
PHP

# derive tag [migration] [broken] [noassets]
derive() {
	tag=$1
	shift
	{
		echo "FROM $SMOKE_IMAGE"
		echo "LABEL org.opencontainers.image.revision=$tag"
		for change in "$@"; do
			case $change in
			migration) echo "COPY smoke_migration.php database/migrations/2099_01_01_000000_smoke_additive.php" ;;
			broken) echo "RUN echo '<?php http_response_code(500);' > public/index.php" ;;
			noassets) echo "RUN rm public/build/manifest.json" ;;
			esac
		done
	} >"$WORK/build/Dockerfile"
	quiet docker build --quiet --tag "$REPO:$tag" "$WORK/build"
}

set_env SAGRA_IMAGE "$REPO"
set_env SAGRA_TAG main

pinned() { sed -n 's/^SAGRA_TAG=//p' "$WORK/env" | tail -n 1; }

runs() {
	test "$(docker inspect --format '{{.Image}}' "$(compose ps -q app)")" = "$(docker image inspect --format '{{.Id}}' "$REPO:$1")"
}

# answers path: the HTTP status of path, asked inside the app container.
answers() {
	compose exec -T app curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:8081$1" || true
}

# deploy_fails tag: deploy.sh must exit 1, back on what ran before.
deploy_fails() {
	deploy "$1" >"$WORK/deploy.log" 2>&1 && status=0 || status=$?
	grep '^deploy:' "$WORK/deploy.log" | sed 's/^/    /'
	check "deploy.sh exits 1 (got $status)" test "$status" = 1
	[ "$status" = 1 ] || cat "$WORK/deploy.log"
}

columns() {
	compose exec -T db sh -c 'psql -At -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "select count(*) from information_schema.columns where table_name = '"'sessions'"' and column_name = '"'smoke_note'"'"'
}

echo "--- A, on a fresh install"
check "image A builds" derive "$A"
check "deploy.sh A exits 0" quiet deploy "$A"
check "the migrations ran (migrate:status --pending=1)" quiet compose exec -T app php artisan migrate:status --pending=1
check "the app runs A" runs "$A"
check "SAGRA_TAG is pinned to A" test "$(pinned)" = "$A"
check "/up answers 200" test "$(answers /up)" = 200

# Built after A's deploy, which removes every other image of the repository
# but the one before.
if derive "$B" broken && derive "$C" migration && derive "$D" migration broken && derive "$F" noassets; then
	pass "images B, C, D and F build"
else
	fail "images B, C, D and F build"
	exit 1
fi

echo "--- E, a tag that doesn't exist"
deploy_fails eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee
check "it says it cannot pull it" grep -q "cannot pull" "$WORK/deploy.log"
check "the app still runs A" runs "$A"

echo "--- B, /up broken"
deploy_fails "$B"
check "it says it went back to A" grep -q "back on $A" "$WORK/deploy.log"
check "the app runs A again" runs "$A"
check "SAGRA_TAG still says A" test "$(pinned)" = "$A"
check "/up answers 200" test "$(answers /up)" = 200

echo "--- F, /up answers but /login does not (no built assets)"
deploy_fails "$F"
check "it says /login does not answer" grep -q "/login does not answer 200" "$WORK/deploy.log"
check "it went back to A" grep -q "back on $A" "$WORK/deploy.log"
check "the app runs A again" runs "$A"
check "/login answers 200" test "$(answers /login)" = 200

echo "--- D, an additive migration and /up broken"
deploy_fails "$D"
check "D's migration stays (sessions.smoke_note)" test "$(columns)" = 1
check "the app runs A again, on D's schema" runs "$A"
check "/up answers 200" test "$(answers /up)" = 200
check "/login answers 200, its session written on D's schema" test "$(answers /login)" = 200
sessions=$(compose exec -T db sh -c 'psql -At -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "select count(*) from sessions"')
check "the session row is there ($sessions)" test "$sessions" -ge 1

echo "--- main, pointing at C, while an association is in service"
docker tag "$REPO:$C" "$REPO:main"
compose exec -T db sh -c 'psql -q -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"' <<'SQL'
with t as (
    insert into tenants (name, slug, created_at, updated_at)
    values ('Pro Loco Smoke', 'pro-loco-smoke', now(), now()) returning id
), e as (
    insert into events (tenant_id, name, created_at, updated_at)
    select id, 'Sagra Smoke', now(), now() from t returning id, tenant_id
)
insert into phases (tenant_id, event_id, type, starts_on, ends_on, created_at, updated_at)
select tenant_id, id, 'service', current_date, current_date + 2, now(), now() from e;
SQL
deploy_fails main
check "it says deploys are frozen, naming the event" grep -q "Sagra Smoke" "$WORK/deploy.log"
check "it migrated nothing" sh -c '! grep -q "^deploy: migrating" "$1"' sh "$WORK/deploy.log"
check "the app still runs A" runs "$A"
check "SAGRA_TAG still says A" test "$(pinned)" = "$A"

echo "--- main again, with --force: a hotfix"
deploy --force main >"$WORK/deploy.log" 2>&1 && status=0 || status=$?
grep '^deploy:' "$WORK/deploy.log" | sed 's/^/    /'
check "deploy.sh --force main exits 0 (got $status)" test "$status" = 0
check "it says it went past the freeze" grep -q -- "--force: deploying all the same" "$WORK/deploy.log"
check "SAGRA_TAG is pinned to C's commit, not to main" test "$(pinned)" = "$C"
check "the app runs C" runs "$C"
check "/up answers 200" test "$(answers /up)" = 200
check "the image before it is kept, for a rollback" quiet docker image inspect "$REPO:$A"
check "the other images are gone" sh -c 'for image; do ! docker image inspect "$image" >/dev/null 2>&1 || exit 1; done' sh "$REPO:$B" "$REPO:$D" "$REPO:$F" "$REPO:main"
