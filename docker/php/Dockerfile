# syntax=docker/dockerfile:1

# ============================================================
# Stage 1: Shared PHP runtime
# ============================================================
FROM php:8.2-fpm-alpine AS php-base

RUN apk add --no-cache \
    bash \
    curl \
    libpng-dev \
    libjpeg-turbo-dev \
    libwebp-dev \
    freetype-dev \
    libzip-dev \
    zip \
    unzip \
    git \
    oniguruma-dev \
    icu-dev \
    linux-headers

RUN docker-php-ext-configure gd \
        --with-freetype \
        --with-jpeg \
        --with-webp \
    && docker-php-ext-install -j$(nproc) \
        pdo_mysql \
        mbstring \
        exif \
        pcntl \
        bcmath \
        gd \
        zip \
        intl \
        opcache

COPY --from=composer:2.7 \
    /usr/bin/composer \
    /usr/bin/composer

WORKDIR /var/www/html

EXPOSE 9000

CMD ["php-fpm"]


# ============================================================
# Stage 2: Development runtime
# Source and dependencies are supplied by the host bind mount.
# ============================================================
FROM php-base AS development


# ============================================================
# Stage 3: Laravel application
# ============================================================
FROM php-base AS app

COPY composer.json composer.lock ./

RUN --mount=type=cache,target=/root/.composer/cache \
    composer install \
        --no-dev \
        --no-scripts \
        --no-autoloader \
        --prefer-dist \
        --no-interaction

COPY . .

RUN mkdir -p \
        storage/app/public \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/framework/testing \
        storage/logs \
        bootstrap/cache \
    && composer dump-autoload --no-dev --optimize \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod -R u+rwX,g+rwX,o-rwx storage bootstrap/cache


# ============================================================
# Stage 4: Frontend assets
# ============================================================
FROM node:18-alpine AS assets

WORKDIR /app

COPY package.json package-lock.json ./

RUN --mount=type=cache,target=/root/.npm \
    npm ci

COPY resources/ resources/
COPY webpack.mix.js .

RUN npm run production


# ============================================================
# Stage 5: Laravel application with compiled frontend
# ============================================================
FROM app AS app-bundled

COPY --from=assets /app/public/js ./public/js
COPY --from=assets /app/public/css ./public/css
COPY --from=assets /app/public/assets ./public/assets
COPY --from=assets /app/mix-manifest.json ./public/mix-manifest.json


# ============================================================
# Stage 6: Self-contained Nginx image
# Reserved for future production deployment.
# ============================================================
FROM nginx:1.25-alpine AS web

COPY --from=app-bundled \
    /var/www/html/public \
    /var/www/html/public

COPY docker/nginx/default.conf.template \
    /etc/nginx/templates/default.conf.template

ENV PHP_HOST=partner_php

EXPOSE 80


# ============================================================
# Stage 7: Backward-compatible default PHP image
# Keep this stage LAST during the migration period.
# ============================================================
FROM app AS runtime
