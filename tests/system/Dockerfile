# syntax=docker/dockerfile:1
FROM php:8.2-cli-bookworm@sha256:ce09ca1d4b532edf9b0347b44a1968a80d9175addb581c450ba0c9a43fa0c5ea

ARG COMPOSER_SHA256=6f1b891e1d4927d62740276c540fb490e47689e19e102c49e8da849794882f8c
ARG PCOV_SHA256=23255c8c9335a9636ccb743f5302436a97a582a0bbde9869485be911bbc15da8
ARG XDEBUG_SHA256=a942e420186e9156ee1b09b6ced0362474f405a060f2ca8d2575035ac83f578b

RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        ca-certificates \
        curl \
        git \
        unzip \
        sqlite3 \
        libsqlite3-dev \
        libzip-dev \
        libonig-dev \
        libcurl4-openssl-dev \
        pkg-config \
        $PHPIZE_DEPS \
        chromium \
        chromium-driver; \
    docker-php-ext-install mbstring pdo_sqlite zip; \
    ln -sf /usr/bin/chromium /usr/bin/google-chrome; \
    rm -rf /var/lib/apt/lists/*

RUN set -eux; \
    curl -fsSL -o /tmp/composer.phar "https://getcomposer.org/download/2.11.1/composer.phar"; \
    echo "${COMPOSER_SHA256}  /tmp/composer.phar" | sha256sum -c -; \
    mv /tmp/composer.phar /usr/local/bin/composer; \
    chmod +x /usr/local/bin/composer

RUN set -eux; \
    curl -fsSL -o /tmp/pcov-1.0.12.tgz "https://pecl.php.net/get/pcov-1.0.12.tgz"; \
    echo "${PCOV_SHA256}  /tmp/pcov-1.0.12.tgz" | sha256sum -c -; \
    pecl install /tmp/pcov-1.0.12.tgz; \
    docker-php-ext-enable pcov; \
    rm /tmp/pcov-1.0.12.tgz; \
    curl -fsSL -o /tmp/xdebug-3.4.3.tgz "https://pecl.php.net/get/xdebug-3.4.3.tgz"; \
    echo "${XDEBUG_SHA256}  /tmp/xdebug-3.4.3.tgz" | sha256sum -c -; \
    pecl install /tmp/xdebug-3.4.3.tgz; \
    docker-php-ext-enable xdebug; \
    rm /tmp/xdebug-3.4.3.tgz

RUN set -eux; \
    { \
        echo 'memory_limit=-1'; \
        echo 'date.timezone=UTC'; \
        echo 'error_reporting=E_ALL'; \
        echo 'pcov.enabled=1'; \
        echo 'xdebug.mode=coverage'; \
    } > /usr/local/etc/php/conf.d/codeception-system.ini

WORKDIR /src
