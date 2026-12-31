#!/bin/sh
# SPDX-License-Identifier: GPL-2.0-or-later
# Open Pastebin NG - start Apple Container services (F3).
#
# Usage:
#   ./deploy/apple-container/start.sh [--build] [--env FILE] [--image IMAGE]
#
# Creates the private network and volumes, starts MariaDB, builds the app image
# when missing (or when --build is given), starts the app on 127.0.0.1:8080 and
# waits for /healthz.php.
set -eu

script_dir="$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)"
repo_root="$(CDPATH= cd -- "$script_dir/../.." && pwd)"
env_file="$script_dir/opng.env"
image=""
build=0
db_only=0

usage() {
    cat <<'EOT'
Usage: start.sh [--db-only] [--build] [--env FILE] [--image IMAGE]

  --build        Rebuild the application image before starting it
  --db-only      Start MariaDB for account provisioning; do not start the app
  --env FILE     Environment file (default: deploy/apple-container/opng.env)
  --image IMAGE  Application image name (default: opng-app:1.5.1)

The script never deletes volumes or the database.
EOT
}

while [ "$#" -gt 0 ]; do
    case "$1" in
        --db-only)
            db_only=1
            shift
            ;;
        --build)
            build=1
            shift
            ;;
        --env)
            [ "$#" -ge 2 ] || { echo "ERROR: --env needs a file." >&2; exit 2; }
            env_file="$2"
            shift 2
            ;;
        --image)
            [ "$#" -ge 2 ] || { echo "ERROR: --image needs a value." >&2; exit 2; }
            image="$2"
            shift 2
            ;;
        -h|--help)
            usage
            exit 0
            ;;
        *)
            echo "ERROR: unknown argument: $1" >&2
            usage >&2
            exit 2
            ;;
    esac
done

[ -f "$env_file" ] || {
    echo "ERROR: ${env_file} does not exist. Copy opng.env.example and set the secrets." >&2
    exit 1
}

# shellcheck disable=SC1090
set -a
. "$env_file"
set +a
[ -n "$image" ] || image="${OPNG_IMAGE:-opng-app:1.5.1}"

for required in OPNG_DB_NAME OPNG_DB_USER OPNG_DB_PASS OPNG_DB_ROOT_PASSWORD; do
    eval "value=\${$required:-}"
    [ -n "$value" ] || { echo "ERROR: ${required} is empty in ${env_file}." >&2; exit 1; }
done
[ -n "${OPNG_DB_HOST:-}" ] || { echo "ERROR: OPNG_DB_HOST is empty in ${env_file}." >&2; exit 1; }
case "${OPNG_DB_HOST}" in
    opng-db*) ;;
    *) echo "WARNING: OPNG_DB_HOST=${OPNG_DB_HOST}; the app normally reaches MariaDB as opng-db." >&2 ;;
esac

command -v container >/dev/null 2>&1 || {
    echo "ERROR: the Apple 'container' CLI is not installed. See docs/APPLE-CONTAINER.md." >&2
    exit 1
}
container system status >/dev/null 2>&1 || {
    echo "ERROR: Apple Container services are not running. Start them with: container system start" >&2
    exit 1
}

network="${OPNG_NETWORK:-opng-net}"
db_container="${OPNG_DB_CONTAINER:-opng-db}"
app_container="${OPNG_APP_CONTAINER:-opng-app}"
db_volume="${OPNG_DB_VOLUME:-opng-db-data}"
backup_volume="${OPNG_BACKUP_VOLUME:-opng-backups}"
publish="${OPNG_PUBLISH:-127.0.0.1:8080:8080}"

if [ "$build" -eq 1 ] && container inspect "$app_container" >/dev/null 2>&1; then
    echo "ERROR: --build cannot update the existing ${app_container}. Follow the app-only replacement procedure in docs/APPLE-CONTAINER.md." >&2
    exit 1
fi

if ! container network ls -q | grep -Fxq "$network"; then
    echo "Creating network ${network}"
    container network create "$network" >/dev/null
fi
if ! container volume ls -q | grep -Fxq "$db_volume"; then
    echo "Creating volume ${db_volume}"
    container volume create -s 20g "$db_volume" >/dev/null
fi
if ! container volume ls -q | grep -Fxq "$backup_volume"; then
    echo "Creating volume ${backup_volume}"
    container volume create -s 20g "$backup_volume" >/dev/null
fi

db_env="$(mktemp "${TMPDIR:-/tmp}/opng-db-env.XXXXXX")"
app_env="$(mktemp "${TMPDIR:-/tmp}/opng-app-env.XXXXXX")"
migrate_env="$(mktemp "${TMPDIR:-/tmp}/opng-migrate-env.XXXXXX")"
cleanup() {
    rm -f "$db_env" "$app_env" "$migrate_env"
}
trap cleanup EXIT HUP INT TERM

{
    printf 'MARIADB_DATABASE=%s\n' "$OPNG_DB_NAME"
    printf 'MARIADB_ROOT_PASSWORD=%s\n' "$OPNG_DB_ROOT_PASSWORD"
    printf 'TZ=%s\n' "${TZ:-UTC}"
} > "$db_env"
chmod 600 "$db_env"

