# Upgrading Open Pastebin NG

The supported upgrade path is: back up first, replace the application files
while preserving your configuration, apply pending migrations, run the doctor,
then smoke-test. Database migrations can be irreversible; the backup is the
rollback.

## 1. Read the release notes and take a backup

Read `CHANGELOG.md` and the GitHub release notes for the target version. Note
the minimum PHP/MySQL versions and any schema migration, and compare them with
yours before you replace anything:

```bash
php -v                                       # the website may use another PHP
mysql -h localhost -u opng_runtime -p -e 'SELECT VERSION()'
```

If one of them is too old, update it first and check that the installed version
of OPNG still works. Then take the backup:

```bash
cd /path/to/opng
php tools/backup.php /secure/backups/opng-before-upgrade.sql
sha256sum /secure/backups/opng-before-upgrade.sql > /secure/backups/opng-before-upgrade.sql.sha256
```

Confirm the dump is non-empty and copy it off the host. The dump contains
password hashes, encrypted MFA secrets and every paste; protect it like the
database.

## 2. Put the site in maintenance mode (recommended)

Either stop the web server, use the hosting panel's maintenance mode, or add a
temporary `src/maintenance.php`/server rewrite that returns `503`. Do not leave
an administrator mid-write while files and schema are half-updated.

## 3. Replace the files

Preserve these items from the old installation:

```text
src/config.php                  # your credentials and environment overrides
any custom branding or extra assets you added
```

Then extract the new artifact and copy everything else:

```bash
rsync -a --delete \
  --exclude 'src/config.php' \
  /extracted/opng-<version>/ /path/to/opng/
```

`--delete` removes every file that the new version does not contain: add an
`--exclude` for each of your own files, and run it first with `--dry-run
--itemize-changes`. Do not exclude `src/assets/vendor/`: it holds the bundled
libraries, which change between versions.

Do not copy `src/config.example.php` over `src/config.php`. Keep `tools/` and
`database/` outside the HTTP document root.

## 4. Apply schema migrations

Use an account with DDL privileges (the migration account), then revoke it:

```bash
cd /path/to/opng
OPNG_INSTALL_DB_USER=opng_migrator \
OPNG_INSTALL_DB_PASS='replace-migration-secret' \
php tools/install.php
```

`tools/install.php` is the full installer. It runs the idempotent bootstrap
and every pending file in `database/migrations/` in filename order, recording
each one in `schema_migrations`. A lighter option, when the database already
matches the v1.0 bootstrap, is:

```bash
OPNG_INSTALL_DB_USER=opng_migrator \
OPNG_INSTALL_DB_PASS='replace-migration-secret' \
php tools/migrate.php
```

`tools/migrate.php` only applies pending migrations. Without
`OPNG_INSTALL_DB_USER` it uses the runtime credentials in `src/config.php`,
which would need DDL privileges.

Both commands are safe to rerun. A failed migration stops the command and is
not recorded; fix the reported problem and resume.

### From 0.9.x to 1.0

- Migration `0001_baseline` records the existing schema.
- `0002_foreign_keys` adds `entries.user_id`/`audit_log.actor_id` foreign keys
  after cleaning orphans; review the installer output.
- `0003_admin_metrics_expires_bigint` widens the metrics timestamp.
- `0004_entry_threads` adds `entries.parent_id`, `root_id` and `depth`,
  backfills existing rows as thread roots (`root_id = id`, `depth = 0`) and
  adds the thread indexes plus `ON DELETE SET NULL` parent foreign key.

Legacy pastes whose topic starts with `RE: ` are **not** linked automatically.
Review candidates and link only explicit pairs:

```bash
php tools/link_legacy_replies.php --dry-run
php tools/link_legacy_replies.php --apply --reply=REPLY_ID --parent=PARENT_ID
```

Each applied pair is written to the audit log.

### From 1.1.x to 1.2

- `0005_storage_counters` adds `users.used_bytes` and
  `storage_counters.used_entries`, then backfills both from `entries`. After the
  upgrade, per-account quota checks and the dashboard totals are O(1) instead of
  scanning the account's pastes or the whole table.
- `0006_entry_author_label` adds `entries.author_label` and
  `idx_entries_author (author_label, id)`, backfilling existing rows from
  `users.username` (`Guest` for anonymous pastes). Author sorting no longer
  joins `users`.
