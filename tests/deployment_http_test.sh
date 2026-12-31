#!/bin/sh
# SPDX-License-Identifier: GPL-2.0-or-later
# Opt-in, disposable test of the container image and of every web server profile.
# Uses Apple Container, or Docker when it is not installed. Publishes no port.
set -eu
[ "${OPNG_TEST_ALLOW_DATABASE_FIXTURES:-}" = 1 ] || { echo 'Enable disposable fixtures first.' >&2; exit 2; }
engine=${OPNG_TEST_CONTAINER_ENGINE:-container}
command -v "$engine" >/dev/null 2>&1 || engine=docker
cd "$(dirname "$0")/.."
umask 077
d=$(mktemp -d)
id="opng-http-$(openssl rand -hex 5)"
db="$id-db"
image="$id-image"
app="$id-web"
cleanup() {
    for c in "$app" "$image" "$db"; do
        "$engine" stop "$c" >/dev/null 2>&1 || :
        "$engine" rm "$c" >/dev/null 2>&1 || :
    done
    "$engine" network rm "$id" >/dev/null 2>&1 || :
    for tag in fixture base; do "$engine" image rm "$id:$tag" >/dev/null 2>&1 || :; done
    rm -rf "$d"
}
trap cleanup EXIT
wait_for() {
    n=0
    until "$@" >/dev/null 2>&1; do
        n=$((n + 1)); [ "$n" -lt 90 ] || return 1
        sleep 1
    done
}
healthy() {
    wait_for "$engine" exec "$1" /usr/local/bin/healthcheck.sh || {
        "$engine" logs "$1" >&2
        echo "FAIL: $1 did not become healthy" >&2
        exit 1
    }
}

# OPNG_TEST_IMAGE checks an image that is already built, such as a release.
base=${OPNG_TEST_IMAGE:-}
build=
if [ -z "$base" ]; then
    base="$id:base"
    # From a private copy, like a clone made with umask 077: the image must not
    # depend on the permissions of the checkout (OPS-08).
    mkdir "$d/context"
    cp -R .containerignore .dockerignore LICENSE NOTICE database deploy src tools "$d/context"
    "$engine" build -t "$base" -f "$d/context/deploy/apple-container/Containerfile" "$d/context" > "$d/build.log" 2>&1 &
    build=$!
fi

"$engine" network create "$id" >/dev/null
pw=$(openssl rand -hex 24)
printf 'MARIADB_ROOT_PASSWORD=%s\n' "$(openssl rand -hex 24)" > "$d/db.env"
"$engine" run -d --name "$db" --network "$id" --env-file "$d/db.env" \
    --tmpfs /var/lib/mysql mariadb:11 >/dev/null
wait_for "$engine" exec "$db" healthcheck.sh --connect --innodb_initialized
# The runtime account only gets DML: the image refuses to start otherwise.
{
    printf "CREATE DATABASE opng; USE opng; CREATE USER 'fixture'@'%%' IDENTIFIED BY '%s';\n" "$pw"
    echo "GRANT SELECT, INSERT, UPDATE, DELETE ON opng.* TO 'fixture'@'%';"
    cat database/schema.sql
    echo "DELETE FROM schema_migrations WHERE version = '0012_orphan_threads';"
} | "$engine" exec -i "$db" sh -c 'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" exec mariadb -uroot'
printf 'OPNG_DB_HOST=%s\nOPNG_DB_USER=fixture\nOPNG_DB_NAME=opng\nOPNG_DB_PASS=%s\nOPNG_MFA_KEY=%s\nOPNG_DEV_RESET=1\n' \
    "$db" "$pw" "$(openssl rand -base64 32)" > "$d/web.env"

if [ -n "$build" ]; then
    wait "$build" || { cat "$d/build.log" >&2; exit 1; }
fi

# 1. The unmodified image starts with the documented read-only options.
"$engine" run -d --name "$image" --network "$id" --env-file "$d/web.env" --read-only \
    --tmpfs /tmp --tmpfs /run --tmpfs /var/lib/nginx --tmpfs /var/lib/php/sessions "$base" >/dev/null
healthy "$image"
"$engine" exec "$image" sh -ec '[ "$(id -un)" = www-data ]; ! touch /var/www/opng/src/probe 2>/dev/null
    curl -fsS http://127.0.0.1:8080/ | grep -q "<title"'
"$engine" stop "$image" >/dev/null
echo "PASS: the image starts as www-data with a read-only root filesystem"
"$engine" logs "$image" 2>&1 | grep -q 'WARNING: the database lacks 0012_orphan_threads' || {
    echo 'FAIL: starting without a migration gives no warning' >&2
    exit 1
}
echo "INSERT INTO opng.schema_migrations (version) VALUES ('0012_orphan_threads');" \
    | "$engine" exec -i "$db" sh -c 'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" exec mariadb -uroot'

# 2. A derived image adds Apache and a classic Nginx next to the container one.
mkdir "$d/build"
cat > "$d/build/Containerfile" <<FIXTURE
FROM $base
USER root
RUN apk add --no-cache apache2 apache2-proxy apache2-ssl openssl python3 \\
    && mkdir -p /var/www/opng/src/.well-known/acme-challenge \\
    && echo acme-probe > /var/www/opng/src/.well-known/acme-challenge/probe
COPY *.conf *.py *.sh /opt/opng-test/
RUN chmod -R a+rX /opt/opng-test
USER www-data
FIXTURE
cp deploy/apache/opng.conf "$d/build/apache-site.conf"
cp deploy/nginx/opng.conf "$d/build/nginx-site.conf"
cp tests/deployment_http_test.py tests/deployment_http_fixture.sh "$d/build/"
"$engine" build -t "$id:fixture" -f "$d/build/Containerfile" "$d/build" >/dev/null
"$engine" run -d --name "$app" --network "$id" --env-file "$d/web.env" --tmpfs /run "$id:fixture" >/dev/null
healthy "$app"
if "$engine" logs "$app" 2>&1 | grep 'WARNING: the database lacks'; then
    echo 'FAIL: starting with every migration gives a warning' >&2
    exit 1
fi
"$engine" exec --user root "$app" sh /opt/opng-test/deployment_http_fixture.sh
"$engine" exec "$app" env OPNG_TEST_ALLOW_DATABASE_FIXTURES=1 \
    python3 /opt/opng-test/deployment_http_test.py exercise /tmp/evidence
"$engine" exec "$app" cat /tmp/evidence > "$d/evidence"
"$engine" logs "$app" > "$d/container.log" 2>&1
"$engine" exec --user root "$app" sh -ec 'cat /var/log/apache2/*.log /var/log/nginx/*.log /tmp/classic-error.log /tmp/contract-fpm.log' > "$d/web.log"
python3 tests/deployment_http_test.py check "$d/evidence" "$d/container.log" "$d/web.log"
