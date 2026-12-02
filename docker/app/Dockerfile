# Dev container for the Skynet Laravel app (PHP 8.5 + Node 22), for machines
# without a local PHP toolchain. The repo is bind-mounted; vendor/ and
# node_modules/ live in named volumes so they never clash with host installs.
FROM node:22-bookworm-slim AS node

FROM php:8.5-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip curl libzip-dev libicu-dev \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install pdo_mysql zip intl pcntl bcmath

COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s /usr/local/lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Audio uploads go to POST /chat, and a CPU-offloaded brain turn can run for
# minutes; the PHP defaults (2 MB uploads, 30 s) are too small for both.
RUN { \
      echo 'upload_max_filesize = 25M'; \
      echo 'post_max_size = 30M'; \
      echo 'max_execution_time = 600'; \
      echo 'memory_limit = 512M'; \
    } > /usr/local/etc/php/conf.d/skynet.ini

COPY entrypoint.sh /usr/local/bin/skynet-app
RUN sed -i 's/\r$//' /usr/local/bin/skynet-app && chmod +x /usr/local/bin/skynet-app

ENV COMPOSER_ALLOW_SUPERUSER=1 \
    # Let `php artisan serve` handle concurrent requests (a long chat turn must
    # not block history loads or the lab's health checks).
    PHP_CLI_SERVER_WORKERS=4

WORKDIR /app
EXPOSE 8000
CMD ["skynet-app"]
