# PHP and Composer for the checks and the package build, run through bin/php and bin/composer.
# Since 8.6 the plain tags are thread-safe builds and mbstring is not built in
# https://hub.docker.com/_/php
FROM php:8.6-nts

# zip is for bundle.php, git and unzip for Composer
# hadolint ignore=DL3008
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends git unzip libonig-dev libzip-dev; \
    docker-php-ext-install -j"$(nproc)" mbstring zip; \
    rm -rf /var/lib/apt/lists/*; \
    echo 'memory_limit = -1' > "$PHP_INI_DIR/conf.d/memory-limit.ini"

# https://hub.docker.com/_/composer
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
