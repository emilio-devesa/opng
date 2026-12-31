# Compare the supplied web-server profiles

With Apple Container running (or Docker), OpenSSL and Python 3 on PATH, from the
repo root:

```sh
OPNG_TEST_ALLOW_DATABASE_FIXTURES=1 sh tests/deployment_http_test.sh
```

CI runs it with Docker on `linux/amd64` and `linux/arm64`. Set
`OPNG_TEST_CONTAINER_ENGINE=docker` to choose the engine, and `OPNG_TEST_IMAGE`
to check an image that is already built.

The test builds the current image from a copy that only its owner can read, like
a clone made with `umask 077`, and first starts it exactly as documented: as
`www-data`, with a read-only root filesystem, tmpfs mounts and a DML-only
database account. One migration is missing from that database, and the start must
say so. Then it builds a disposable derivative with Apache, generates
a loopback certificate, and provisions a fresh MariaDB database on a private
network. It adapts only the classic templates' socket, certificate paths and
listener ports. No host ports are published. The fixture, ephemeral database,
test images and temporary credentials are removed on exit.

That second container has a writable root filesystem, and `www-data` must still be
unable to change any file of the application. `tools/doctor.php` must accept the
image, its configuration file and its account.

The same requests go through Apache/TLS with and without `.htaccess` files,
classic Nginx/TLS and container Nginx to PHP-FPM. On every profile, each
security header must arrive exactly once, internal and hidden files must be
unreachable, certificate-renewal challenges must be readable and missing pages
must show the localized 404 document. The container must also compress its
static assets.

The test checks API status, JSON, authentication and cache
headers, query filtering, individual detail and unknown routes. For each
profile it exchanges a synthetic password-reset token for a session, completes
the reset, verifies consumption and checks the database audit events. Finally
it stops **only the fixture's** PHP-FPM and matches each failed response's trace
ID to its access log. It scans access, error, FPM and combined container logs
for the reset markers, the bearer token and PHP warnings; no real mail or APM
service is used.

In a deployment with extra proxies, repeat the reset using a disposable
account and inspect *those systems' own logs* (including error and tracing
exports) for the synthetic token. Do not assume a front proxy inherits the
origin server's policy. For classic PHP-FPM pools with access logging enabled,
use the `access.format` from `deploy/apple-container/php-fpm.conf`; avoid
`%q`, `%Q`, request bodies and raw HTTP headers.
