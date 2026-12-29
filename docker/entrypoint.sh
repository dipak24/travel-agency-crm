#!/bin/sh
set -eu

if [ ! -f .env ] && [ -f .env.example ]; then
	cp .env.example .env
fi

mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache
chown -R www-data:www-data storage bootstrap/cache

# The queue and scheduler containers share this image and its volumes, and start once the web
# container is healthy, so only the web container prepares the application.
if [ "$1" = "apache2-foreground" ]; then
	# bootstrap/cache survives rebuilds: drop it so a removed package or old config can't linger.
	rm -f bootstrap/cache/*.php
	php artisan package:discover --ansi
	php artisan migrate --force
fi

php artisan storage:link || true
chown -R www-data:www-data storage bootstrap/cache

exec "$@"