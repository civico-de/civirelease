# The one toolchain every crel command runs in: the host needs only bash and Docker.
FROM php:8.3-cli-bookworm@sha256:ab657f49471efd8ec265ce14ee20a855e19aee3f3ed3c55910528dab9fa3ffd8

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        git rsync zip unzip xz-utils ca-certificates curl diffutils \
        libicu-dev libzip-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev \
    && docker-php-ext-configure gd --with-jpeg --with-freetype \
    && docker-php-ext-install bcmath gd intl zip mysqli \
    && pecl install pcov-1.0.12 \
    && docker-php-ext-enable pcov \
    && printf 'pcov.enabled=0\nmemory_limit=2G\n' > /usr/local/etc/php/conf.d/zz-crel.ini \
    && rm -rf /var/lib/apt/lists/* /tmp/pear

# Pinned phars; re-derive a hash on a bump with: curl -LsS <url> | sha256sum
ARG COMPOSER_VERSION=2.10.3
ARG COMPOSER_SHA256=7a2d379d5b8ffdaa028580ef26494c36d2feef4b178d3dd1473a4dbc5e17c8d6
ARG CV_VERSION=0.3.71
ARG CV_SHA256=06794d7ea5ea7dc901ae9b2a1c14acd79c63979b73a00be9303990688e6f6e46
ARG PHPUNIT_VERSION=9.6.35
ARG PHPUNIT_SHA256=f39d634a5e5bcafd71565b33328ae4fb173703296c12ac94a24550cb8291e964
RUN curl -fsSLo /usr/local/bin/composer "https://getcomposer.org/download/${COMPOSER_VERSION}/composer.phar" \
    && echo "${COMPOSER_SHA256}  /usr/local/bin/composer" | sha256sum -c --strict - \
    && curl -fsSLo /usr/local/bin/cv "https://github.com/civicrm/cv/releases/download/v${CV_VERSION}/cv-${CV_VERSION}.phar" \
    && echo "${CV_SHA256}  /usr/local/bin/cv" | sha256sum -c --strict - \
    && curl -fsSLo /usr/local/bin/phpunit "https://phar.phpunit.de/phpunit-${PHPUNIT_VERSION}.phar" \
    && echo "${PHPUNIT_SHA256}  /usr/local/bin/phpunit" | sha256sum -c --strict - \
    && chmod +x /usr/local/bin/composer /usr/local/bin/cv /usr/local/bin/phpunit \
    && git config --system --add safe.directory '*'

LABEL org.opencontainers.image.source="https://github.com/civico-de/civirelease"
