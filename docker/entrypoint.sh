#!/bin/sh
set -e

# Cache config/routes/views at boot, when the environment is available. Safe to
# run for every role (web, worker, scheduler): it just warms bootstrap/cache.
php artisan config:cache
php artisan route:cache
php artisan view:cache

# No migrations at boot: scripts/deploy.sh runs them as a step of their own,
# before the new containers start, so that a release can be rolled back
# (ADR-011, step 2.2b). RUN_MIGRATIONS=true brings back migrating at every
# start, for local trials only.
if [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
	php artisan migrate --force
fi

exec "$@"
