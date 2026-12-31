# Apple Container installation

Open Pastebin NG ships one application image with Nginx, PHP-FPM and
supervisord, plus a separate official MariaDB container. There is no Compose
equivalent: `deploy/apple-container/start.sh` creates the network, volumes and
both containers, and waits for the healthcheck.

## Prerequisites

- Apple silicon Mac (M1/M2/M3/M4).
- macOS 26 or newer for the Apple Container networking commands.
- Apple `container` CLI installed and its services running:

  ```bash
  container system start
  container system status
  ```

- 4 GB of RAM and 10 GB of free disk as a minimum; more for large databases.
- A TLS reverse proxy (Caddy/Nginx) for public use. The default publish is
  `127.0.0.1:8080`, not the LAN or the internet.

## 1. Configure secrets

```bash
cd /path/to/opng
cp deploy/apple-container/opng.env.example deploy/apple-container/opng.env
chmod 600 deploy/apple-container/opng.env
```

Edit `deploy/apple-container/opng.env`:

- Set a unique `OPNG_DB_PASS` and `OPNG_DB_ROOT_PASSWORD` (at least 12 bytes,
  preferably generated with `openssl rand -base64 32`).
- Keep `OPNG_DB_HOST=opng-db`.
- Set `OPNG_MFA_KEY` before the first start. Generate it once with
  `openssl rand -base64 32`; keep it across restarts and back it up separately.
  If MFA is already enrolled, use its original key.
- Set the first administrator values. The entrypoint creates the account only
  when all three are present and no administrator exists.
- Add any other setting that you need, such as mail or external backups:
  [`src/config.example.php`](../src/config.example.php) lists them all.
- Leave `OPNG_FORCE_HTTPS` empty while testing on `http://127.0.0.1:8080`.
  Set it to `1` only when a TLS proxy terminates HTTPS in front of the app;
  otherwise the session cookie is marked `Secure` and login fails.
- Set `OPNG_PUBLIC_URL` to the URL users actually open. It is required for
  password-reset delivery: links are built only from this value, and the request
  Host must match it (or an exact `OPNG_TRUSTED_HOSTS` entry).
- Set a unique `OPNG_INSTALL_DB_PASS` for `OPNG_INSTALL_DB_USER`.
  `OPNG_AUTO_MIGRATE=1` runs the installer in a disposable container when
  creating the app, including replacement for upgrade. Restarting the same
  container never migrates. Set `0` for an externally managed schema.
- Set `OPNG_HASH_KEY` (`openssl rand -base64 32`) so audit and rate-limit
  identifiers use HMAC-SHA-256. The doctor warns while it is missing and
  `--strict` fails.

The file contains secrets. It is excluded from the image context
(`.containerignore`/`.dockerignore`) and must never be committed. Remove
`OPNG_ADMIN_PASSWORD` after the first successful start.

## 2. Build and start

Start the database alone, then provision dedicated accounts. Use the same
`--env FILE` for both calls to `start.sh` if overriding the default.

```bash
./deploy/apple-container/start.sh --db-only
container exec -it opng-db sh -c 'MYSQL_HISTFILE=/dev/null exec mariadb -uroot -p'
```

In MariaDB, substitute the passwords from the private env file and adapt the
names if needed. The defaults below use `opng` as both database and runtime
username. No root or schema-changing grant belongs to the web process.

```sql
CREATE USER 'opng'@'%' IDENTIFIED BY 'replace-runtime-password';
GRANT SELECT, INSERT, UPDATE, DELETE ON opng.* TO 'opng'@'%';
CREATE USER 'opng_migrator'@'%' IDENTIFIED BY 'replace-migration-password';
GRANT SELECT, INSERT, UPDATE, CREATE, ALTER, INDEX, DROP, REFERENCES
  ON opng.* TO 'opng_migrator'@'%';
```

