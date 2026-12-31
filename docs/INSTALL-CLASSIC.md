# Classic installation (shared hosting)

This guide installs the `opng-<version>-classic` artifact on a shared host with
PHP and MySQL. It does not require Composer, Node, Docker, Apple Container or
root access. If your host provides SSH, use the CLI path; the phpMyAdmin path
is a documented fallback.

## Requirements

- PHP 8.3.36, 8.4.27 or 8.5.12, or a later patch of the same branch, with the
  `ctype`, `dom`, `gd`, `mbstring`, `mysqli` and `openssl` extensions. Earlier
  patches have security or runtime bugs.
- MySQL 8.4 or MariaDB 11, or later.
- A web server whose document root can point at the extracted `src/`
  directory (Apache 2.4 with `mod_rewrite`/`mod_headers`, or Nginx).
- HTTPS in production. A TLS-terminating proxy is fine; set
  `OPNG_FORCE_HTTPS=1` only when PHP cannot see the original HTTPS request.

The installer stops on an older PHP or database, and `php tools/doctor.php`
reports the versions, the extensions and the privileges of the account. Many
panels let you choose the PHP version of the website and of the command line
separately: check both.

## 1. Verify and upload the artifact

Download both files and verify the checksum before uploading:

```bash
sha256sum -c SHA256SUMS          # Linux
shasum -a 256 -c SHA256SUMS      # macOS
```

Extract `opng-<version>-classic.zip` (or `.tar.gz`) outside the web root, for
example to `~/opng`. Then point the hosting document root at:

```text
~/opng/src
```

Do **not** point it at `~/opng`: `tools/`, `database/`, `docs/` and the
configuration template must not be reachable over HTTP. Keep `tools/` and
`database/` outside the document root even though `src/.htaccess` and the
Nginx example also deny them.

The artifact never contains `src/config.php`; it always contains
`src/config.example.php`.

## 2. Create the database and accounts

Create a database and two accounts. The runtime account only needs DML
privileges; the migration account is used once from the CLI and can be revoked
afterwards.

```sql
CREATE DATABASE opng CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE USER 'opng_runtime'@'localhost' IDENTIFIED BY 'replace-runtime-secret';
GRANT SELECT, INSERT, UPDATE, DELETE ON opng.* TO 'opng_runtime'@'localhost';

CREATE USER 'opng_migrator'@'localhost' IDENTIFIED BY 'replace-migration-secret';
GRANT SELECT, INSERT, UPDATE, CREATE, ALTER, INDEX, DROP, REFERENCES ON opng.* TO 'opng_migrator'@'localhost';
```

Some panels create the database and user for you and do not allow `CREATE
USER`; use the panel's equivalent and keep the two privilege sets separate.

## 3. Configure the application

```bash
cd ~/opng
cp src/config.example.php src/config.php
chmod 600 src/config.php
```

If PHP does not run with the account that owns the files, let only its group
read the configuration instead: `chgrp www-data src/config.php && chmod 640
src/config.php`, with the group of your web server.

Edit `src/config.php` (or set the `OPNG_DB_*` environment variables in the
hosting panel):

```php
$mysql_server   = 'localhost';
$mysql_username = 'opng_runtime';
$mysql_password = 'replace-runtime-secret';
$mysql_dbname   = 'opng';
```

Use a non-empty password, and never one from an example.

Administrators sign in with a second factor, and its secrets are encrypted with
`OPNG_MFA_KEY`. Generate the key once with `openssl rand -base64 32` and set it
in the hosting panel or, if it cannot define environment variables, at the end
of `src/config.php`:

```php
putenv('OPNG_MFA_KEY=the-generated-value');
```

Keep a copy of the key outside the server, apart from the database backups. If
it is lost, every administrator has to enroll again.

`src/config.example.php` documents every other setting: address and proxies,
storage and retention, mail, and backups. `OPNG_PUBLIC_URL` is required for
password-reset delivery and must match the request Host (or an exact
`OPNG_TRUSTED_HOSTS` entry).

