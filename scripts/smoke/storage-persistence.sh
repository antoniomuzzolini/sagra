#!/bin/sh
# Smoke test (roadmap S.3): uploaded files survive a recreation of the app
# container, and the image never ships any.
#
#   scripts/smoke/storage-persistence.sh       # SMOKE_IMAGE=… to pick the image
# shellcheck source=scripts/smoke/lib.sh
. "$(dirname "$0")/lib.sh"

setup

files_in_image=$(docker run --rm --entrypoint find "$SMOKE_IMAGE" /app/storage/app -type f)
check "the image ships storage/app without files" test -z "$files_in_image"

quiet compose up -d --no-build db app
wait_for_app

owner=$(compose exec -T app sh -c 'stat -c %U storage/app/private storage/app/public' | sort -u)
check "a new volume has storage/app/private and public, owned by www-data" test "$owner" = "www-data"

canary="canary-$$"
compose exec -T app sh -c "mkdir -p storage/app/private/smoke && echo $canary > storage/app/private/smoke/canary.txt"

before=$(compose ps -q app)
quiet compose up -d --no-build --force-recreate app
wait_for_app
after=$(compose ps -q app)
check "the app container was recreated" test "$before" != "$after"

found=$(compose exec -T app cat storage/app/private/smoke/canary.txt 2>/dev/null || true)
check "a file under storage/app survives up --force-recreate" test "$found" = "$canary"
