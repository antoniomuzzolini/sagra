# Shared by the smoke scripts; sourced, not run. Each script gets its own
# Compose project (never the one in use), its own env file built from
# .env.docker.example with throwaway secrets, and a cleanup on exit.
#
# The image under test is SMOKE_IMAGE (default sagra:latest): build it first,
# the scripts never build. CI builds it and runs them all (job image-smoke in
# .github/workflows/tests.yml).
set -eu

ROOT=$(cd "$(dirname "$0")/../.." && pwd)
SMOKE_IMAGE=${SMOKE_IMAGE:-sagra:latest}
PROJECT="sagra-smoke-$(basename "$0" .sh)-$$"
WORK=$(mktemp -d "${TMPDIR:-/tmp}/sagra-smoke.XXXXXX")
failures=0

pass() { echo "PASS: $*"; }

fail() {
	echo "FAIL: $*"
	failures=$((failures + 1))
}

# check "description" command [args...]
check() {
	description=$1
	shift
	if "$@"; then pass "$description"; else fail "$description"; fi
}

# Run a command silently; show its output only if it fails.
quiet() {
	"$@" >"$WORK/cmd.log" 2>&1 || {
		cat "$WORK/cmd.log"
		return 1
	}
}

compose() {
	docker compose --project-name "$PROJECT" --project-directory "$ROOT" \
		--env-file "$WORK/env" \
		-f "$ROOT/docker-compose.yml" -f "$ROOT/scripts/smoke/compose.smoke.yml" "$@"
}

cleanup() {
	status=$?
	if [ "$status" -ne 0 ] || [ "$failures" -ne 0 ]; then
		echo "--- last logs ---"
		compose logs --tail 40 app backup 2>/dev/null || true
	fi
	# The backups belong to root: remove them from a container, so a runner
	# that isn't root can clean up too.
	if [ -d "$WORK/backups" ]; then
		compose run --rm --no-deps -T --entrypoint sh backup -c 'rm -rf /backups/* /backups/.[!.]*' >/dev/null 2>&1 || true
	fi
	compose down -v --remove-orphans >/dev/null 2>&1 || true
	rm -rf "$WORK"
	if [ "$status" -eq 0 ] && [ "$failures" -ne 0 ]; then status=1; fi
	if [ "$status" -eq 0 ]; then echo "OK: all checks passed"; else echo "FAILED: $failures check(s)"; fi
	exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT TERM

setup() {
	if ! docker image inspect "$SMOKE_IMAGE" >/dev/null 2>&1; then
		fail "the image $SMOKE_IMAGE exists (build it first)"
		exit 1
	fi

	key=$(head -c 32 /dev/urandom | base64)
	sed -e "s|^APP_KEY=.*|APP_KEY=base64:$key|" \
		-e "s|^APP_DOMAIN=.*|APP_DOMAIN=|" \
		-e "s|^APP_URL=.*|APP_URL=http://localhost|" \
		-e "s|^DB_PASSWORD=.*|DB_PASSWORD=smoke-$$|" \
		-e "s|^BACKUP_DIR=.*|BACKUP_DIR=$WORK/backups|" \
		"$ROOT/.env.docker.example" >"$WORK/env"
	{
		echo "SMOKE_ENV_FILE=$WORK/env"
		echo "SMOKE_IMAGE=$SMOKE_IMAGE"
	} >>"$WORK/env"

	mkdir "$WORK/backups"
	touch "$WORK/backups/.fieste-backups"
}

# Wait until the web app answers /up (migrations done).
wait_for_app() {
	i=0
	until compose exec -T app php -r 'exit(@file_get_contents("http://127.0.0.1/up") === false ? 1 : 0);' >/dev/null 2>&1; do
		i=$((i + 1))
		if [ "$i" -gt 90 ]; then
			fail "the app answers /up"
			exit 1
		fi
		sleep 2
	done
}

health() {
	docker inspect --format '{{.State.Health.Status}}' "$(compose ps -q "$1")"
}

# wait_for_health service status
wait_for_health() {
	i=0
	while [ "$(health "$1")" != "$2" ]; do
		i=$((i + 1))
		[ "$i" -le 60 ] || return 1
		sleep 2
	done
}
