#syntax=docker/dockerfile:1.29-labs

# Versions
# The runtime base (PHP extensions + the MJML extension) is built separately, see
# docker/base/Dockerfile and .github/workflows/build-base-image.yml.
ARG BASE_IMAGE=guystlr/by-night-base
# Mandatory — no default on purpose, so every build states which immutable base it uses.
# The single source of truth is docker/base/VERSION (e.g. php85-v1); pass it explicitly:
#   docker build --build-arg BASE_IMAGE_TAG=$(cat docker/base/VERSION) .
# CI and docker-compose wire this automatically. An unset value fails fast at FROM.
ARG BASE_IMAGE_TAG

FROM ${BASE_IMAGE}:${BASE_IMAGE_TAG} AS php_base
FROM node:26-alpine AS node_upstream

# Node base with pnpm (it switches itself to the version pinned in package.json "packageManager")
FROM node_upstream AS node_base
RUN npm install --global pnpm@12

# Composer install stage
FROM php_base AS php_builder
WORKDIR /app

ENV COMPOSER_ALLOW_SUPERUSER=1
ENV SERVER_NAME=:80

COPY --link composer.json composer.lock symfony.lock ./
RUN --mount=type=cache,target=.cache/composer \
    APP_ENV=prod COMPOSER_CACHE_DIR=.cache/composer composer install --no-interaction --no-dev --no-scripts --prefer-dist

# Install node dependencies
FROM node_base AS node_builder
WORKDIR /app

# Copy vendor directory from php_builder for Symfony UX packages
# @symfony/stimulus-bridge needs to read controllers.json from vendor packages
COPY --from=php_builder --link /app/vendor ./vendor
COPY --link package.json pnpm-lock.yaml pnpm-workspace.yaml ./
COPY --link patches ./patches
RUN --mount=type=cache,target=/pnpm/store \
    pnpm install --frozen-lockfile --ignore-scripts --store-dir /pnpm/store

# Build assets
FROM node_base AS node_assets_builder
WORKDIR /app

ARG APP_VERSION=dev
ENV SENTRY_RELEASE="${APP_VERSION}"

COPY --from=node_builder --link /app/node_modules ./node_modules
COPY --from=node_builder --link /app/vendor ./vendor
COPY --link assets ./assets
COPY --link src ./src
COPY --link templates ./templates
COPY --link package.json pnpm-lock.yaml pnpm-workspace.yaml tsconfig.json vite.config.ts ./

RUN mkdir -p public && \
    pnpm build

FROM php_base

EXPOSE 80
WORKDIR /app

ARG APP_VERSION=dev
ENV APP_VERSION="${APP_VERSION}"
ENV APP_ENV=prod
ENV COMPOSER_ALLOW_SUPERUSER=1
ENV SERVER_NAME=:80
ENV FRANKENPHP_CONFIG="import worker.Caddyfile"

# Composer install before sources
COPY --from=php_builder --link /app/vendor ./vendor
COPY --from=node_assets_builder --link /app/public/build ./public/build

COPY --link --exclude=assets --exclude=docker . .
# ux_icon() reads the SVG files at runtime (and on cache warmup): without them, every icon comes from the Iconify API
COPY --link assets/icons ./assets/icons
# App\Picture\EventCard draws the events' social images on this layer, with these fonts, at runtime
COPY --link assets/og ./assets/og

# Config
COPY --link docker/Caddyfile /etc/frankenphp/Caddyfile
COPY --link docker/worker.Caddyfile /etc/frankenphp/worker.Caddyfile
COPY --link docker/thumbs-proxy.Caddyfile /etc/frankenphp/thumbs-proxy.Caddyfile
COPY --link docker/php.ini $PHP_INI_DIR/conf.d/app.ini
COPY --link docker/preload.php $PHP_INI_DIR/preload.php
COPY --link docker/supervisord-worker.conf /etc/supervisor/conf.d/supervisord-worker.conf
COPY --link docker/entrypoint.sh /usr/local/bin/docker-entrypoint

RUN mkdir -p /run/php var/cache var/sessions var/storage/temp var/datas public/build && \
    APP_ENV=prod composer dump-autoload --optimize --classmap-authoritative --no-dev --no-interaction && \
    APP_ENV=prod bin/console cache:clear --no-warmup && \
    APP_ENV=prod bin/console cache:warmup && \
    APP_ENV=prod bin/console ux:icons:warm-cache && \
    APP_ENV=prod bin/console assets:install && \
    echo "<?php return [];" > .env.local.php && \
    rm -rf /root/.cache


HEALTHCHECK --start-period=60s CMD curl -f http://localhost:2019/metrics || exit 1
ENTRYPOINT ["docker-entrypoint"]
CMD [ "--config", "/etc/frankenphp/Caddyfile", "--adapter", "caddyfile" ]
