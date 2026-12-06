#!/bin/sh
# deploy.sh — bring the checkout and the app image up to date, and restart
# what changed. Meant to run on a schedule (cron). See DEPLOY.md → "Automatic
# updates".
#
# Nothing is built here: the image is the one SAGRA_TAG names in .env, which
# CI published only after lint, tests and the image smoke passed. A pinned
# sha never moves; main follows the latest such commit on main.
set -e

cd "$(dirname "$0")/.."

# Compose and backup-script changes come with the checkout.
git pull --ff-only --quiet origin main

# Only the app image: db and backup keep the image they run until you update
# them on purpose.
docker compose pull --quiet app worker scheduler

# Recreates only the containers whose image or configuration changed.
# COMPOSE_PROFILES (e.g. "tunnel") in .env is picked up automatically.
docker compose up -d
docker image prune -f
echo "Done."
