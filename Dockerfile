FROM php:8.4-apache

ENV APACHE_DOCUMENT_ROOT=/var/www/html/public

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
    libfreetype6-dev \
    libgmp-dev \
    libicu-dev \
    libjpeg62-turbo-dev \
    libpng-dev \
    libpq-dev \
    libzip-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" exif gd gmp intl opcache pdo_pgsql zip \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY composer.json composer.lock ./
# Downloads from GitHub can drop mid-transfer, so retry. The cache mount keeps the packages
# already fetched, so a retry (or the next build) only downloads what is still missing.
RUN --mount=type=cache,target=/tmp/composer-cache \
    export COMPOSER_CACHE_DIR=/tmp/composer-cache; \
    for attempt in 1 2 3 4 5; do \
    composer install \
    --no-interaction \
    --no-progress \
    --prefer-dist \
    --optimize-autoloader \
    --no-scripts && exit 0; \
    echo "composer install failed (attempt $attempt of 5)"; \
    sleep 10; \
    done; \
    exit 1

COPY . .
COPY docker/apache-vhost.conf /etc/apache2/sites-available/000-default.conf
COPY docker/entrypoint.sh /usr/local/bin/entrypoint

# The dependencies were installed before the application code was copied in (to keep that layer
# cached), so the optimized class map has to be rebuilt now that app/ and database/ exist.
RUN composer dump-autoload --optimize --no-scripts --no-interaction \
    && chmod +x /usr/local/bin/entrypoint \
    && chown -R www-data:www-data storage bootstrap/cache

# The commit this image was built from. The deployment checks the running container against it,
# so a deployment that is still serving an older build fails instead of passing silently.
ARG APP_RELEASE=dev
ENV APP_RELEASE=$APP_RELEASE

ENTRYPOINT ["entrypoint"]
CMD ["apache2-foreground"]