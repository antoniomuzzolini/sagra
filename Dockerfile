# syntax=docker/dockerfile:1

# One image for web, queue worker and scheduler (D11: same image for the SaaS
# and for self-hosting). FrankenPHP serves the app with built-in, automatic
# HTTPS — no nginx/php-fpm/supervisor to wire up.

# ── Stage 0: PHP runtime ────────────────────────────────────────────────────
# The one PHP version of the project: keep it in step with composer.json
# (require.php and config.platform.php) and the CI workflows.
FROM dunglas/frankenphp:1-php8.4 AS php

# pdo_pgsql: PostgreSQL · gmp/bcmath: web-push VAPID signing · opcache: speed.
RUN install-php-extensions pdo_pgsql gmp bcmath intl opcache zip

# ── Stage 1: PHP dependencies ───────────────────────────────────────────────
# Installed on the runtime PHP itself, so Composer checks the lock against the
# PHP and extensions the app will actually run on: a mismatch fails the build
# here instead of surfacing in production.
FROM php AS vendor
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1
WORKDIR /app
COPY composer.json composer.lock ./
# config.platform.php steers resolution, not the real platform: check that too.
RUN composer check-platform-reqs --lock --no-dev \
    && composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction
COPY . .
# Keeps Composer's runtime platform check (vendor/composer/platform_check.php).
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
FROM php AS app

WORKDIR /app

COPY docker/php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/Caddyfile /etc/frankenphp/Caddyfile

COPY . .
COPY --from=vendor /app/vendor ./vendor
COPY --from=frontend /app/public/build ./public/build

# Build Laravel's package manifest (no env/DB needed) and let the runtime user
# write caches and logs.
RUN php artisan package:discover --ansi \
    && chown -R www-data:www-data storage bootstrap/cache

COPY docker/entrypoint.sh /usr/local/bin/app-entrypoint
RUN chmod +x /usr/local/bin/app-entrypoint

ENTRYPOINT ["app-entrypoint"]
CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile"]
