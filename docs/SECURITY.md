# Security guide

Open Pastebin NG is designed for small, self-hosted installations. The
application implements the controls below; the operator is responsible for
hosting, TLS, backups and updates.

## Reporting a vulnerability

Do not open a public issue for a suspected vulnerability. Use the repository's
**Security → Report a vulnerability** (GitHub private security advisory) with:

- affected version (`src/includes/version.php`),
- deployment type (classic, Apple Container),
- reproduction steps and impact,
- relevant logs with secrets removed.

You will receive an acknowledgement and a coordinated disclosure plan. There is
no bug bounty.

## Supported versions

Only the latest release gets security fixes. Upgrade older installations with
[UPGRADING.md](UPGRADING.md).

## Deployment checklist

### Files and document root

- Document root is `src/`, never the package root.
- `src/config.php` exists only on the server. Use mode `0600` when PHP runs with
  the account that owns the files, and `0640` with the group of the web server
  otherwise. It is never committed and never packaged.
- `tools/`, `database/`, `docs/`, `tests/`, `.git/`, `composer.*` and
  `phpstan.neon` are outside the document root and additionally denied by
  `src/.htaccess`/Nginx.
- Directories are not listable (`Options -Indexes`).
- Responses send a strict same-origin CSP (including `form-action 'self'`),
  `Permissions-Policy`, `Cross-Origin-Opener-Policy`,
  `Cross-Origin-Resource-Policy` and `X-Frame-Options: DENY`. The supplied
  Apache and Nginx profiles set them once for every response, and PHP sends its
  own copy for servers without a profile. Keep all the copies in sync: a test
  compares them.
- Optional hardening: serve static assets with a long immutable cache and
  compression; both are already configured in `deploy/`.

### Database accounts

- **Runtime:** `SELECT, INSERT, UPDATE, DELETE` only on the application
  database. No `CREATE`, `ALTER`, `DROP`, `GRANT` or access to `mysql`.
- **Migration:** a separate account with DDL, used only for
  `tools/install.php`/`tools/migrate.php`; revoke or drop it afterwards.
- Both passwords are unique, long, generated randomly and not reused from
  examples. Rotate immediately if a backup or configuration leaks.
- The database is not reachable from the internet. In Apple Container, do not
  publish port 3306; only the private `opng-net` network reaches MariaDB.

### TLS and cookies

- Serve production over HTTPS. Terminate TLS at the web server or a trusted
  proxy.
- Set `OPNG_FORCE_HTTPS=1` only when TLS terminates in front of PHP and PHP
  cannot see `HTTPS=on`; otherwise the session cookie is not sent over HTTP and
  login breaks. Set `OPNG_PUBLIC_URL` so the doctor verifies the canonical URL.
- Session cookies use `__Host-` names, `HttpOnly`, `SameSite=Lax` and `Secure`
  under HTTPS. Do not relax these values.
- On PHP < 8.4 the application generates 48-character session IDs from PHP's
  5-bit alphabet (240 bits of entropy). Keep the ID cookie-safe: the 6-bit
  alphabet includes a comma, which PHP percent-encodes in `Set-Cookie` and
  external cookie jars keep encoded.
- HSTS is sent only on HTTPS responses. Enable it after verifying every
  subdomain is HTTPS-only.
- If a reverse proxy is used, set `OPNG_TRUSTED_PROXIES` to its exact IPs/CIDRs.
  Leaving it empty ignores `X-Forwarded-For`; a wildcard would let clients spoof
  their address and bypass IP rate limits.

### PHP

- `display_errors=Off`, `log_errors=On`, `expose_php=Off`.
- Load `deploy/php/opng.ini` (OPcache, realpath cache, `max_execution_time=60`,
  `post_max_size=4M`). The backup endpoint raises its own limit.
