# syntax=docker/dockerfile:1

# One image for web, queue worker and scheduler (D11: same image for the SaaS
# and for self-hosting). FrankenPHP serves the app with built-in, automatic
# HTTPS — no nginx/php-fpm/supervisor to wire up.

# ── Stage 1: PHP dependencies ───────────────────────────────────────────────
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
# Platform reqs (ext-gmp, ext-pdo_pgsql…) are satisfied by the runtime image,
# not the composer image, so skip the check here.
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --ignore-platform-reqs
COPY . .
# The autoloader keeps Composer's platform check (vendor/composer/platform_check.php):
# on a runtime older than the PHP that composer.lock needs, the app stops at
# once with a clear message instead of failing later (ADR-011, step 2.1).
RUN composer dump-autoload --no-dev --optimize --no-scripts

# ── Stage 2: frontend assets ────────────────────────────────────────────────
FROM node:22-alpine AS frontend
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY . .
# app.ts imports Ziggy from vendor, so the JS build needs the PHP deps present.
COPY --from=vendor /app/vendor ./vendor
RUN npm run build

# ── Stage 3: runtime ────────────────────────────────────────────────────────
# PHP 8.4, as in CI and as composer.lock needs (D37).
FROM dunglas/frankenphp:1-php8.4 AS app

# pdo_pgsql: PostgreSQL · gmp/bcmath: web-push VAPID signing · opcache: speed.
RUN install-php-extensions pdo_pgsql gmp bcmath intl opcache zip

WORKDIR /app

COPY docker/php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/Caddyfile /etc/frankenphp/Caddyfile

COPY . .
COPY --from=vendor /app/vendor ./vendor
COPY --from=frontend /app/public/build ./public/build

# Build Laravel's package manifest (no env/DB needed) and let the runtime user
# write caches and logs. Uploads are kept out of the image (.dockerignore), so
# recreate the empty folders they go in: a new app_storage volume is seeded
# from them, owner included.
RUN php artisan package:discover --ansi \
    && mkdir -p storage/app/private storage/app/public \
    && chown -R www-data:www-data storage bootstrap/cache

COPY docker/entrypoint.sh /usr/local/bin/app-entrypoint
RUN chmod +x /usr/local/bin/app-entrypoint

# Healthy when /up answers 200 through the web server, on the probe listener
# of docker/Caddyfile. The base image's check only asked Caddy's admin API.
# Worker and scheduler start once the app is healthy, and scripts/deploy.sh
# rolls back a release that never gets there (step 2.2b).
HEALTHCHECK --interval=5s --timeout=3s --start-period=20s --retries=3 \
    CMD curl -fsS -o /dev/null http://127.0.0.1:8081/up || exit 1

ENTRYPOINT ["app-entrypoint"]
CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile"]
