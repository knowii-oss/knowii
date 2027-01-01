#!/bin/sh
# Entrypoint of the production image (#1172, ADR 0046). Every service of compose.production.yaml starts here, then runs
# its own command. The caches need the real environment, so they are built at start, not at build.
set -eu

cd /app

if [ -z "${APP_KEY:-}" ]; then
    echo "APP_KEY is empty. Generate one with: docker run --rm --entrypoint php <image> artisan key:generate --show" >&2
    exit 1
fi

# The folders of storage/app can be empty on a new volume
mkdir -p storage/app/public storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs

# The browser build reads its Reverb settings and the app name at build time. The image is built with placeholders
# (see the frontend stage of the Dockerfile): put the values of this environment in their place. They default to the
# server values, like .env.example does. An empty port is the usual one of the scheme
# (live-connection.ts). Values with a double quote or a backslash are not supported.
replace_build_value() {
    placeholder="$1"
    value="$2"
    escaped="$(printf '%s' "$value" | sed -e 's/[\\&|]/\\&/g')"
    for file in public/build/assets/*.js; do
        [ -f "$file" ] || continue
        if grep -q -F "$placeholder" "$file"; then
            sed -i -e "s|$placeholder|$escaped|g" "$file"
        fi
    done
}
replace_build_value __KNOWII_VITE_APP_NAME__ "${VITE_APP_NAME:-${APP_NAME:-Knowii}}"
replace_build_value __KNOWII_VITE_REVERB_APP_KEY__ "${VITE_REVERB_APP_KEY:-${REVERB_APP_KEY:-}}"
replace_build_value __KNOWII_VITE_REVERB_HOST__ "${VITE_REVERB_HOST:-${REVERB_HOST:-}}"
replace_build_value __KNOWII_VITE_REVERB_PORT__ "${VITE_REVERB_PORT:-${REVERB_PORT:-}}"
replace_build_value __KNOWII_VITE_REVERB_SCHEME__ "${VITE_REVERB_SCHEME:-${REVERB_SCHEME:-https}}"

# The web server of this image sends the stored films (docker/production/Caddyfile), whatever .env says
export REPLAYS_SENT_BY=web-server

# public/files -> storage/app/public (the images of the members)
php artisan storage:link --force

php artisan package:discover --ansi
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache

# Only the app service sets MIGRATE_ON_START=true: one process runs the migrations. Its host port is fixed in
# compose.production.yaml, so a second replica of the app service cannot start and race with it. The other services
# wait for the app service to be healthy, which it is after the migrations.
if [ "${MIGRATE_ON_START:-false}" = "true" ]; then
    php artisan migrate --force
    # The plans of the communities (#1910): the file can be another one. It stops the start when communities need a plan that
    # the file does not have. Without plans it does nothing
    php artisan plans:settle
    # After a restore: what people deleted or took out since that backup goes again, before the first page (#1941)
    php artisan removals:apply
fi

exec "$@"