## 4. Install the schema (CLI, recommended)

Run the installer with the migration account. It creates the lowercase tables,
indexes and versioned migrations, and it is safe to rerun:

```bash
cd ~/opng
OPNG_INSTALL_DB_USER=opng_migrator \
OPNG_INSTALL_DB_PASS='replace-migration-secret' \
php tools/install.php
```

The target database must already exist; the installer deliberately does not
create or drop databases. It prints the applied migration versions and ends
with the latest recorded migration version (currently
`0012_orphan_threads`). If the database has old tables whose names differ only
by case, resolve them before running the installer; it aborts rather than
deleting ambiguous data.

Then revoke or drop the migration account:

```sql
DROP USER 'opng_migrator'@'localhost';
```

## 5. Create the first administrator

```bash
php tools/create_admin.php --username=admin --email=admin@example.com
```

The password is prompted twice without echoing. You can instead set
`OPNG_ADMIN_PASSWORD` for unattended provisioning:

```bash
OPNG_ADMIN_PASSWORD='a long unique password' \
php tools/create_admin.php --username=admin --email=admin@example.com --if-empty
```

`--if-empty` exits successfully when an administrator already exists, which
makes it safe in provisioning scripts. The command refuses to create a second
administrator unless `--force` is explicit. Remove or protect
`tools/create_admin.php` after setup.

The first time that an administrator signs in, OPNG shows a QR code for an
authenticator app and, once confirmed, ten recovery codes that are never shown
again.

Prefer the hidden prompt or `OPNG_ADMIN_PASSWORD` over passing the password on
the command line. `--password=` is rejected unless `--allow-argv-password` is
also present, because argv is visible in process listings and shell history.

## 6. Run the doctor

```bash
OPNG_PUBLIC_URL=https://paste.example.com php tools/doctor.php
```

It checks the versions and extensions, the configuration file, the database
connection, its account and its schema, `display_errors`, development reset
mode, leftover migration credentials, HTTPS, the public URL, recovery mail, the
keys, the storage quota, the backups and whether the trash purge is running. Run
it with the account of the web server if it is another one. Fix every `FAIL` and
review the `WARN` entries before opening the site. With `--strict`, a missing
`OPNG_HASH_KEY` is also a failure.

## 7. Web server and PHP

- Apache: use `deploy/apache/opng.conf` and deploy `deploy/apache/htaccess` as
  `src/.htaccess` if the panel does not preserve the packaged one.
- Nginx: use `deploy/nginx/opng.conf` and keep the document root at `src/`.
- PHP: load `deploy/php/opng.ini` (OPcache, `display_errors=Off`, logging on,
  `max_execution_time=60`, `post_max_size=4M`). Restart PHP-FPM after changing
  OPcache settings.
- Keep the `tools/` and `database/` directories outside the document root.

If the host terminates TLS in a proxy, set `OPNG_FORCE_HTTPS=1` so session
cookies are marked `Secure`, and keep HSTS enabled only on HTTPS responses.

## 8. Schedule backups, purges and pruning

```cron
# Daily backup with its checksum, keeping seven days.
15 2 * * * cd /home/USER/opng && OPNG_BACKUP_TARGET=local OPNG_BACKUP_DIR=/home/USER/backups OPNG_BACKUP_RETENTION_DAYS=7 php tools/backup_external.php

# Daily purge of the trash (OPNG_TRASH_RETENTION_DAYS, default 7) and, if you
# set OPNG_EXPIRED_RETENTION_DAYS, of expired pastes. Without it, deleted
# threads are never removed and keep using the storage quota.
45 2 * * * cd /home/USER/opng && php tools/trash_purge.php

# Weekly audit-log pruning (uses OPNG_AUDIT_RETENTION_DAYS, default 90).
30 3 * * 0 cd /home/USER/opng && php tools/audit_prune.php
```

