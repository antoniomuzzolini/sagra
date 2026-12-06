#!/bin/sh
# deploy.sh [--force] <tag> — deploy the app image CI published for <tag>, a
# commit's full sha, or main (pinned to the commit it points to). See
# DEPLOY.md → "Deploying". Run it by hand: a release that fails would be
# tried again at every run of a schedule, with the app down each time.
#
#   1. pull the image; a sha already here is not downloaded again, since a
#      sha names one image for good;
#   2. the freeze: php artisan deploy:allowed, with the new image, refuses
#      while an association has a service phase from yesterday to tomorrow.
#      --force, for a hotfix, goes on all the same;
#   3. migrate with the new image, as a step of its own: if it fails,
#      nothing has restarted;
#   4. start app, worker and scheduler on it, wait until the app is healthy,
#      i.e. /up answers 200 (the image's healthcheck), then the smoke: /login
#      must answer 200 too;
#   5. pin SAGRA_TAG=<sha> in .env, start the other services, and keep only
#      this image and the previous one.
#
# If 4 fails, the image that ran before starts again. The migrations stay:
# they must be backward compatible, so that the previous release runs on the
# new schema (roadmap §4).
#
# Exit status: 0 deployed; 1 not deployed, and what ran before runs again;
# 2 not deployed, and nothing healthy runs.
#
# SAGRA_ENV_FILE (default .env), COMPOSE_FILE and COMPOSE_PROJECT_NAME point
# it at another installation: the smoke test does (scripts/smoke).
set -eu

cd "$(dirname "$0")/.."
env_file=${SAGRA_ENV_FILE:-.env}

say() { echo "deploy: $*"; }

compose() { docker compose --env-file "$env_file" "$@"; }

is_sha() {
	[ "${#1}" -eq 40 ] || return 1
	case $1 in *[!0-9a-f]*) return 1 ;; esac
}

# The image app, worker and scheduler run for tag $1 (x-app-image in
# docker-compose.yml, so that SAGRA_IMAGE is honoured).
image_for() {
	SAGRA_TAG=$1 compose config | sed -n "s/^x-app-image: //p" | tr -d "\"'"
}

# The commit an image or a container was built from (label set by CI).
revision_of() {
	docker inspect --format '{{ index .Config.Labels "org.opencontainers.image.revision" }}' "$1" 2>/dev/null || true
}

start() {
	SAGRA_TAG=$1 compose up -d --wait --wait-timeout 180 app worker scheduler
}

# A page a person opens, through the views, the built assets and the
# sessions in the database: /up only boots the framework. Asked on the
# image's probe listener, plain HTTP on the loopback.
smoke() {
	SAGRA_TAG=$1 compose exec -T app curl -fsS -o /dev/null http://127.0.0.1:8081/login
}

# Writes SAGRA_TAG=$1 in the env file. Copied back with cat, not moved, so
# that .env keeps its owner and mode; mktemp's file is readable by its owner
# only, as .env holds secrets.
pin() {
	if grep -q '^SAGRA_TAG=' "$env_file"; then
		tmp=$(mktemp)
		sed "s/^SAGRA_TAG=.*/SAGRA_TAG=$1/" "$env_file" >"$tmp"
		cat "$tmp" >"$env_file"
		rm -f "$tmp"
	else
		[ -z "$(tail -c 1 "$env_file")" ] || echo >>"$env_file"
		echo "SAGRA_TAG=$1" >>"$env_file"
	fi
}

force=false
if [ "${1:-}" = --force ]; then
	force=true
	shift
fi
if [ $# -ne 1 ]; then
	echo "usage: $0 [--force] <tag>   (a commit's full sha, or main)" >&2
	exit 1
fi
tag=$1
case $tag in '' | *[!A-Za-z0-9_.-]*)
	echo "deploy: not a tag: $tag" >&2
	exit 1
	;;
esac

# What runs now, to go back to: the running app's image, named after the
# commit it was built from, so that even a moving tag (main) can't make it
# another image.
previous=
running=$(compose ps -q app 2>/dev/null || true)
if [ -n "$running" ]; then
	previous=$(revision_of "$running")
	if is_sha "$previous"; then
		docker tag "$(docker inspect --format '{{.Image}}' "$running")" "$(image_for "$previous")"
	else
		previous=$(sed -n 's/^SAGRA_TAG=//p' "$env_file" | tail -n 1)
	fi
fi

image=$(image_for "$tag")
if is_sha "$tag" && docker image inspect "$image" >/dev/null 2>&1; then
	say "$image is already here"
elif ! SAGRA_TAG=$tag compose pull --quiet app; then
	if ! docker image inspect "$image" >/dev/null 2>&1; then
		say "cannot pull $image: nothing changed"
		exit 1
	fi
	say "cannot pull $image: using the copy already here"
fi

if ! is_sha "$tag"; then
	revision=$(revision_of "$image")
	if is_sha "$revision"; then
		say "$tag is $revision"
		tag=$revision
		docker tag "$image" "$(image_for "$tag")"
		image=$(image_for "$tag")
	fi
fi

# Asked with the new image, before anything changes. With --force it still
# answers, so that the output says what the hotfix went past.
if SAGRA_TAG=$tag compose run --rm -T app php artisan deploy:allowed; then
	:
elif [ "$force" = true ]; then
	say "--force: deploying all the same"
else
	say "FAILED: deploy:allowed refused, see above; nothing changed"
	say "a hotfix that cannot wait: $0 --force $1"
	exit 1
fi

say "migrating with $tag"
if ! SAGRA_TAG=$tag compose run --rm -T app php artisan migrate --force; then
	say "FAILED: the migrations did not complete; ${previous:-nothing} still runs"
	exit 1
fi

say "starting $tag"
healthy=false
if ! start "$tag"; then
	say "$tag did not turn healthy"
elif ! smoke "$tag"; then
	say "$tag is up, but /login does not answer 200"
else
	healthy=true
fi

if [ "$healthy" = true ]; then
	pin "$tag"
	SAGRA_TAG=$tag compose up -d
	keep=$(if [ -n "$previous" ]; then image_for "$previous"; fi)
	docker images --format '{{.Repository}}:{{.Tag}}' "${image%:*}" | while read -r old; do
		[ "$old" = "$image" ] || [ "$old" = "$keep" ] || docker image rm "$old" >/dev/null 2>&1 || true
	done
	say "deployed $tag${previous:+ (before: $previous)}"
	exit 0
fi

if [ -z "$previous" ]; then
	say "FAILED: nothing ran before, nothing to go back to"
	exit 2
fi
say "going back to $previous"
if start "$previous"; then
	say "FAILED: $tag not deployed, back on $previous"
	exit 1
fi
say "FAILED: $tag not deployed, and $previous did not come back either"
exit 2
