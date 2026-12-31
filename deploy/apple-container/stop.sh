#!/bin/sh
# SPDX-License-Identifier: GPL-2.0-or-later
# Open Pastebin NG - stop Apple Container services (F3).
#
# Usage:
#   ./deploy/apple-container/stop.sh [--keep-db] [--remove] [--env FILE]
#
# --keep-db  Stop only the application; leave MariaDB running.
# --remove   Delete the stopped containers (volumes are never deleted).
# --env FILE Environment file with the container names (default: opng.env).
set -eu

script_dir="$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)"
env_file="${OPNG_ENV_FILE:-$script_dir/opng.env}"
keep_db=0
remove=0

usage() {
    cat <<'EOT'
Usage: stop.sh [--keep-db] [--remove] [--env FILE]

  --keep-db   Leave the database container running
  --remove    Delete the stopped containers (volumes are preserved)
  --env FILE  Environment file (default: deploy/apple-container/opng.env)
EOT
}

while [ "$#" -gt 0 ]; do
    case "$1" in
        --keep-db)
            keep_db=1
            shift
            ;;
        --remove)
            remove=1
            shift
            ;;
        --env)
            [ "$#" -ge 2 ] || { echo "ERROR: --env needs a file." >&2; exit 2; }
            env_file="$2"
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

# The names must be the ones start.sh used.
if [ -f "$env_file" ]; then
    # shellcheck disable=SC1090
    . "$env_file"
fi
db_container="${OPNG_DB_CONTAINER:-opng-db}"
app_container="${OPNG_APP_CONTAINER:-opng-app}"

command -v container >/dev/null 2>&1 || {
    echo "ERROR: the Apple 'container' CLI is not installed." >&2
    exit 1
}

stop_container() {
    name="$1"
    if ! container inspect "$name" >/dev/null 2>&1; then
        return 0
    fi
    if container exec "$name" true >/dev/null 2>&1; then
        echo "Stopping ${name}"
        container stop "$name" >/dev/null
    fi
    if [ "$remove" -eq 1 ]; then
        echo "Deleting ${name}"
        container delete "$name" >/dev/null
    fi
}

stop_container "$app_container"
if [ "$keep_db" -eq 0 ]; then
    stop_container "$db_container"
fi

if [ "$remove" -eq 1 ]; then
    echo "Containers removed. The volumes ${OPNG_DB_VOLUME:-opng-db-data} and ${OPNG_BACKUP_VOLUME:-opng-backups} are preserved."
else
    echo "Containers stopped. Start them again with start.sh."
fi
