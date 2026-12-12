#!/bin/sh
# Smoke test (roadmap 0.13): the image boots as in production. From a
# generated env file the stack comes up without migrating (step 2.2b), the
# migrations run as a step of their own, /up answers 200, and the worker and
# the scheduler, started once the app is healthy, never restart. First, the
# runtime (step 2.1): PHP 8.4 and Composer's platform check; and dompdf (4.6).
#
#   scripts/smoke/boot.sh                      # SMOKE_IMAGE=… to pick the image
#
# Variables in single quotes expand inside the containers, on purpose.
# shellcheck disable=SC2016
# shellcheck source=scripts/smoke/lib.sh
. "$(dirname "$0")/lib.sh"

setup
# /health answers only with its token (step 3.1).
set_env HEALTH_TOKEN "smoke-health-$$"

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

# The statement's PDF (step 4.6): dompdf needs ext-dom and ext-mbstring, which
# the vendor stage does not check (--ignore-platform-reqs), and its fonts.
check "dompdf renders a PDF in the image" quiet in_image php -r '
	require "vendor/autoload.php";
	$options = (new Dompdf\Options)->setDefaultFont("DejaVu Sans")->setFontCache(sys_get_temp_dir());
	$pdf = new Dompdf\Dompdf($options);
	$pdf->loadHtml("<p>Rendiconto · € 1.234,50 · àèìòù</p>", "UTF-8");
	$pdf->render();
	exit(str_starts_with($pdf->output(), "%PDF-") ? 0 : 1);
'

# --wait: running, and healthy where there is a healthcheck. The app's is the
# image's own: /up answers 200 on the probe listener (step 2.2b). The backup
# service has its own script, backup-restore.sh.
check "db and app come up healthy (up --wait)" quiet compose up -d --no-build --wait --wait-timeout 300 db app

# docker compose up, with no variable set, runs no migration (step 2.2b).
tables=$(compose exec -T db sh -c 'psql -At -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "select count(*) from information_schema.tables where table_schema = current_schema()"')
check "starting the app ran no migration (tables: $tables)" test "$tables" = "0"

check "the migrations run as a step of their own (run --rm app php artisan migrate)" quiet migrate

# --pending=1, not a bare --pending: only with a value does it exit 1.
check "no pending migration (migrate:status --pending=1)" quiet compose exec -T app php artisan migrate:status --pending=1

status=$(compose exec -T app php -r '@file_get_contents("http://127.0.0.1/up"); echo explode(" ", $http_response_header[0] ?? "- 000")[1];')
check "/up answers 200 (got $status)" test "$status" = "200"

# Worker and scheduler wait for a healthy app, and deploy.sh migrates before
# starting them, so they never meet a missing table: no restart at all, then
# none in the next 30 seconds, long enough for a crash loop.
check "worker and scheduler come up (up --wait)" quiet compose up -d --no-build --wait --wait-timeout 300 worker scheduler

never_restarts() {
	sleep 30
	for service in worker scheduler; do
		state=$(docker inspect --format '{{.State.Status}} {{.RestartCount}}' "$(compose ps -a -q "$service")")
		check "the $service runs and never restarted (got: $state)" test "$state" = "running 0"
		[ "$state" = "running 0" ] || compose logs --tail 40 "$service"
	done
}
never_restarts

# Heartbeats (step 3.1): the scheduler runs fieste:heartbeat every minute
# and queues the worker's beat. Within two minutes both have beaten, and
# /health, with its token, answers 200. Without it, 404.
health_check() {
	compose exec -T app php -r '$context = stream_context_create(["http" => ["ignore_errors" => true]]); $body = @file_get_contents("http://127.0.0.1/health" . ($argv[1] ?? ""), false, $context); echo explode(" ", $http_response_header[0] ?? "- 000")[1], " ", $body;' -- "$@"
}
i=0
until [ "$(health_check '?token=smoke-health-'"$$" | cut -d' ' -f1)" = "200" ] || [ "$i" -ge 60 ]; do
	i=$((i + 1))
	sleep 2
done
response=$(health_check '?token=smoke-health-'"$$")
check "the scheduler and the worker beat: /health answers 200 (got ${response%% *})" test "${response%% *}" = "200"
[ "${response%% *}" = "200" ] || echo "$response"
response=$(health_check)
check "/health without its token answers 404 (got ${response%% *})" test "${response%% *}" = "404"

# Docker log rotation (step 3.1): at most 3 files of 10 MB per container.
for service in app worker scheduler db; do
	rotation=$(docker inspect --format '{{index .HostConfig.LogConfig.Config "max-size"}} x {{index .HostConfig.LogConfig.Config "max-file"}}' "$(compose ps -q "$service")")
	check "the $service logs rotate (got: $rotation)" test "$rotation" = "10m x 3"
done