- `0007_admin_mfa` adds `users.mfa_secret`, `mfa_enabled` and `mfa_enrolled_at`,
  plus the `mfa_recovery_codes` table. Set `OPNG_MFA_KEY` to a base64-encoded
  32-byte secret **before** the first administrator enrolls. The key is not in
  the database dump; keep it in your secret store.
- `0008_entry_retention` adds `entries.visibility`, `expires_at`,
  `protection_hash` and `deleted_at` with their indexes. Existing rows remain
  public and never expire.
- `0009_api_tokens` adds the `api_tokens` table for hashed personal tokens.
- All migrations in this list are idempotent and safe to re-run if a previous
  attempt was interrupted.

### From 1.2.x to 1.3

- No schema migrations were added in 1.3.0; a 1.2 database works unchanged.
- Encrypted backups now use the chunked `OPNGBK2` format. Existing `OPNGBK1`
  archives remain readable.
- Review the access-control changes in `CHANGELOG.md`: API tokens no longer
  receive protected paste bodies, trash actions are authorized against the
  thread root, and protected-thread unlocks are cleared with the identity.
- Existing session IDs remain valid; the cookie-safe alphabet applies to new
  sessions.

Configure the Phase 13 services before enabling them:

- Mail: `OPNG_MAIL_TRANSPORT` (`smtp`, `sendmail` or `log`) and the matching
  `OPNG_MAIL_*` values. `php tools/doctor.php --strict` must accept them before
  the login page offers account recovery.
- MFA: `OPNG_MFA_KEY` as described above. The lowest-id administrator must
  enroll on the next login; other administrators may enroll from the security
  page.
- Identifiers: set `OPNG_HASH_KEY` to 32+ raw bytes or base64 (`openssl rand
  -base64 32`). Audit targets, client IPs and rate-limit keys switch to
  HMAC-SHA-256; existing unkeyed rows keep working, and the doctor warns while
  the key is missing.
- Bootstrap: entry points now load `src/bootstrap.php` instead of repeating the
  foundation requires. The redundant `src/database.php` wrapper was removed;
  custom integrations should require `src/includes/db.php` and call
  `database_connect()`.
- Pagination: cursors produced before this release are rejected when they lack
  the current sort/date fields. Users simply restart pagination; no data
  changes.
- Trash: `OPNG_TRASH_RETENTION_DAYS` (default 7) and a cron entry for
  `php tools/trash_purge.php`.
- External backups: `OPNG_BACKUP_TARGET`, `OPNG_BACKUP_DIR` or
  `OPNG_BACKUP_S3_*`, `OPNG_BACKUP_RETENTION_DAYS` and optionally
  `OPNG_BACKUP_KEY` for local AES-256-GCM encryption.

### From 1.3.x to 1.4

- `0010_users_reset_token_index` adds `idx_users_reset_token` so password-reset
  lookups no longer scan the `users` table. The migration checks
  `information_schema` first and is safe to re-run.
- Password-reset links now require `OPNG_PUBLIC_URL`. The value is the only
  source for the link, and the request Host must match it (or an exact
  `OPNG_TRUSTED_HOSTS` entry). Installations that deliver recovery mail must set
  `OPNG_PUBLIC_URL`; without it the reset flow is hidden and `tools/doctor.php`
  reports a failure.
- `tools/doctor.php --strict` now treats a missing `OPNG_HASH_KEY` as a
  failure. Set 32+ raw bytes or a base64 value (`openssl rand -base64 32`) to
  keep audit and rate-limit identifiers keyed with HMAC-SHA-256.
- Web requests force `display_errors=0` at runtime even when the host does not
  load `deploy/php/opng.ini`. CLI tools keep their configured value.
- `deploy/php/opng.ini` now sets `max_execution_time=60` so slow requests have a
  bounded ceiling; the backup endpoint still raises its own limit with
  `set_time_limit()`. Copy the new file or add the value to the FPM pool, then
  reload PHP-FPM.
- Creating an API token now asks for the current password and, when enrolled,
  an MFA code, matching revocation. Existing tokens keep working; no data
  migration is required.
- Protected-thread unlock attempts are now limited per thread root and client
  IP instead of per entry, so every reply shares one budget.