- `session.use_strict_mode=1`, `session.cookie_httponly=1` in the pool.
- Restart PHP-FPM after deploying code when `opcache.validate_timestamps=0`.
- Keep PHP and extensions patched. The installer, the migrations and the doctor
  reject the versions below the
  [requirements](INSTALL-CLASSIC.md#requirements).

### Application

- Run the doctor (`php tools/doctor.php --strict`) after every deployment.
- Create the first administrator with `tools/create_admin.php`; then delete or
  protect the tool. There is no web installer. Prefer the hidden prompt or
  `OPNG_ADMIN_PASSWORD`; `--password=` is rejected unless
  `--allow-argv-password` is explicit because argv is visible in process
  listings and shell history. `--print-sql` output contains a reusable password
  hash, so treat it as a secret.
- `OPNG_DEV_RESET` must never be set in production; it simulates password-reset
  email delivery. While it is unset, the login page hides the password-reset
  link instead of advertising a flow that cannot complete.
- Rate limits, CAPTCHA, bcrypt hashing, session invalidation
  (`users.session_version`), CSRF rotation after privilege changes,
  reauthentication plus explicit confirmation checkboxes for destructive admin
  actions, and generic authentication errors are built in. Do not disable them.
- The audit log records destructive admin actions, authentication events and
  backup downloads with hashed IPs and hashed email targets. Set
  `OPNG_HASH_KEY` (32+ raw bytes or base64) so those identifiers use
  HMAC-SHA-256 instead of an unkeyed SHA-256 that is reversible for IP addresses
  and emails; the doctor warns while the key is missing and `--strict` treats
  the missing key as a failure. Review the audit log
  during incident response; prune it with `tools/audit_prune.php`
  (`OPNG_AUDIT_RETENTION_DAYS`, default 90). Request-time pruning is limited to
  one 1,000-row batch and runs after the business transaction commits. The
  administrator viewer (`admin/audit.php`) filters by action, actor and date and
  shows rate-limit outcomes and quota usage. Application logs are single-line
  JSON with a request ID; the same ID is returned in `X-Request-ID`.
- Set `OPNG_MAIL_TRANSPORT` to `smtp`, `sendmail` or `log` before enabling
  account recovery. SMTP uses STARTTLS/implicit TLS, always verifies the
  certificate, and refuses to send a user and password unencrypted to another
  machine. The log keeps the codes of a rejected delivery and a keyed hash of
  the recipient, never the address. The `log`
  transport writes message bodies to the application log and is for development
  only. Set `OPNG_PUBLIC_URL` to the canonical URL; it is required for recovery
  mail and is the only source for reset links, which are never built from the
  request Host. The request Host must match `OPNG_PUBLIC_URL` or an exact
  `OPNG_TRUSTED_HOSTS` entry, otherwise the flow stays hidden.
  `tools/doctor.php --strict` rejects an invalid transport, sender or SMTP
  configuration, and a missing public URL while recovery is enabled.
- Administrator MFA uses TOTP (RFC 6238) and one-time recovery codes. The TOTP
  secret is encrypted at rest with AES-256-GCM under `OPNG_MFA_KEY` (base64,
  exactly 32 bytes); recovery codes are stored as SHA-256 hashes. Keep the key
  outside database backups and rotate it only with a planned re-enrollment.
  Every administrator must enroll when signing in. Without a valid key, only the
  lowest-id administrator is stopped, so that a missing key does not lock
  everybody out, and the doctor fails. Destructive actions require the password
  and a TOTP/recovery code when MFA is enabled.
- Each TOTP code works once, as RFC 6238 requires: for a second action, wait for
  the next code. Wrong codes have a budget per address and another per account.
- Visibility is enforced server-side: `private` entries are readable only by the
  author and administrators, `unlisted` entries are reachable by link but stay
  out of the home listing for regular visitors, and expired entries disappear
  from listings and direct views. Signed-in authors see their own private
  entries in the listing and administrators see every visibility there. Replies
  inherit the parent's visibility, absolute expiry and protection hash; editing a
  thread root propagates those fields to the whole thread. Protection passwords
  use Argon2id when available and are never stored in clear.
- Entries that are not public, protected entries and account pages send
  `X-Robots-Tag: noindex`, so that a search engine that finds a link does not
  list them. Whoever has the link of an unlisted entry can still read it.
- Expiry hides a paste; it does not delete it. Administrators, SQL backups and
  the storage quota still include the text. Set `OPNG_EXPIRED_RETENTION_DAYS`
  to make the scheduled purge delete it; the form tells authors which of the two
  applies. Older backups keep their copy either way.
- Only the root owner or an administrator may move a thread to the trash,
  including when the selected entry is a reply. Authors can restore the threads
  that they removed; the ones that an administrator removed are listed in their
  trash, but only an administrator can restore them. Administrators can restore
  or purge any trashed thread. Purge
  refuses live rows, keeps the `storage_counters → users → entries` lock order
  and releases counters only after the rows are physically deleted. The
  scheduled purge removes one thread per transaction, stops after a thread or
  time budget and resumes with the remaining backlog on the next run, so a
  large backlog does not hold the global lock for the whole purge. Set
  `OPNG_TRASH_RETENTION_DAYS` and schedule `tools/trash_purge.php`.
- API tokens are shown once and stored as SHA-256 hashes. The v1 and v2 APIs
  require the `read` scope, list only public live entries, withhold
  password-protected bodies even from valid read tokens, apply a shared
  per-token rate limit and only accept `GET` and `HEAD`. v1 keeps
  offset pagination; v2 uses opaque date/id cursors that are position markers,
  not secrets, and rejects offset. `last_used_at` means the
  last admitted request, not every attempt, and is refreshed at most once per
  minute per token so rate-limited requests cannot amplify writes. Revocation is
  immediate and keeps the row for audit. Creating and revoking a token both
  require the current password and, when enrolled, an MFA code. Resetting a
  forgotten password revokes every token of the account; changing it offers to do
  so. Create, list and
  revoke tokens from the account security page; administrators can review and
  revoke every token.
- Protected-thread unlocks are tied to the authenticated identity. Signing in as
  a different account and revoking the current identity both clear the unlock
  list, so an anonymous session cannot inherit a previous user's unlocks. Unlock
  attempts are limited per thread root and client IP, so replies share one
  budget.
- Rate limits treat an IPv6 `/64` as one client, because a single connection
  usually controls all of its addresses. The audit log keeps the hash of the
  exact address.
- Visitors cannot register names that pass for the site's staff (`admin`,
  `root`, `support`...) or for an anonymous author (`Guest` in any of the six
  languages). `tools/create_admin.php` is not restricted.