**Existing volumes:** back up first and stop the old app; do not recreate
the database. For the existing dedicated runtime account, retain its password
and replace the `CREATE USER 'opng'` step with
`REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'opng'@'%';`. Apply the runtime
grant above, remove any roles, and provision the migrator if missing.
Do not use an account shared with another application. For a database name
with `_`, escape each underscore as `\_` in the `GRANT` scope. Avoid global
or inherited privileges (including MariaDB PUBLIC grants). Recreate the app
container so that an old image or environment cannot be reused.

```bash
./deploy/apple-container/start.sh --build
```

The script:

1. Creates the private `opng-net` network.
2. Creates the `opng-db-data` and `opng-backups` volumes (20 GB each).
3. Starts `mariadb:11` with the database from the environment file. Port
   3306 is **not** published to the host.
4. Builds `opng-app:1.5.1` from `deploy/apple-container/Containerfile` when it
   is missing or `--build` is given.
5. Runs any requested migration with `--rm`, hands `opng-backups` to
   `www-data`, then starts the app with `--read-only` and tmpfs for `/tmp`,
   `/run`, `/var/lib/nginx` and `/var/lib/php/sessions`, publishing only
   `127.0.0.1:8080`.
6. Waits up to 60 seconds for `/healthz.php`.

Open <http://127.0.0.1:8080>, sign in with the configured administrator, create
a paste and reply to it.

Useful options:

```bash
./deploy/apple-container/start.sh --env /secure/opng.env --image opng-app:upgrade
```

## 3. Verify

```bash
container exec opng-app /usr/local/bin/healthcheck.sh
curl -fsS http://127.0.0.1:8080/healthz.php
container logs opng-app
container logs opng-db
```

The health endpoint returns `200 {"status":"ok"}` when the database, schema
and storage headroom are usable. It returns `503` without leaking credentials
or internals. From 90% of the storage quota the answer adds `"storage":"low"`,
still with `200`. The schema version is only included when the request sends the
optional `OPNG_HEALTHZ_DETAIL_TOKEN` as a bearer token; the container
healthcheck does not need it.

On plain `http://127.0.0.1:8080`, `php tools/doctor.php` intentionally reports
the HTTPS check as a failure because TLS is not terminated yet. Re-run it with
the real HTTPS `OPNG_PUBLIC_URL` once the reverse proxy is in place; the other
checks (database, schema, password, error display, public URL and recovery
mail) must still pass.

## 4. First administrator

The environment file drives provisioning on first boot:

```dotenv
OPNG_ADMIN_USERNAME=admin
OPNG_ADMIN_EMAIL=admin@example.com
OPNG_ADMIN_PASSWORD=replace-with-a-long-unique-password
```

After the first successful start, remove `OPNG_ADMIN_PASSWORD` from the file and
recreate the app container when convenient:

```bash
./deploy/apple-container/stop.sh --keep-db --remove
./deploy/apple-container/start.sh
```

To create an additional administrator interactively:

```bash
container exec -it opng-app php tools/create_admin.php
```

`tools/create_admin.php` refuses to add another administrator unless `--force`
is explicit. `--if-empty` is idempotent and used by the entrypoint. Prefer
`OPNG_ADMIN_PASSWORD` or the interactive prompt; `--password=` is rejected
unless `--allow-argv-password` is explicit.

## 5. Backups, restores and the trash purge

```bash
./deploy/apple-container/backup.sh
./deploy/apple-container/backup.sh --name before-upgrade.sql
```

Backups are written to the `opng-backups` volume at `/backups`, with a
`.sha256` sidecar. `start.sh` hands the root-owned volume to `www-data` before
the app mounts it, because the image itself runs unprivileged (ROB-23). A
volume cannot be mounted by two running containers at once, so `backup.sh` and
`restore.sh` operate on the running app instead of starting another container
that mounts it. Copy backups off the host regularly:

```bash
umask 077
container exec opng-app cat /backups/before-upgrade.sql > before-upgrade.sql
container exec opng-app cat /backups/before-upgrade.sql.sha256 > before-upgrade.sql.sha256
```

Restore a local file or a dump under `/backups`. The host stages the dump in
a private temporary directory and mounts it read-only for the restore task.
Use `OPNG_ENV_FILE` and `OPNG_IMAGE` if using a custom env file or image.
Allow enough host temporary space for the dump.

