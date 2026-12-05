#!/bin/sh
# Smoke test (roadmap 0.13): the image boots as in production. From a
# generated env file the stack comes up, /up answers 200, every migration
# has run, and the worker and the scheduler stay up once the app is ready.
# First, the runtime (step 2.1): PHP 8.4 and Composer's platform check.
#
#   scripts/smoke/boot.sh                      # SMOKE_IMAGE=… to pick the image
#
# Variables in single quotes expand inside the containers, on purpose.
# shellcheck disable=SC2016
# shellcheck source=scripts/smoke/lib.sh
. "$(dirname "$0")/lib.sh"

setup

# The runtime is PHP 8.4, as in CI, and the autoloader keeps Composer's
# platform check: on a PHP older than composer.lock needs, artisan stops at
# once. The image has no composer, so the autoload itself is the check. The
# entrypoint (cache warm-up) is skipped.
in_image() {
	entrypoint=$1
	shift
	docker run --rm --entrypoint "$entrypoint" "$SMOKE_IMAGE" "$@"
}

php_version=$(in_image php -r 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;' || echo none)
check "the runtime is PHP 8.4, as in CI (got $php_version)" test "$php_version" = "8.4"
check "the autoloader keeps the platform check" in_image test -f vendor/composer/platform_check.php
check "php artisan --version runs past the platform check" quiet in_image php artisan --version

# --wait: every service running, and healthy where it has a healthcheck (the
# web app's comes with the base image). The backup service has its own
# script, backup-restore.sh.
check "the stack comes up (up --wait)" quiet compose up -d --no-build --wait --wait-timeout 300 db app worker scheduler
wait_for_app

status=$(compose exec -T app php -r '@file_get_contents("http://127.0.0.1/up"); echo explode(" ", $http_response_header[0] ?? "- 000")[1];')
check "/up answers 200 (got $status)" test "$status" = "200"

# --pending=1, not a bare --pending: only with a value does it exit 1.
check "no pending migration (migrate:status --pending=1)" quiet compose exec -T app php artisan migrate:status --pending=1

# The worker and the scheduler start with the app, not after it: on a fresh
# database the worker reads queue:restart from a cache table that the app
# hasn't created yet, dies, and Docker restarts it. Until step 2.2b makes them
# wait for a healthy app, what is checked is that they stay up once the app
# is ready: no restart in the next 30 seconds, long enough for a crash loop.
restarts() {
	docker inspect --format '{{.RestartCount}}' "$(compose ps -a -q "$1")"
}

stays_up() {
	state=$(docker inspect --format '{{.State.Status}} {{.RestartCount}}' "$(compose ps -a -q "$1")")
	check "the $1 stays up once the app is ready (restarts before: $2, now: $state)" test "$state" = "running $2"
	[ "$state" = "running $2" ] || compose logs --tail 40 "$1"
	[ "$2" -eq 0 ] || echo "NOTE: the $1 restarted $2 time(s) while the app was migrating (step 2.2b)"
}

worker_restarts=$(restarts worker)
scheduler_restarts=$(restarts scheduler)
sleep 30
stays_up worker "$worker_restarts"
stays_up scheduler "$scheduler_restarts"