# Emit canonical assignments only. Never forward installer settings or root
# credentials, even when the host env file also contains shell directives.
# The values come from the sourced file, so quotes work as in any shell file:
# the container engine would pass them on literally.
newline='
'
for name in $(awk -F= '/^(OPNG_[A-Z0-9_]+|TZ)=/ && !/^OPNG_(DB_ROOT_|INSTALL_|AUTO_MIGRATE=)/ && !seen[$1]++ { print $1 }' "$env_file"); do
    eval "value=\${$name-}"
    case "$value" in
        *"$newline"*) echo "ERROR: ${name} has several lines in ${env_file}." >&2; exit 1 ;;
    esac
    printf '%s=%s\n' "$name" "$value"
done > "$app_env"
chmod 600 "$app_env"

if container inspect "$db_container" >/dev/null 2>&1; then
    if ! container exec "$db_container" true >/dev/null 2>&1; then
        echo "Starting existing database container ${db_container}"
        container start "$db_container" >/dev/null
    fi
else
    echo "Starting MariaDB container ${db_container}"
    container run -d --name "$db_container" \
        --network "$network" \
        --env-file "$db_env" \
        --volume "${db_volume}:/var/lib/mysql" \
        --cpus 2 --memory 1G \
        mariadb:11 >/dev/null
fi

attempt=0
until container exec "$db_container" healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1; do
    attempt=$((attempt + 1))
    [ "$attempt" -lt 60 ] || { echo "ERROR: MariaDB is not ready." >&2; exit 1; }
    sleep 1
done
[ "$db_only" -eq 0 ] || exit 0

if [ "$build" -eq 1 ] || ! container image inspect "$image" >/dev/null 2>&1; then
    echo "Building application image ${image}"
    container build -t "$image" -f "$script_dir/Containerfile" "$repo_root"
fi

# The runtime creates named volumes owned by root, while the image runs as
# www-data (ROB-23). Hand the backup volume to www-data before the app starts
# so backup.sh can write and restore.sh can read. The helper overrides the
# image user only for the chown and does not run the entrypoint or any service.
# A volume cannot be mounted twice at once, so call this only while the app
# container is stopped. It also fixes volumes created by 1.3.0.
prepare_backup_volume() {
    if ! container run --rm --user root --entrypoint /bin/sh \
        --volume "${backup_volume}:/backups" \
        "$image" -c 'chown www-data:www-data /backups && chmod 0755 /backups' >/dev/null; then
        echo "ERROR: could not prepare ${backup_volume} for www-data." >&2
        exit 1
    fi
}

if container inspect "$app_container" >/dev/null 2>&1; then
    if ! container exec "$app_container" true >/dev/null 2>&1; then
        echo "Starting existing application container ${app_container}"
        prepare_backup_volume
        container start "$app_container" >/dev/null
    else
        echo "Application container ${app_container} is already running"
    fi
else
    if [ "${OPNG_AUTO_MIGRATE:-0}" = 1 ]; then
        : "${OPNG_INSTALL_DB_USER:?Set the dedicated migration user}"
        : "${OPNG_INSTALL_DB_PASS:?Set the dedicated migration password}"
        if [ "$OPNG_INSTALL_DB_USER" = "$OPNG_DB_USER" ] || [ "$OPNG_INSTALL_DB_USER" = root ]; then
            echo "ERROR: the installer requires a separate, non-root account." >&2
            exit 1
        fi
        host="${OPNG_DB_HOST%:*}"
        port=3306
        case "$OPNG_DB_HOST" in *:*) port="${OPNG_DB_HOST##*:}";; esac
        {
            printf 'OPNG_DB_NAME=%s\n' "$OPNG_DB_NAME"
            printf 'OPNG_INSTALL_DB_HOST=%s\n' "${OPNG_INSTALL_DB_HOST:-$host}"
            printf 'OPNG_INSTALL_DB_PORT=%s\n' "${OPNG_INSTALL_DB_PORT:-$port}"
            printf 'OPNG_INSTALL_DB_USER=%s\n' "$OPNG_INSTALL_DB_USER"
            printf 'OPNG_INSTALL_DB_PASS=%s\n' "$OPNG_INSTALL_DB_PASS"
        } > "$migrate_env"
        container run --rm --network "$network" --read-only --tmpfs /tmp \
            --env-file "$migrate_env" --entrypoint php "$image" src/install.php
    fi
    echo "Starting application container ${app_container}"
    prepare_backup_volume
    container run -d --name "$app_container" \
        --network "$network" \
        --publish "$publish" \
        --env-file "$app_env" \
        --volume "${backup_volume}:/backups" \
        --read-only \
        --tmpfs /tmp \
        --tmpfs /run \
        --tmpfs /var/lib/nginx \
        --tmpfs /var/lib/php/sessions \
        --cpus 2 --memory 1G \
        "$image" >/dev/null
fi

echo "Waiting for the application healthcheck..."
attempt=0
while ! container exec "$app_container" /usr/local/bin/healthcheck.sh >/dev/null 2>&1; do
    attempt=$((attempt + 1))
    if [ "$attempt" -ge 60 ]; then
        echo "ERROR: the application did not become healthy. Inspect:" >&2
        echo "  container logs $app_container" >&2
        echo "  container logs $db_container" >&2
        exit 1
    fi
    sleep 1
done

cat <<EOT
Open Pastebin NG is running.
  URL:      ${OPNG_PUBLIC_URL:-http://127.0.0.1:8080}
  Health:   container exec $app_container /usr/local/bin/healthcheck.sh
  Logs:     container logs -f $app_container
  Backup:   $script_dir/backup.sh
  Stop:     $script_dir/stop.sh

The database lives in volume ${db_volume}; back it up before upgrades.
EOT
