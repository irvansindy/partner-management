# CI only. The controller supplies registry-resolved immutable references.
ARG NODE_IMAGE
ARG COMPOSER_IMAGE
ARG PHP_IMAGE
FROM ${NODE_IMAGE} AS node
FROM ${COMPOSER_IMAGE} AS composer
FROM ${PHP_IMAGE}
RUN apt-get update && apt-get install -y --no-install-recommends \
    git unzip libpng-dev libjpeg62-turbo-dev libfreetype6-dev libwebp-dev \
    libzip-dev libonig-dev libicu-dev libsqlite3-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install pdo_mysql pdo_sqlite mbstring exif pcntl bcmath gd zip intl \
    && rm -rf /var/lib/apt/lists/*
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
WORKDIR /source
COPY composer.json composer.lock package.json package-lock.json ./
RUN sha256sum composer.lock package-lock.json > /tmp/pm-locks.sha256 \
    && composer install --no-autoloader --no-interaction --prefer-dist --no-scripts --no-plugins \
    && npm ci --ignore-scripts --no-audit --no-fund \
    && sha256sum -c /tmp/pm-locks.sha256
COPY . .
RUN composer dump-autoload --no-scripts --no-plugins --optimize \
    && composer --no-plugins --no-scripts check-platform-reqs \
    && node --version && npm --version \
    && sha256sum -c /tmp/pm-locks.sha256 \
    && rm /tmp/pm-locks.sha256
WORKDIR /work/snapshot
