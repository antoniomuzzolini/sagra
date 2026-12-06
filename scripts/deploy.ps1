# deploy.ps1 — bring the checkout and the app image up to date, and restart
# what changed. Meant to run on a schedule (see DEPLOY.md → "Automatic updates").
#
# Nothing is built here: the image is the one SAGRA_TAG names in .env, which
# CI published only after lint, tests and the image smoke passed. A pinned
# sha never moves; main follows the latest such commit on main.
$ErrorActionPreference = 'Stop'

# Repo root (this script lives in scripts/).
Set-Location (Join-Path $PSScriptRoot '..')

# Compose and backup-script changes come with the checkout.
git pull --ff-only --quiet origin main

# Only the app image: db and backup keep the image they run until you update
# them on purpose.
docker compose pull --quiet app worker scheduler

# Recreates only the containers whose image or configuration changed.
# COMPOSE_PROFILES (e.g. "tunnel") in .env is picked up automatically.
docker compose up -d
docker image prune -f
Write-Host "Done."
