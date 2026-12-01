#!/usr/bin/env bash
set -euo pipefail

# Renumber the "docker" user to the host user's PUID/PGID, then drop to it.
# The image is built with 1000:1000; this lets one prebuilt image write
# correctly owned files on hosts where the user isn't 1000.
if [ "$(id -u)" = '0' ]; then
    PUID=${PUID:-1000}
    PGID=${PGID:-1000}

    if [ "$(id -g docker)" != "${PGID}" ]; then
        groupmod -o -g "${PGID}" docker
    fi

    if [ "$(id -u docker)" != "${PUID}" ]; then
        usermod -o -u "${PUID}" docker
    fi

    # /config and /data are where FrankenPHP's Caddy saves its runtime config
    # and state (XDG_CONFIG_HOME and XDG_DATA_HOME in the base image).
    for dir in /app/storage /app/bootstrap/cache /config /data; do
        if [ -d "${dir}" ] && [ "$(stat -c '%u:%g' "${dir}")" != "${PUID}:${PGID}" ]; then
            chown -R docker:docker "${dir}"
        fi
    done

    exec gosu docker "$0" "$@"
fi

APP_COMMAND=${APP_COMMAND:-'/usr/bin/bash'}

log() {
    echo "[$1] $2"
}

# A setting from the container's environment (a unit's Environment=), else
# from /app/.env (the pods-env secret), else DEFAULT.
env_setting() {
    local name="$1" default="$2"
    local value="${!name:-}"

    if [ -z "${value}" ]; then
        value="$(grep -E "^${name}=" /app/.env | tail -n 1 | cut -d= -f2- | tr -d "\"' " || true)"
    fi

    echo "${value:-${default}}"
}

if [ ! -f "/app/.env" ]; then
    log "ERROR" "Missing /app/.env. Pods reads it from the pods-env secret; install.sh creates it."
    exit 1
fi

# PHP's memory limit, which php-production.ini reads from PHP_MEMORY_LIMIT.
PHP_MEMORY_LIMIT="$(env_setting PHP_MEMORY_LIMIT 512M)"

if [[ ! "${PHP_MEMORY_LIMIT}" =~ ^([1-9][0-9]*[KMG]?|-1)$ ]]; then
    log "ERROR" "PHP_MEMORY_LIMIT must be a size such as 512M, or -1 for no limit."
    exit 1
fi

export PHP_MEMORY_LIMIT

if ! grep -q '^APP_KEY=.' /app/.env; then
    log "ERROR" "APP_KEY is missing from /app/.env. Add it to the pods-env secret."
    exit 1
fi

# The storage volume starts as a copy of the image's storage folder, but
# make sure the folders Laravel and Pods write to exist.
mkdir -p /app/storage/app/private/ssh /app/storage/framework/cache/data \
    /app/storage/framework/sessions /app/storage/framework/views /app/storage/logs

# The database lives on the storage volume (DB_DATABASE in .env).
DATABASE="$(grep -E '^DB_DATABASE=' /app/.env | tail -n 1 | cut -d= -f2- | tr -d '"')"

if [ -n "${DATABASE}" ] && [ ! -f "${DATABASE}" ]; then
    log "INFO" "Creating the SQLite database..."
    touch "${DATABASE}"
fi


# Only the web server migrates, before it starts. The scheduler shares this
# image and entrypoint, and starts after it (After=pods.container). This runs
# before "optimize", which uses the database cache, so a new database has its
# tables first.
if [[ "${APP_COMMAND}" == *octane:frankenphp* ]]; then
    log "INFO" "Migrating the database..."
    ${PHP_CLI} migrate --seed --force --no-interaction
    # Prints the setup code while Pods has no owner, so it's in the log.
    ${PHP_CLI} pods:setup --no-interaction

    # Only the web server serves manifest.json and sw.js, so the queue,
    # Reverb and scheduler containers sharing this entrypoint skip it.
    log "INFO" "Creating the PWA manifest..."
    ${PHP_CLI} pwa:generate
fi

if [ "${APP_OPTIMIZE:-true}" = "true" ]; then
    log "INFO" "Optimizing..."
    ${PHP_CLI} optimize
fi

# Every Octane worker holds a booted Pods and serves one request at a time,
# and FrankenPHP's default ("auto") starts two per CPU core. Pods has one
# owner, but a page loads its deferred props in parallel, each waiting on
# SSH, so four keep pages quick and its memory low on hosts with many cores.
# A worker restarts after OCTANE_MAX_REQUESTS, which returns what it grew.
if [[ "${APP_COMMAND}" == *octane:frankenphp* ]]; then
    OCTANE_WORKERS="$(env_setting OCTANE_WORKERS 4)"
    OCTANE_MAX_REQUESTS="$(env_setting OCTANE_MAX_REQUESTS 500)"

    if [[ ! "${OCTANE_WORKERS}" =~ ^([1-9][0-9]*|auto)$ ]] || [[ ! "${OCTANE_MAX_REQUESTS}" =~ ^[1-9][0-9]*$ ]]; then
        log "ERROR" "OCTANE_WORKERS must be a positive number or auto, and OCTANE_MAX_REQUESTS a positive number."
        exit 1
    fi

    APP_COMMAND+=" --workers=${OCTANE_WORKERS} --max-requests=${OCTANE_MAX_REQUESTS}"
fi

log "INFO" "Starting..."
exec ${APP_COMMAND}