### Backups

- Back up daily, verify checksums and test a restore regularly.
- Backups contain password hashes, encrypted MFA secrets and audit data.
  Password-reset tokens are exported as `NULL`, so pending reset links never
  survive a restore and must be reissued. Encrypt backups at rest, restrict
  permissions, keep copies off the host and never put them in the document root.
  The MFA key is not part of the database backup; losing it makes enrolled TOTP
  secrets unreadable.
- The restore tool refuses dumps with `CREATE DATABASE`/`USE` unless explicitly
  allowed, verifies checksums and requires interactive confirmation.
- `tools/backup_external.php` writes to `OPNG_BACKUP_DIR` or uploads to an
  S3-compatible endpoint with native SigV4 signing. `OPNG_BACKUP_KEY` encrypts
  both with AES-256-GCM before they leave the server; without it the storage
  provider can read every paste, and the doctor warns. Every backup has a
  SHA-256 checksum of its SQL. `OPNG_BACKUP_RETENTION_DAYS` only applies to
  local copies: set a lifecycle rule in the bucket. Restore
  verification compares restored table names and row counts against the dump's
  snapshot inventory on a separate disposable instance. Grant verification
  privileges there, never on the production server (see `BACKUP-RESTORE.md`).

## Container hardening

- Run the application image read-only (`--read-only`) with tmpfs for `/tmp`,
  `/run`, `/var/lib/nginx` and `/var/lib/php/sessions`.
- The code of the image belongs to root, so the application cannot change it even
  without `--read-only`. The image sets `USER www-data`, and the entrypoint
  rejects root, so supervisord, Nginx and PHP-FPM run unprivileged. The runtime stdout/stderr
  FIFOs stay owned by `www-data` and `container logs` keeps working. The
  root-owned `opng-backups` volume is handed to `www-data` by `start.sh` before
  the app mounts it.
- Publish only `127.0.0.1:8080` unless a TLS reverse proxy is in front.
- Pin images by digest, scan them (Trivy/Grype), keep the SBOM and rebuild
  promptly for base-image fixes. The `Containerfile` pins its own base image, and
  Dependabot proposes the updates.