Cron does not see the variables of the web server: when the configuration comes
from `OPNG_*` variables instead of `src/config.php`, set them in the crontab
too. Use a directory only for these backups, outside the web root, copy them
off the host and read [BACKUP-RESTORE.md](BACKUP-RESTORE.md).

## No-SSH fallback (phpMyAdmin)

The CLI installer is preferred because it validates every step. When the host
offers only phpMyAdmin:

1. Check the versions of PHP and of the database in the panel: on this path
   nothing else compares them with the requirements.
2. Upload the files as above and create `src/config.php` with the runtime
   credentials and `OPNG_MFA_KEY`, as described in section 3. You can generate
   the key on another machine.
3. Import `database/schema.sql` into the database. It creates the current
   schema and records its migrations in `schema_migrations`, so a later
   `tools/migrate.php` does not try to re-apply them.
4. In phpMyAdmin open the SQL tab and create the administrator. Generate the
   hash on a trusted local machine with PHP (never paste the clear password
   into the server):

   ```bash
   php -r 'fwrite(STDOUT, "Password: "); echo password_hash(trim(fgets(STDIN)), PASSWORD_DEFAULT), PHP_EOL;'
   ```

   Then run, replacing the hash and identifiers:

   ```sql
   INSERT INTO users (username, email, password_hash, role, session_version)
   VALUES ('admin', 'admin@example.com', '$2y$...generated...', 'admin', 0);
   ```

5. Open the site and sign in. Then run the manual checklist: an HTTPS URL,
   `display_errors=Off`, `src/config.php` not reachable, `tools/` and
   `database/` not reachable, `/healthz.php` returns `{"status":"ok"}`.
6. Without scheduled tasks, nothing empties the trash: use **Admin → Trash →
   Purge expired threads now** from time to time, and download the backups from
   the panel.

There is intentionally no web installer and no `setup.php`. A one-shot web
installer would be another unauthenticated write path and is not shipped.

## Smoke test

After installation, verify:

1. `/` loads and the language selector works.
2. Sign in as the administrator.
3. Create a paste, open it, reply to it and open the **History** tab.
4. Run `php tools/backup.php /tmp/smoke.sql` and confirm the file is non-empty.
5. `curl -fsS https://paste.example.com/healthz.php` returns `{"status":"ok"}`.

`/healthz.php` is public and status-only by default. Monitoring that needs the
schema version can set `OPNG_HEALTHZ_DETAIL_TOKEN` in the PHP environment and
send it as a bearer token:

```bash
OPNG_HEALTHZ_DETAIL_TOKEN="$(openssl rand -hex 32)"
curl -fsS -H "Authorization: Bearer ${OPNG_HEALTHZ_DETAIL_TOKEN}" \
  https://paste.example.com/healthz.php
# {"status":"ok","schema":"0012_orphan_threads"}
```

The comparison uses `hash_equals()`. Never put the token in a URL, a
client-side bundle or a public issue. Without the matching token the response
stays `{"status":"ok"}`, and the container healthcheck does not need it.

When the text uses 90% of the storage quota or more, the response adds
`"storage":"low"` and the status is still `200`: the site works, but guests
cannot publish. Alert on that field to act in time.

## Troubleshooting

- `ERROR: Set OPNG_INSTALL_DB_USER...` — export the migration credentials.
- `Access denied` — check the host, port and grants; some panels use a socket
  instead of `localhost:3306`.
- `schema version none` — the database was imported incompletely or the
  installer did not finish; rerun `php tools/install.php` with the migration
  account.
- Login redirects to HTTP or loses the session — set `OPNG_FORCE_HTTPS=1` only
  when TLS terminates in front of PHP, and confirm `OPNG_PUBLIC_URL`.
- `The configured database name is invalid` — the installer only accepts
  letters, digits and underscores in `OPNG_DB_NAME`.

For upgrades read [UPGRADING.md](UPGRADING.md); for backups and restores read
[BACKUP-RESTORE.md](BACKUP-RESTORE.md); for hardening read [SECURITY.md](SECURITY.md).