- The Apple Container image now runs as `www-data` from the start (`USER` in the
  Containerfile); the entrypoint rejects root. Supervisord, Nginx and PHP-FPM
  run unprivileged, and the runtime stdout/stderr FIFOs stay writable. Do not
  override the image user with `--user root` for the application container;
  `start.sh` uses a one-shot root helper only to hand the backup volume to
  `www-data`. Keep the read-only rootfs and the tmpfs mounts documented in
  `docs/APPLE-CONTAINER.md`.
- The first `start.sh` after upgrading re-owns the existing `opng-backups`
  volume for `www-data`, so `backup.sh` keeps working. Dumps created by 1.3.0
  are normally world-readable (0644) and remain usable; copy them off the host
  before upgrading as usual.
- The read-only API now also exposes the same routes under `/api/v2/`. v2
  replaces `offset` with opaque cursor pagination (`?cursor=` and
  `meta.next_cursor`) and rejects `offset`; `/api/v1/` keeps its offset
  contract, so existing clients do not change. No data migration is required.

### From 1.4.x to 1.5

- **PHP 8.3 and MySQL 8.4 or MariaDB 11 are now the minimum**; see the exact
  patches in the [requirements](INSTALL-CLASSIC.md#requirements). PHP 8.2, MySQL
  5.7 and 8.0 and MariaDB 10 are no longer accepted, because their maintenance
  ended or OPNG was never tested with them. The installer and the migrations stop
  on them without changing the database. Version 1.4.0 also works on the new
  ones, so update the platform first and OPNG afterwards.
- `0011_trash_actor_and_totp_step` adds `entries.deleted_by` and
  `users.mfa_last_step`, and drops `idx_entries_date`, which `idx_entries_cursor`
  already covers. MySQL and MariaDB rebuild `entries` for it, so keep the site in
  maintenance mode: allow about as long as an `OPTIMIZE TABLE`, and free disk
  space for another copy of the table. Threads already in the trash take their
  author from the audit log.
- `0012_orphan_threads` turns the replies whose thread no longer exists into
  threads of their own. They were left behind when an account was deleted with
  its pastes.
- **Every administrator needs a second factor.** Those who have none set it up
  the next time they sign in, so set `OPNG_MFA_KEY` first (see
  [Configure the application](INSTALL-CLASSIC.md#3-configure-the-application)).
  Without the key only the lowest-id administrator is stopped, as before, and
  the doctor fails. MFA can no longer be turned off, only moved to another
  device.
- An authentication code works once. Two confirmations in a row need two codes.
- An author can no longer restore a thread that an administrator removed.
- Resetting a forgotten password revokes the API tokens of the account.
- `tools/restore.php` and `tools/migrate.php` now read the migration account from
  `OPNG_INSTALL_DB_USER`/`OPNG_INSTALL_DB_PASS`, like the installer. With the
  recommended DML-only runtime account they could not work before.
- `tools/restore.php` reads encrypted external copies (`.enc`) when
  `OPNG_BACKUP_KEY` holds the key they were written with.
- Check that `php tools/trash_purge.php` runs every day: earlier versions of the
  classic and container guides did not schedule it. The doctor now warns when
  trashed threads outlive their retention period.
- **Dates are stored in UTC** and shown in the time zone of each visitor. Earlier
  versions stored most of them in the time zone of the database server. If yours
  is UTC (`SELECT NOW(), UTC_TIMESTAMP();` gives the same time twice), there is
  nothing to do. Otherwise the older pastes and audit events keep their local
  time, so they appear a few hours off. To convert them, run this **once** with
  the runtime account, after the migrations and before you open the site again.
  Take the backup first: a second run would move the dates twice.

  ```sql
  START TRANSACTION;
  UPDATE entries SET
      date = CONVERT_TZ(date, @@global.time_zone, '+00:00'),
      deleted_at = CONVERT_TZ(deleted_at, @@global.time_zone, '+00:00');
  UPDATE audit_log SET created_at = CONVERT_TZ(created_at, @@global.time_zone, '+00:00');
  UPDATE api_tokens SET
      created_at = CONVERT_TZ(created_at, @@global.time_zone, '+00:00'),
      last_used_at = CONVERT_TZ(last_used_at, @@global.time_zone, '+00:00'),
      revoked_at = CONVERT_TZ(revoked_at, @@global.time_zone, '+00:00');
  COMMIT;
  ```

  Do not convert `entries.expires_at` or `api_tokens.expires_at`, which were
  already UTC, nor `users.created_at`, which the server converts by itself.
- Expired pastes are hidden but stay in the database, as before. Set
  `OPNG_EXPIRED_RETENTION_DAYS` (0 to 3650) to make `tools/trash_purge.php`
  delete them that many days after they expire.
- With `OPNG_BACKUP_KEY` set, copies in S3-compatible storage are now encrypted
  and end in `.enc`. Keep that key: without it they cannot be restored. OPNG
  does not delete old copies from the bucket, so set a lifecycle rule there.
- Guests cannot publish once the text uses 90% of `OPNG_STORAGE_QUOTA_BYTES`.
  From that point `/healthz.php` answers `{"status":"ok","storage":"low"}`
  instead of an error, so adjust any monitor that compares the whole body.
- Outgoing mail fails when `OPNG_MAIL_SMTP_ENCRYPTION=none` is combined with a
  user and password for a server on another machine. Use `tls` or `ssl`.
- Copy the web server profile of `deploy/` that you use. Security headers are no
  longer sent twice, the Apache virtual host blocks internal files by itself,
  and hidden-file rules allow `/.well-known/` for certificate renewal.

After any manual import, bulk insert or restore that bypassed the application,
rebuild and verify the counters:

```bash
php tools/recount_storage.php
php tools/recount_storage.php --check
```

`--check` changes nothing and exits non-zero when a counter differs from the
authoritative data. Schedule `tools/metrics_refresh.php` if you want the admin
dashboard cache warmed before its five-minute TTL; the dashboard still computes
the values on demand when the cache is empty.

## 5. Run the doctor and smoke test

```bash
OPNG_PUBLIC_URL=https://paste.example.com php tools/doctor.php
```

Fix every failure. Then verify:

1. Sign in as an administrator and enroll MFA if the account has none yet.
2. Load an existing paste and its **History** tab.
3. Create a paste, reply, edit and delete a reply; restore it from the trash.
4. Mark a paste unlisted/private, set an expiry and a password, and confirm the
   unlock flow.
5. Download an admin backup, run `php tools/backup_external.php`, and verify a
   backup into a disposable schema.
6. Create an API token and call `GET /api/v1/entries` with it. Repeat against
   `/api/v2/entries` and follow `meta.next_cursor`; v2 rejects `offset`.
7. `curl -fsS https://paste.example.com/healthz.php` returns `200` and
   `{"status":"ok"}`. The schema version is only returned when the request
   sends the optional `OPNG_HEALTHZ_DETAIL_TOKEN` as a bearer token; the
   container healthcheck intentionally does not need it.
8. Check the PHP error log, the structured application log and the admin audit
   viewer.

## 6. Rollback

If the new version is not viable:

1. Stop traffic.
2. Restore the previous application files (keep the same `src/config.php`).
3. Restore the SQL backup into the existing database or a fresh one:

   ```bash
   OPNG_INSTALL_DB_USER=opng_migrator \
   OPNG_INSTALL_DB_PASS='replace-migration-secret' \
   php tools/restore.php --file=/secure/backups/opng-before-upgrade.sql \
     --checksum=/secure/backups/opng-before-upgrade.sql.sha256
   ```

4. Run `php tools/doctor.php` and the smoke test.

Restoring replaces the tables in the dump. Test the restore in a disposable
database before relying on it. See [BACKUP-RESTORE.md](BACKUP-RESTORE.md).

## Database engine and hosting notes

- The installer normalizes legacy `Users`/`Entries`/`Rate_limits` names to
  lowercase. It aborts if both case variants exist; resolve the ambiguity
  manually instead of deleting tables.
- New installations require InnoDB and `utf8mb4_unicode_ci`; legacy MyISAM
  `entries` tables are converted. Take a backup first.
- The runtime account should not keep DDL privileges after the migration.
- If your host cannot run PHP CLI, import `database/schema.sql` through
  phpMyAdmin only for a fresh install, not for an upgrade. For upgrades, ask
  the host to run the migration command or move to a host that provides CLI.

## Apple Container

For upgrades in Apple Container see
[APPLE-CONTAINER.md](APPLE-CONTAINER.md). Keep the `opng-db-data` volume and
back up before recreating the application container.
