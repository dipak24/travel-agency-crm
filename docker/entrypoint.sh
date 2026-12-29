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
	# bootstrap/cache survives rebuilds: drop all of it (Filament's cached components included) so
	# a removed package, an old route or old config from the previous release can't linger.
	find bootstrap/cache -mindepth 1 ! -name .gitignore -delete
	php artisan package:discover --ansi

	# Every start brings the database up to date: new migrations, then the records the app cannot
	# work without (countries, first Super Admin, permissions and roles, email templates). Both
	# only add what is missing, so existing data is never touched. Wiping the database is a
	# deliberate, separate step: `make fresh` locally, the "fresh" database mode of the deployment.
	php artisan migrate --force
	php artisan db:seed --class=EssentialSeeder --force

	# Cached config/routes/views would hide files copied into a running development container.
	if php artisan env | grep -q '\[production\]'; then
		php artisan optimize
	fi
fi

php artisan storage:link || true
chown -R www-data:www-data storage bootstrap/cache

exec "$@"