```bash
./deploy/apple-container/restore.sh ./before-upgrade.sql
```

Encrypted external copies (`.enc`) are restored the same way, with the
`OPNG_BACKUP_KEY` they were written with in the env file. The dump is decrypted
in the same private directory, never in the container's memory-backed `/tmp`.

The restore tool verifies the checksum, rejects dumps containing
`CREATE DATABASE`/`USE` unless explicitly allowed, and asks you to type
`RESTORE`. `--force` is for automation only. Test restores in a disposable
environment first. See [BACKUP-RESTORE.md](BACKUP-RESTORE.md).

Suggested retention: daily backups for seven days, weekly for four weeks and
monthly for three months, with at least one off-host copy. Schedule
`backup.sh` with `launchd` or the host cron/CI you already operate; Apple
Container has no built-in scheduler.

Schedule the trash purge every day in the same way. Without it, deleted threads
are never removed and keep using the storage quota:

```bash
container exec opng-app php tools/trash_purge.php
```

## 6. Upgrade and rollback

```bash
# 1. Back up first.
./deploy/apple-container/backup.sh --name before-upgrade.sql

# 2. Build a distinct tag while the previous app is still running.
container build -t opng-app:upgrade -f deploy/apple-container/Containerfile .

# 3. After verifying the backup, replace only the app. Use the same env file,
#    container names and volumes as the original installation.
./deploy/apple-container/stop.sh --keep-db --remove
# On the first upgrade from a single-account installation, update grants
# as described in section 2 before starting the replacement.
./deploy/apple-container/start.sh --image opng-app:upgrade
container exec opng-app /usr/local/bin/healthcheck.sh
```

Use a unique tag per upgrade and keep the previous image for rollback.
Environment-file changes also require recreating the app container.

The database lives in `opng-db-data` and survives app container replacement.
Never delete that volume without a verified backup.

Rollback:

1. Stop and remove the app container, keeping MariaDB and both volumes.
2. If the schema is incompatible with the previous app, restore a verified
   pre-upgrade dump from the host with `restore.sh` before serving traffic.
3. Start the previous image tag against its compatible schema. Keep the web
   account DML-only; do not re-enable single-account migrations.
4. Run the healthcheck and smoke test.

## 7. Security

- Default publish is loopback only. For public access put Caddy/Nginx with TLS
  in front and set `OPNG_FORCE_HTTPS=1` plus `OPNG_PUBLIC_URL`.
- Keep the image root filesystem read-only and the tmpfs mounts in place. The
  code belongs to root anyway, so `www-data` cannot change it.
- The image runs as `www-data` (`USER` in the Containerfile); the entrypoint
  rejects root so the runtime stdout/stderr FIFOs stay writable. Supervisord,
  Nginx and PHP-FPM run unprivileged. The only root helper is the one-shot
  `chown` of `opng-backups` in `start.sh`, which does not run the entrypoint.
- `MARIADB_ROOT_PASSWORD` is only used to initialize the database; the app
  container never receives it.
- Pin images by digest for reproducible deployments once the release digest is
  published. Scan the image (Trivy/Grype) and keep the SBOM attached to the
  release.
- Do not run `--cap-add ALL`. If you add capability hardening, validate that
  Nginx can still bind port 8080 and drop to the `www-data` worker.
- Logs go to stdout/stderr. They do not include passwords, but treat backup and
  audit output as sensitive.
- See [SECURITY.md](SECURITY.md) for the full checklist.

## 8. Published image and portable archives

CI builds `linux/arm64` and `linux/amd64` with Buildx and publishes the
multi-architecture manifest to GHCR on tags:

```bash
container image pull ghcr.io/OWNER/opng:1.5.1
```

Every release also attaches two portable archives plus their checksums:

| Asset | Format | Load with |
| --- | --- | --- |
| `opng-app-1.5.1-arm64.tar` | OCI archive (`linux/arm64`) | `container image load` |
| `opng-app-1.5.1-amd64-docker.tar` | Docker archive (`linux/amd64`) | `docker load` |
| `SHA256SUMS-containers` | SHA-256 checksums | `sha256sum -c` |