- Use `--cap-drop ALL` and `--security-opt no-new-privileges` only after
  confirming Nginx can still bind port 8080 and drop to its worker user. The
  provided configuration starts Nginx as a non-root process on port 8080 so the
  minimal capability set is sufficient on engines that support it.
- Never bake secrets into the image. Use `--env-file` with mode `0600` or the
  host secret store.
- With `OPNG_AUTO_MIGRATE=1`, the host starts a disposable installer before
  creating the web container. No root or installer settings are passed to the
  web container. Its entrypoint requires a direct, schema-scoped DML grant.
  See [Apple Container provisioning](APPLE-CONTAINER.md) for existing volumes.

## Known limitations

- There is no multi-tenant isolation: all administrators are trusted.
- There is no built-in WAF, IDS or malware scanning.
- MFA is available to administrators only. Registered users rely on password
  authentication and rate limiting. WebAuthn is not implemented.
- The CAPTCHA is a local image challenge with an explicit, rate-limited
  arithmetic/audio alternative, not a hosted anti-bot service. The text
  alternative is inherently automatable; the controls that matter are the
  rate limit recorded before validation and the three-attempt challenge budget.
  It slows automation but is not a substitute for rate limits.
- Legacy `RE: ` topics are not linked automatically. Only reviewed pairs are
  linked with `tools/link_legacy_replies.php`.
- Apple Container networking and healthcheck orchestration are the
  operator's responsibility; the image exposes `/healthz.php` for external
  checks. The public response is `{"status":"ok"}`, with `"storage":"low"` when
  the quota is almost full; the schema version is only returned when
  `OPNG_HEALTHZ_DETAIL_TOKEN` matches an `Authorization: Bearer` header, so
  monitoring does not disclose the deployed revision by default.
- Destructive administrative actions distinguish an unreachable service from a
  wrong password: an unavailable rate-limit or users table returns the generic
  `error_service_unavailable` (503) instead of `error_reauth` (403).

## MFA enrollment and pending sessions

Each administrator MFA challenge is bound to the account version that passed
password verification. A password or role change invalidates the pending
login. Reloading the enrollment form keeps its setup key; cancelling or
starting a new login generates a different key on the next enrollment.
If two sessions confirm enrollment concurrently, only the first successful
confirmation installs the factor and receives its recovery codes.

Showing a setup key from **Account security**, whether to enroll or to move to
another device, requires the password and, when MFA is active, a code. The
previous device keeps working until the new one is confirmed, and the recovery
codes are replaced at that moment.

An administrator who loses both the device and the recovery codes needs
somebody with access to the database. This statement makes OPNG ask for a new
enrollment at the next sign-in, which still requires the password:

```sql
UPDATE users SET mfa_enabled = 0, mfa_secret = NULL, mfa_last_step = NULL,
    session_version = session_version + 1
WHERE username = 'the-administrator';
```

## Paste expiry and trash

`entries.expires_at` is a UTC instant stored as a `DATETIME`, including values
in existing or imported databases. No historical values are rewritten. When
importing known local-time deadlines, convert them to UTC before import.
The entry is unavailable from the expiry second onwards. Editing keeps its
current expiry unless a new preset or “Never” is explicitly selected.

Restoration and purge take the same global storage-counter lock before
resolving their target rows. Restoring leaves quotas charged; only a purge
releases bytes and entries. A purge run takes the lock once per thread, not for
the whole backlog.

The supplied access log formats omit the query string and Referer. The reset
page sends `Referrer-Policy: no-referrer`, including on its redirect. Nginx
omits the error log for this exact route because upstream errors can include
the raw request line. A backend outage here gets a direct 503 instead of
redispatch to another PHP route. Look up its `X-OPNG-Trace` response header in
the access log. On Apache, enable `mod_unique_id` for the equivalent trace.
PHP-FPM records script, status and application request ID, without query or
headers from the client.

Apply the same policy at any additional proxy, APM or hosting log collector.
For an executable check of the supplied profiles, see
[the deployment HTTP test](DEPLOYMENT-HTTP-TEST.md).
