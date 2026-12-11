# PHP-FPM image for the ATLANTECH port API: the `app` service of the `server` Compose profile,
# used by CI, the dev server and deployment. Daily development runs PHP through Herd instead.
FROM php:8.4-fpm-bookworm

# Installs PHP extensions together with the system libraries they need.
COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions pdo_mysql redis intl bcmath pcntl zip opcache

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY docker/php/uploads.ini /usr/local/etc/php/conf.d/uploads.ini
# A second FPM pool, on 9001, only for the SSE stream (P3-I4).
COPY docker/php/zz-events-pool.conf /usr/local/etc/php-fpm.d/zz-events-pool.conf

WORKDIR /var/www/html

# Dependencies first, so the layer is reused while composer.json and composer.lock are unchanged.
# Set INSTALL_DEV=false for a deployment image without test tools.
ARG INSTALL_DEV=true
COPY composer.json composer.lock ./
RUN composer install --no-interaction --no-progress --no-scripts --no-autoloader \
        $( [ "$INSTALL_DEV" = "true" ] || echo "--no-dev" )

COPY . .
# Settings come from environment variables (Compose env_file / environment); the empty .env only
# stops Laravel from warning that the file is missing. .dockerignore keeps real .env files out.
RUN composer dump-autoload --optimize \
    && touch .env \
    && chown -R www-data:www-data storage bootstrap/cache

# PHP-FPM listens on 9000 (API) and 9001 (SSE stream); NGINX forwards PHP requests to them.
EXPOSE 9000 9001