Apple Container on Apple silicon:

```bash
curl -LO https://github.com/OWNER/opng/releases/download/v1.5.1/opng-app-1.5.1-arm64.tar
curl -LO https://github.com/OWNER/opng/releases/download/v1.5.1/SHA256SUMS-containers
grep arm64 SHA256SUMS-containers | shasum -a 256 -c -
container image load --input opng-app-1.5.1-arm64.tar
```

Docker on x86-64:

```bash
grep amd64 SHA256SUMS-containers | sha256sum -c -
docker load --input opng-app-1.5.1-amd64-docker.tar
docker tag ghcr.io/OWNER/opng:1.5.1 opng-app:1.5.1
```

You can also create an OCI archive locally from a published image:

```bash
container image save ghcr.io/OWNER/opng:1.5.1 opng-app-1.5.1-arm64.tar
```

The container workflow produces BuildKit SBOM/provenance attestations for the
registry manifest; the portable archives are intended for offline installs.

### Licenses and source code

OPNG is in the image as source code, in `/var/www/opng`, with its `LICENSE` and
`NOTICE`. PHP and the Alpine packages are separate programs with their own
licenses. Some of them, such as BusyBox, `apk-tools` and the MariaDB client, are
under the GPL, so whoever redistributes the image must also give access to
their source code.

List each package with its version, license, source package and the commit of
the recipe that Alpine used to build it:

```bash
container run --rm --entrypoint awk ghcr.io/OWNER/opng:1.5.1 -F: \
  '/^[PVLoc]:/ { v[$1] = substr($0, 3) } /^$/ { print v["P"], v["V"], "|", v["L"], "|", v["o"], v["c"]; split("", v) }' \
  /lib/apk/db/installed
```

With those values:

- **Recipe and patches:** `https://gitlab.alpinelinux.org/alpine/aports/-/tree/COMMIT/main/SOURCE_PACKAGE`
  (some packages are in `community` instead of `main`).
- **Original source code:** the `source=` line of that recipe, which Alpine also
  keeps in `https://distfiles.alpinelinux.org/distfiles/`.
- **PHP:** its source code is in the image, in `/usr/src/php.tar.xz`. The
  [recipe](https://github.com/docker-library/php) is the one of the official
  PHP image.

The SBOM attached to the registry image has the same list of packages.

## 9. Troubleshooting

| Symptom | Check |
| --- | --- |
| `Apple Container services are not running` | `container system start` |
| Build plugin unavailable | The system plugin is loaded only after `container system start` |
| App exits at boot with a tmpfs error | Keep the four `--tmpfs` flags; the rootfs is read-only |
| `MariaDB did not become ready` | `container logs opng-db`; verify the password in `opng.env` matches the initialized volume |
| Healthcheck 503 | `container logs opng-app`; usually the DB, the schema or a full disk |
| `WARNING: the database lacks ...` at boot | The image is newer than the schema: recreate the container with `OPNG_AUTO_MIGRATE=1`, or run the migrations yourself |
| Login loses the session | Remove `OPNG_FORCE_HTTPS` when serving plain loopback HTTP |
| `container volume delete opng-db-data` warning | Never run it without a tested backup |
| Restore asks for a password or client | The image includes `mariadb-client`; use the provided `restore.sh` |

## Acceptance checklist

- `container build` produces an arm64 image that starts in Apple Container.
- `http://127.0.0.1:8080` returns the login page; `/healthz.php` returns 200.
- Login and paste creation work.
- MariaDB data persists after stopping/starting the app and database
  containers.
- `backup.sh` produces a non-empty dump and `.sha256`; `restore.sh` restores it
  into a disposable database first.
- `--read-only` works with the documented tmpfs mounts and logs are clear.
- The image contains no `src/config.php`, no `opng.env` and no secrets.
- Upgrade from 0.9 to 1.0 applies migrations and rollback is documented.
