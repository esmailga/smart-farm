# Development image for the Laravel backend (PHP 8.4 CLI).
# Base: serversideup/php ships pdo_pgsql, redis, pcntl, zip and Composer.
FROM serversideup/php:8.4-cli

USER root

# Extra extensions: intl (Filament, Arabic number/date formatting), gd + exif (photos), bcmath.
RUN install-php-extensions intl gd exif bcmath

# Match the host user so files written in the mounted project stay editable.
ARG USER_ID=1000
ARG GROUP_ID=1000
RUN docker-php-serversideup-set-id www-data ${USER_ID}:${GROUP_ID}

USER www-data

WORKDIR /var/www/html
