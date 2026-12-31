# Open Pastebin NG

**Open Pastebin NG** is an easy-to-use utility for sharing text and code through the web. It supports plain text as well as syntax highlighting for **PHP, Ruby, Bash, Python, Pascal, Java, C and C++**. See the feature list below for more details.

This project is based on **[Open Pastebin](http://sourceforge.net/projects/openpastebin/)**. All you need is a **web server with PHP and MySQL**.
Open Pastebin NG is **free software** released under the **[GNU General Public License, version 2 or later](LICENSE)**.

⚠️ **Open Pastebin NG v1.5.1 is the current stable release.** Back up your database and review [`docs/UPGRADING.md`](docs/UPGRADING.md) before upgrading from an earlier version.

**Current version:** `1.5.1` (see [`src/includes/version.php`](src/includes/version.php) and [`CHANGELOG.md`](CHANGELOG.md)).

**Project website:** <https://emilio-devesa.github.io/opng/>

---

## ✨ Features
- ✅ Simple and clean user interface
- ⚡️ Fast performance (no heavy images or media, just text)
- 🎨 Local syntax highlighting and accessible clipboard feedback for multiple programming languages
- 🌗 Light/dark theme with persistent toggle (no external fonts or frameworks)
- 🌐 Internationalization in 6 languages (English, Spanish, German, French, Portuguese, Chinese)
- 📱 Responsive layout (mobile-friendly tables, `prefers-reduced-motion` support)
- 🔓 Secure authentication system for administrative actions and role-based access control
- 👤 User management: **Admin**, **Registered User**, and **Guest**  
- 🔑 Self-service password change for signed-in accounts (current + new password, CSRF and rate limiting)
- ♿ Skip-to-content link, single page headings, flag + language-name options and a touch-accessible search-help disclosure
- 🛡️ CSRF protection for sensitive actions, adaptive login CAPTCHA, guest CAPTCHA and persisted rate limits
- 🧾 Administrative audit log for destructive actions and backup downloads
- 🧭 Admin panel with compact action cards, centred confirmation dialogs, a storage progress chart and a collapsible audit log
- 🧵 Threaded replies with a **History** tab: chronological related entries and an accessible branch graph, with a 32-level depth limit and preserved replies when a parent is deleted
- 📧 Real account recovery through SMTP, local `sendmail` or a development log transport, with localized templates and short-lived reset links
- 🔐 TOTP two-factor authentication for administrators, one-time recovery codes and MFA-confirmed destructive actions
- 🗑️ Thread-aware trash with a configurable retention window, restore and a scheduled purge
- 🔑 Personal read-only API tokens (`/api/v1/entries`, `/api/v2/entries`) with expiry, revocation and per-token rate limits
- 👁️ Guests can create public or unlisted pastes. Sign in to create a private paste. Expiry and password protection are optional; replies inherit their parent's access policy.
- 🧾 Audit-log viewer with filters, rate-limit/quota observability and structured JSON logs with request IDs
- 💾 Off-host backups to a mounted directory, with retention, or to any S3-compatible endpoint, with checksums, optional encryption and restore verification
- 📂 Entries are stored in a **MySQL database**

### Local syntax-highlighting asset

The browser uses a locally bundled, language-scoped build of **Highlight.js 11.12.0** (Bash, C, C++, Java, Pascal, PHP, Python and Ruby). It is served from `src/assets/vendor/` and does not contact a CDN. The upstream BSD-3-Clause license is included in [`src/assets/vendor/HIGHLIGHT-LICENSE.txt`](src/assets/vendor/HIGHLIGHT-LICENSE.txt). The copy button also works over plain HTTP; if the browser does not allow it, the code is left selected.

The shared interface uses a strict same-origin Content Security Policy. Keep scripts and styles in local assets; do not add inline handlers or inline styles, which the shipped Apache and Nginx policies intentionally block. Large pastes are highlighted in a Web Worker (`worker-src 'self'`); if the worker cannot start, the page falls back to the in-page bundle. Line numbers are virtualized above 1,000 lines, and the manual highlight control remains available for pastes above the automatic threshold.

---

## 🖼️ Screenshots

### 📌 Homepage (List of Pastes)
![Homepage](screenshots/opng-homepage.jpg)

### 📌 Create a New Paste
![New Paste](screenshots/opng-create-paste.jpg)

### 📌 View a Paste with Syntax Highlighting
![View Paste](screenshots/opng-view-paste.jpg)

### 📌 Edit a Paste
![Edit Paste](screenshots/opng-edit-reply-paste.jpg)

### 📌 Admin Panel
![Admin Panel](screenshots/opng-admin-panel.jpg)

---

## 🛠️ Requirements
To run Open Pastebin NG, you need:

- **PHP 8.3.36**, **8.4.27** or **8.5.12**, or a later patch of the same branch. Keep the runtime on the latest one.
- **PHP extensions:** `mysqli` (database), `mbstring` (text in any language), `gd` (CAPTCHA image), `dom` (`rules.xml` parsing), `ctype` (input validation) and `openssl` (MFA, encrypted backups and mail over TLS). `sodium` is not required.
- **MySQL 8.4** or **MariaDB 11**, or later. These are the versions that CI tests.
- A web server (**Apache, Nginx or similar**)

The installer and the migrations stop on an older version before they change anything, and `php tools/doctor.php` reports it.

### PHP runtime support

The minimum patch versions above include fixes for the PHP issues listed in the [NVD records for CVE-2026-109618](https://nvd.nist.gov/vuln/detail/CVE-2026-109618) and [CVE-2026-109619](https://nvd.nist.gov/vuln/detail/CVE-2026-109619), checked on 28 October 2026. This project does not make an exploitation-status claim. Do not infer a vulnerability from an identifier that has not been confirmed by an authoritative advisory.

Check the PHP project's [supported-versions table](https://www.php.net/supported-versions.php) before deployment and keep the actual web SAPI (PHP-FPM or Apache module) updated; checking only the CLI binary is insufficient. The lower bounds are declared once, in [`src/includes/requirements.php`](src/includes/requirements.php), and a test compares `composer.json`, the CI matrix and the guides with it; they do not replace the PHP project's support policy.

OPNG does not upload files. Disabling PHP session upload progress is optional hardening, not a mitigation claim for an unverified advisory:

```ini
# Optional PHP-FPM pool hardening (restart workers after changing the pool):
php_admin_flag[session.upload_progress.enabled] = off
```

---

## 🚀 Installation

There are two supported deployment paths:

- **Classic shared hosting** — upload the `opng-<version>-classic.zip`/`.tar.gz` artifact and follow [`docs/INSTALL-CLASSIC.md`](docs/INSTALL-CLASSIC.md). It covers the CLI installer, a phpMyAdmin fallback, server configs, backups and upgrades without Composer, Node or containers.
- **Apple Container (Apple silicon)** — use the single Nginx + PHP-FPM image and the MariaDB container scripts in [`docs/APPLE-CONTAINER.md`](docs/APPLE-CONTAINER.md).
- **Architecture and concurrency rules** — see [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) for the global lock order, transaction boundaries, audit retention and migration rules.

The manual repository installation follows. To build a release artifact locally, run `bash tools/build_release.sh`; it writes the zip, tarball and `SHA256SUMS` to `dist/`.

Follow these steps to install Open Pastebin NG:

1️⃣ **Clone the repository**

	git clone https://github.com/emilio-devesa/opng.git
	cd opng

2️⃣ **Configure the database**
Copy the example configuration and set your credentials:

	cp src/config.example.php src/config.php

`config.php` is **git-ignored** and must never be committed: it holds your database password. It is also blocked from HTTP access by `src/.htaccess` (and by the Nginx example).

Alternatively, leave the defaults and provide the values through environment variables (handy for Docker/CI):

	OPNG_DB_HOST=localhost
	OPNG_DB_USER=opng
	OPNG_DB_PASS=yourpassword
	OPNG_DB_NAME=opng

3️⃣ **Create the schema and least-privilege accounts**

Create the database and two MySQL accounts using an administrative connection. Replace the example passwords with unique secrets and restrict the host component to the application server:

```sql
CREATE DATABASE opng CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'opng_runtime'@'localhost' IDENTIFIED BY 'REPLACE_WITH_RUNTIME_SECRET';
GRANT SELECT, INSERT, UPDATE, DELETE ON opng.* TO 'opng_runtime'@'localhost';
CREATE USER 'opng_migrator'@'localhost' IDENTIFIED BY 'REPLACE_WITH_MIGRATION_SECRET';
GRANT SELECT, INSERT, UPDATE, CREATE, ALTER, INDEX, DROP, REFERENCES ON opng.* TO 'opng_migrator'@'localhost';
```

The `UPDATE` privilege is needed only for one-time backfills of legacy `NULL` dates/topics during an upgrade.

The **runtime** account is for normal web requests and has DML access only. The **migration** account is used only from the CLI to install/upgrade schema; revoke or drop it after use. The installer does not create or drop databases.

Set the runtime credentials in `src/config.php` or the `OPNG_DB_*` environment variables. Run the installer from the repository root with the separate migration credentials. Use the `tools/install.php` wrapper in classic and container artifacts; it delegates to `src/install.php`:

```bash
OPNG_INSTALL_DB_HOST=localhost \
OPNG_INSTALL_DB_USER=opng_migrator \
OPNG_INSTALL_DB_PASS='your-migration-secret' \
php tools/install.php
```

The CLI installer creates lowercase `users`, `entries`, `rate_limits`, `admin_metrics_cache`, `storage_counters`, `schema_migrations` and `audit_log` tables and the listing, cursor, author, owner, topic, language, thread and reset-token indexes plus the FULLTEXT topic index. Migration `0004_entry_threads` adds `entries.parent_id`, `entries.root_id` and `entries.depth`, backfills existing rows as roots (`root_id = id`, `depth = 0`) and links replies with `fk_entries_parent ... ON DELETE SET NULL`; a reply never needs the original parent row to keep its thread identity. Migration `0005_storage_counters` adds `users.used_bytes` and `storage_counters.used_entries` and backfills both, so quota checks and dashboard totals no longer aggregate `entries` on every request; `tools/recount_storage.php [--check]` rebuilds or verifies them after a manual import. Migration `0006_entry_author_label` adds `entries.author_label` and `idx_entries_author (author_label, id)` and backfills the displayed author from `users.username` (`Guest` for anonymous pastes), so sorting the global listing by author no longer joins `users` or filesorts. It safely renames the legacy `Users`/`Entries` names only when the lowercase destination does not exist; ambiguous case variants stop the migration without deleting data. Existing `entries.text` is widened to `MEDIUMTEXT` for 1 MiB pastes, legacy `NULL` dates become `1970-01-01 00:00:00` so `date` can be `NOT NULL`, and `topic`/`language` become `NOT NULL` (`topic` as `VARCHAR(255)`) so the date, topic and language sorts can use their indexes. Re-run it with the migration account after schema upgrades; index creation is idempotent. Back up the database before schema migrations. Remove `install.php` from a public document root after installation even though it refuses web execution.

Once the schema is ready, revoke the migration credentials and run the startup doctor from the repository root. It checks, among others, PHP and its extensions, the database version, the password and privileges of the runtime account, the schema version, the configuration file permissions, `display_errors`, `OPNG_DEV_RESET`, leftover installer credentials and HTTPS:

```bash
OPNG_PUBLIC_URL=https://your-host \
php tools/doctor.php
```

The doctor exits non-zero on failures; `--strict` also fails on warnings and `--json` prints a machine-readable checklist for container entrypoints. Set `OPNG_PUBLIC_URL` (or `OPNG_FORCE_HTTPS=1` behind a TLS-terminating proxy) so the HTTPS check can be definitive. Never expose the runtime password or the doctor's output to visitors.

4️⃣ **Enforce input and request limits**

Paste text is limited to **1 MiB (1,048,576 bytes)** and topics to **255 bytes**. The server validates both limits on create and edit; the editors display the remaining byte budget live (UTF-8 bytes, matching the server check) and debounce the measurement so typing stays responsive. The Nginx example allows a 4 MiB request body to account for form encoding. Configure PHP `post_max_size` to at least `4M` (and any reverse proxy/body limit accordingly). Normal accounts have a **100 MiB cumulative text quota** across owned pastes and replies; admins and anonymous pastes are exempt. A separate **global paste-text quota** (default **10 GiB**) caps the whole instance; override it with `OPNG_STORAGE_QUOTA_BYTES`. Both limits are enforced from transactional byte counters (`storage_counters` and `users.used_bytes`) instead of per-request `SUM()` scans. Anonymous guests must solve the local CAPTCHA before creating a paste. Existing content is never removed by either quota. Accounts already over the limit may edit only without increasing their stored bytes. New and reset passwords must be 12–72 bytes; existing passwords remain valid for login.

The topic search uses a MySQL/MariaDB FULLTEXT index and requires all entered words; word-prefix matches are supported. It does not perform arbitrary substring matching. Words that the database does not index (shorter than `innodb_ft_min_token_size`, 3 by default, or in its default stopword list) are left out and the page says which; when no word is left, it shows the topics that begin with the text. The administrator search and the `topic` filter of the API work the same way. The listing uses stable keyset cursors rather than page numbers and avoids a total-row count on each request. Translation catalogs use versioned URLs and browser caching.

> Since v0.8 there is no automatic migration on every request. A missing database now returns a connection error instead of being auto-created.

5️⃣ **Run the application**
- If using **Apache**, place the project in `htdocs` or configure a virtual host. The shipped `src/.htaccess` blocks direct access to `config.php`/`rules.xml` and the internal `includes/`/`classes/` directories, disables directory listings, adds the security headers (strict same-origin CSP with `form-action 'self'` and `frame-ancestors 'none'`, `X-Frame-Options: DENY`, `Permissions-Policy`, COOP and CORP), routes 404/500 to the localized `404.php`/`500.php` documents, and disables `session.upload_progress`.
- If using **Nginx**, start from [`deploy/nginx/opng.conf`](deploy/nginx/opng.conf). It redirects HTTP to HTTPS, blocks the installer and internal files (including `rules.xml`), denies `includes/` and `classes/`, sets the same security headers (CSP with `form-action 'self'`, `Permissions-Policy`, COOP, CORP and `X-Frame-Options: DENY`), and routes 404/500 to the localized documents. Configure valid certificates before enabling the TLS server block.
- The example Nginx configuration terminates TLS directly and sets PHP's HTTPS state explicitly. If a trusted reverse proxy terminates TLS, configure the backend so that only the proxy can set the HTTPS state; do not trust arbitrary client-supplied `X-Forwarded-Proto`. If the proxy does not expose HTTPS to PHP, set `OPNG_FORCE_HTTPS=1`; this marks the session cookie `Secure` without adding redirects.
- Enable HSTS only after confirming HTTPS works across the entire hostname for the chosen max-age.
- **Use `src/` as the document root**, not the repository root, so `tools/`, `README.md` and `.git/` are never reachable over HTTP.
- Open `http://localhost/` for local development or `https://your-host/` in a TLS deployment.

### ✅ Production deployment checklist

- [ ] Use a PHP patch level at or above the Composer requirement and check the version/extensions used by the actual HTTP SAPI (`php-fpm -v` or the server's PHP module), not only the CLI.
- [ ] Install a valid TLS certificate, redirect HTTP to HTTPS, verify secure session cookies, and trust forwarded-protocol headers only from a controlled reverse proxy. Enable HSTS only after HTTPS is confirmed throughout the hostname. If TLS terminates at a proxy that does not expose HTTPS to PHP, set `OPNG_FORCE_HTTPS=1` so the session cookie is marked `Secure`.
- [ ] Set the document root to `src/`; keep the repository root and `tools/` outside HTTP reach. Because `src/config.php` is inside the document root, verify the web server denies direct access to it and other internal files, as well as `install.php`.
- [ ] Use a dedicated runtime database account with only `SELECT`, `INSERT`, `UPDATE` and `DELETE`. Run schema upgrades from the CLI with the separate migration account, back up first, then revoke or remove migration credentials.
- [ ] Keep `src/config.php` and database credentials out of version control and HTTP access. Use a unique, non-empty runtime password and rotate it if it was ever committed or shared; do not reuse the example development credentials. Set `post_max_size` and proxy request limits to at least `4M`. Set `OPNG_STORAGE_QUOTA_BYTES` to a global paste-text limit that fits the database volume (default 10 GiB); the admin panel's storage progress bar warns when it is nearly full. `OPNG_DB_CONNECT_TIMEOUT` defaults to 5 seconds; raise `OPNG_DB_READ_TIMEOUT` only if a slow query needs it. `/healthz.php` is public and returns `{"status":"ok"}`, with `"storage":"low"` added from 90% of the global limit; set `OPNG_HEALTHZ_DETAIL_TOKEN` and send it as an `Authorization: Bearer` header if monitoring needs the schema version.
- [ ] Enable OPcache from [`deploy/php/opng.ini`](deploy/php/opng.ini) (or copy its values into the PHP-FPM pool). It also sets `max_execution_time=60`; the backup endpoint raises its own limit. `opcache.validate_timestamps=0` is the fastest mode, but then every deployment must restart PHP-FPM or call `opcache_reset()`. For Nginx, include [`deploy/nginx/gzip.conf`](deploy/nginx/gzip.conf) to compress versioned CSS/JS/JSON. Measure response time and transfer size before/after; both changes are deployment-only.
- [ ] Configure private server/application logs, confirm visitors receive generic errors, and ensure the log path is writable only by the service account and administrators.
- [ ] After installation or upgrade, verify the expected schema/indexes, create and view a test paste, search and paginate, and confirm the HTTP error log has no database/configuration leaks. Run `php tools/doctor.php --strict` and fix every reported failure before serving traffic.
- [ ] Test a database backup restore before relying on the deployment; a backup that has never been restored is not a verified recovery plan.
- [ ] Configure account recovery before relying on it: set `OPNG_MAIL_TRANSPORT` (`smtp`, `sendmail` or `log`) and the matching `OPNG_MAIL_*` variables, then confirm `php tools/doctor.php --strict` accepts the transport. The `log` transport never contacts a network service and is for development only.
- [ ] Set `OPNG_MFA_KEY` to a base64-encoded 32-byte secret (`openssl rand -base64 32`) before the first administrator signs in: every administrator must enroll a second factor, and the doctor fails without the key. Store the key outside the database backup and keep a copy in your secret manager.
- [ ] Set `OPNG_HASH_KEY` to 32+ raw bytes or a base64 value that decodes to 32+ bytes (`openssl rand -base64 32`). Audit targets, client IPs and rate-limit keys then use HMAC-SHA-256; without the key the doctor warns because the fallback is an unkeyed SHA-256 that can be reversed for IP addresses and emails, and `--strict` treats the missing key as a failure. Keep it outside the database backup.
- [ ] Configure `OPNG_BACKUP_TARGET=local` with an absolute `OPNG_BACKUP_DIR`, or `OPNG_BACKUP_TARGET=s3` with `OPNG_BACKUP_S3_*`; set `OPNG_BACKUP_RETENTION_DAYS`, and `OPNG_BACKUP_KEY` to encrypt the copies with AES-256-GCM before they leave the server. The retention only applies to local copies; set a lifecycle rule in the bucket. Schedule `php tools/backup_external.php` and verify a restore into a disposable schema.
- [ ] Set `OPNG_TRASH_RETENTION_DAYS` (default 7) and schedule `php tools/trash_purge.php` from cron so trashed threads are physically removed after the retention window. Expired pastes are only hidden unless you also set `OPNG_EXPIRED_RETENTION_DAYS`.

---

## 📌 Usage
From the homepage you can:

- 📝 **Create a new paste**: Enter your text or code, select a language and submit. The create, edit and reply editors show a small remaining-length meter (MB and progress bar) below the textarea. If something is wrong, such as the CAPTCHA, a limit or an expired session, the form comes back with everything that you wrote except the protection password.
- 🔍 **View, edit and reply to a paste**: Click on the topic you want to view. The view page uses tabs — **View** (code), **Edit** (author or admin only; if somebody else changed the paste meanwhile, you see both versions before saving again), **Reply** (creates a real threaded reply) and **History** (when the entry is part of a thread). Includes syntax highlighting, line numbers (virtualized above 1,000 lines and hidden with a notice above 5,000 lines so huge pastes stay light) and one-click copy. Pastes larger than 200 KiB skip automatic highlighting and offer a **Highlight** button with progress and error states, so the initial render stays responsive. Authors can mark a paste **public**, **unlisted** or **private**, choose an optional expiry and add a password; replies inherit the parent's visibility, expiry and protection, and editing a thread root propagates those fields to the whole thread. Private pastes are visible only to their author and administrators; signed-in authors also see their own private pastes in the home listing, and administrators see public, unlisted and private pastes there. Unlisted pastes stay hidden from the listing for everyone else. Protected threads ask for the password once per session.

  The **History** tab lists related entries in chronological order with topic, date, author and an *Ancestor*/*Current*/*Descendant* badge, followed by a semantic nested branch graph that works without JavaScript. Threads are capped at 32 levels and 500 rendered entries per page (`Load more` pages with `date, id` cursors); deleting a parent keeps its replies and shows a notice, and deleting a thread root keeps the subtree findable through `root_id`. Reply editors start with the parent paste text so you can quote or trim it, and the relationship is stored in the database rather than inferred from the `RE: ` prefix. The code view offers a three-step font-size control that remembers the choice in `localStorage`, and `@media print` hides navigation and controls so a paste prints cleanly.

  Legacy pastes that only look like replies are never linked heuristically. From the repository root, review candidates with `php tools/link_legacy_replies.php --dry-run` and apply a reviewed pair with `php tools/link_legacy_replies.php --apply --reply=REPLY_ID --parent=PARENT_ID`. The tool validates the `RE: <topic>` prefix, dates and depth, recalculates the subtree, gives it the visibility, expiry and password of the thread, refuses already-linked entries and writes each applied link to `audit_log`.
- 🔑 **Change your password**: Signed-in accounts can open the key icon in the header (`auth/change_password.php`), enter the current password plus the new one twice, and rotate it without an administrator. The action is CSRF-protected and rate-limited, applies the 12–72 byte policy, invalidates pending reset tokens and regenerates the session ID.
- 🔐 **Secure your account**: The **Account security** page (`auth/security.php`) shows MFA status, moves it to another device and regenerates the one-time recovery codes, always after confirming the password and a code. Every administrator enrolls a TOTP authenticator when signing in for the first time. Destructive administrator actions require both the current password and a TOTP or recovery code; each TOTP code works once.
- 🗑️ **Trash and restore**: Only the thread root owner or an administrator can trash a thread. Deleting a paste moves its whole thread (root and replies) to the trash. Authors see their own trashed threads under **Trash** and can restore the ones that they removed themselves; administrators see every trashed thread and can restore or purge one immediately. Storage and quota counters stay charged until the purge, and `tools/trash_purge.php` removes threads older than `OPNG_TRASH_RETENTION_DAYS` (default 7). With `OPNG_EXPIRED_RETENTION_DAYS` it also removes pastes that expired that many days ago.
- 🔑 **API tokens**: Create personal tokens under **Account security → API tokens** (`auth/tokens.php`). Creating a token requires the current password and, when enrolled, an MFA code, matching revocation. Resetting a forgotten password revokes them all, and changing it offers to do so. Tokens can only read, can expire, are shown only once, and are stored as SHA-256 hashes. The read-only v1 API exposes `GET /api/v1/entries` (optional `?topic=`, `?limit=` and `?offset=`), `GET /api/v1/entries/{id}` and `GET /api/v1/me` with `Authorization: Bearer opng_...`; only public, live entries are listed, and dates are UTC. The v2 API exposes the same routes under `/api/v2/` but replaces `offset` with opaque cursor pagination (`?cursor=` and `meta.next_cursor`) and rejects `offset`. Password-protected entry metadata can appear in the list, but the detail endpoint returns 404 without serving the body. Administrators can review and revoke every token from **Admin → API tokens**.
- 🛠️ **Manage the application (Admin panel)**: Log in to `admin/admin.php` to search entries and users, remove entries, change user roles, delete accounts, and review paste/user totals, language distribution, the five most active users, stored paste-text bytes, and the global storage quota as a progress bar below the language and user charts. Dashboard totals come from the storage counters and are cached in MySQL for five minutes; destructive admin actions invalidate the cache, and `php tools/metrics_refresh.php` can warm it from cron. Entry and user result lists page with keyset cursors; entry topic search uses the FULLTEXT index, while author/username/email search keeps prefix matching. Entry deletion, role changes and account deletion open centred confirmation dialogs that ask for the current password and an explicit confirmation checkbox; database actions use compact cards with their own dialogs. Without JavaScript the same forms are part of the page. The audit-log table is a collapsible card showing the latest 20 recorded actions: sign-ins, second factors, passwords, tokens, entries, accounts and backups. Emails in the audit target are stored as HMAC-SHA-256 digests when `OPNG_HASH_KEY` is set (plain SHA-256 fallback otherwise), never in clear text. Old rows are pruned one bounded batch opportunistically, or in full with `php tools/audit_prune.php [days]` (`OPNG_AUDIT_RETENTION_DAYS`, default 90). When deleting an account, choose whether to preserve its pastes as anonymous or delete them too. The **Audit log** card links to `admin/audit.php`, which filters by action, actor and date and shows rate-limit outcomes plus global/account quota observability; application logs are single-line JSON objects with a request ID echoed in the `X-Request-ID` response header. **Admin → Trash** lists trashed threads, and **Admin → API tokens** reviews or revokes personal tokens.
- 💾 **Download a database backup**: Administrators can open **Database Actions → Download backup**, enter their current password in the confirmation dialog and download a SQL backup. The dialog submits a CSRF-protected POST and records the download in the audit log. The dump is bounded to **300 seconds** and **512 MiB** by default; raise `OPNG_BACKUP_MAX_SECONDS` or `OPNG_BACKUP_MAX_BYTES` for larger databases. Rows are written in bounded multi-row `INSERT` batches (200 rows or 1 MiB per statement) to keep the file compact and the restore fast; a failed dump rolls its snapshot back before reporting the error. The file contains account password hashes, so store it securely. Password-reset tokens are exported as `NULL` and must be reissued after a restore; pending reset links never survive in a backup. Importing the backup drops and recreates the listed tables, but the dump deliberately does not hard-code a database name, so choose the target explicitly: `mysql opng_restore < backup.sql`. Test restoration only against a disposable database. For scheduled backups, use the same bounded dump from the CLI: `php tools/backup.php backup.sql` (or `-` for stdout).
- 🌐 **External backups**: `admin/external_backup.php` shows the configured off-host target and the local backup list. `php tools/backup_external.php` writes a dump to `OPNG_BACKUP_DIR` or uploads it to an S3-compatible bucket using native SigV4 signing, adds a SHA-256 sidecar and applies `OPNG_BACKUP_RETENTION_DAYS` to local copies. `OPNG_BACKUP_KEY` encrypts both kinds with AES-256-GCM before they leave the server. The **Verify** action re-imports a backup into a disposable schema and compares table names and row counts with the snapshot inventory. Configure a separate disposable verifier instance via `OPNG_VERIFY_DB_*`; do not grant extra privileges to the application database account. See [Backup and restore](docs/BACKUP-RESTORE.md).
- ⚠️ **Delete the database**: This remains a manual operation in your database administration tool. The web runtime account intentionally has no `DROP` permission, and the admin panel only provides the guarded instructions in a confirmation dialog.

For security reasons, access to **admin features** is restricted to administrators.

---

## 🔒 User Roles & Permissions
👤 Guest
- Can view public pastes and unlisted pastes reached by link
- Can unlock password-protected pastes with the password
- Can create pastes (anonymous pastes)
- Cannot delete any pastes
- Cannot edit any pastes

📝 Registered User
- Can create and manage their own pastes
- Can mark own pastes public, unlisted or private, set an expiry and add password protection
- Sees public pastes and their own private pastes in the home listing
- Can restore the threads that they moved to the trash
- Can create and revoke personal API tokens
- Can edit and delete only their own pastes
- Cannot access the admin panel

🛠️ Administrator
- Can manage entries, user accounts and roles through the admin panel
- Sees public, unlisted and private pastes in the home listing
- Must enroll TOTP MFA the first time they sign in
- Can edit or delete any paste (even from other users), review the audit log, restore or purge trashed threads, and review/revoke API tokens
- Can empty all pastes via the admin panel after confirming with the current password and the confirmation checkbox (user accounts are preserved)
- Can download a SQL backup and run/verify external backups; deleting the whole database must be done manually with a database administration tool

---

## 🧪 Development

- **Contributing** — see [`CONTRIBUTING.md`](CONTRIBUTING.md) for issue reports, improvement proposals, pull requests, local development setup, test safety, and the repository structure.

- **`tools/seed.php`** — CLI-only seeder for local development. The admin panel's first database action opens safe-use instructions; it does not run the script through HTTP. It creates 10 users, 60 pastes and 12 replies for testing pagination, search, and permissions, writes the denormalized author labels and reconciles the storage counters after the direct inserts. It asks for confirmation, stops if the database has any account that it did not create, and prints the random password of the sample accounts. Never use them in production.

  ```bash
  php tools/seed.php
  ```

- **`tools/recount_storage.php`** — rebuilds the denormalized global and per-account storage counters from the authoritative `entries` table after a manual import, bulk insert or partial restore. `--check` only reports drift and exits non-zero.

  ```bash
  php tools/recount_storage.php
  php tools/recount_storage.php --check
  ```

- **`tools/metrics_refresh.php`** — recomputes the admin dashboard cache ahead of its five-minute TTL. Run it from cron if you want the first administrator visit to be cache-warm.

- **`tools/benchmark_queries.php`** — reproduces the phase 10 before/after measurements (quota counter, author index, thread history, i18n protection and dashboard counters) against a disposable database. It refuses to run without explicit test credentials. The measured results and caveats are in [`docs/PERFORMANCE.md`](docs/PERFORMANCE.md).

- **Static analysis and linting** — the repo ships `composer.json`, `phpstan.neon` (level 6 with unmatched ignores reported) and a GitHub Actions workflow (PHP 8.3–8.5).

  ```bash
  composer install
  composer lint      # php -l on every PHP file, tests included
  composer phpstan   # PHPStan level 6
  ```

  `src/config.php` is excluded from analysis. The PHPStan job needs no local configuration; the lint job creates a throwaway example config only for its isolated database-connection failure test.

- **MySQL/MariaDB integration tests** — the installation and query-plan tests write temporary rows (the plan test inserts 5,000 listing fixtures plus a 500-node thread) and require a disposable database. CI runs the installer, backup/restore, thread and schema-drift suites against both MySQL 8.4 and MariaDB 11, creating an isolated schema and explicitly opting in; do not run these tests against a database in use. `tests/performance_query_plan_test.php` is MySQL-only because its `EXPLAIN` assertions encode MySQL's optimizer choices; MariaDB receives the same indexes and is covered by the schema drift test instead. The backup/restore test (`tests/backup_restore_test.php`) additionally creates and drops two throwaway `opng_backup_*` databases; the thread integration test (`tests/thread_integration_test.php`) creates one `opng_thread_*` database; the storage-counter test (`tests/storage_counters_integration_test.php`) creates one `opng_counters_*` database and verifies recount, signed deltas, clamping and reset; the schema drift test (`tests/schema_drift_test.php`) creates two `opng_drift_*` databases and compares `database/schema.sql` with `src/install.php` using `SHOW CREATE TABLE`; the trash test (`tests/trash_integration_test.php`) creates one `opng_trash_*` database and verifies whole-thread soft delete, restore, the live-purge guard, retention and counters; the API token test (`tests/api_token_integration_test.php`) creates one `opng_tokens_*` database and covers issuance, hashing, scopes, expiry, revocation and ownership. Opt in with `OPNG_TEST_ALLOW_DATABASE_FIXTURES=1` and provide `OPNG_TEST_DB_HOST`, `OPNG_TEST_DB_PORT`, `OPNG_TEST_DB_USER` and `OPNG_TEST_DB_PASS` for an account with `CREATE`/`DROP` privileges. Set `OPNG_TEST_REQUIRE_DATABASE_FIXTURES=1` in a required CI job: an environment skip (including an unreachable server or `lower_case_table_names != 0`) then becomes a failure instead of a false green. Local runs without the opt-in still print `SKIP`. The restore test verifies a portable dump restores every row, account hash, paste byte, threaded relation and foreign key into a differently named database; the thread test covers root/reply/nested creation, chronological history, depth 32, parent/root deletion, admin `delete_entries`/`preserve` and `empty.php`.

- **Rate limiting** — persisted in the `rate_limits` table (created by `install.php`) and keyed by a SHA-256 hash of IP, account or both. Login uses three limits (IP+account 5/10 min, IP-wide 30/10 min, account-wide 10/10 min) and shows an adaptive CAPTCHA after three session failures. Paste creation allows 20/min for authenticated users and 5/min for guests, who must also solve the CAPTCHA. Registration and password-reset requests remain at 5/hour. Protected-thread unlock attempts are limited to 10 per 15 minutes per thread root and client IP, so every reply shares the same budget. Second-factor attempts are limited to 5 per 5 minutes per account and client IP, and to 10 per 15 minutes per account. The guest and reset limits per address are recorded **before** the CAPTCHA is validated, so a wrong answer consumes the same budget instead of allowing unlimited challenge rotation; the reset limit per account is recorded after it, so nobody can exhaust it without solving CAPTCHAs. An IPv6 `/64` counts as one client. A database failure while checking a limit returns HTTP 503 instead of pretending the limit was reached.

- **Password reset and mail** — real delivery uses a pluggable transport: `OPNG_MAIL_TRANSPORT=smtp` with `OPNG_MAIL_SMTP_HOST`, `OPNG_MAIL_SMTP_PORT`, `OPNG_MAIL_SMTP_ENCRYPTION` (`tls`, `ssl` or `none`) and optional `OPNG_MAIL_SMTP_USER`/`OPNG_MAIL_SMTP_PASS`; `sendmail` hands the message to PHP `mail()`; `log` writes it to the application log or `OPNG_MAIL_LOG` and never contacts a network service. Set `OPNG_MAIL_FROM` and `OPNG_MAIL_FROM_NAME`; `OPNG_PUBLIC_URL` is required and is the only source for reset links, which are never built from the request Host. Public reset requests are enabled only when the selected transport validates, can deliver, and the request Host matches `OPNG_PUBLIC_URL` or an exact `OPNG_TRUSTED_HOSTS` entry, so the login page hides *Forgot your password?* otherwise. For local development only, set `OPNG_DEV_RESET=1`; the simulation also requires a loopback client and a `localhost`/loopback Host, and shows a one-time reset link instead of sending mail. Do not set this flag in a shared or production environment. Reset tokens are stored as SHA-256 hashes, expire after 10 minutes, and are consumed once.

- **Password reset guard test** — run `php tests/password_reset_security_test.php` to verify the default-off behavior, loopback/Host checks and token hashing.
- **MFA, visibility, backup and API contract tests** — `php tests/mfa_test.php`, `php tests/entry_visibility_test.php`, `php tests/external_backup_test.php`, `php tests/api_contract_test.php` and `php tests/frontend_phase13_test.php` cover RFC 6238 vectors, encrypted secrets and recovery codes, access inheritance, backup configuration/encryption/retention, token scopes and the read-only API, and the worker/CSP/line-gutter contracts without touching the database.

- **Trash and external-backup tools** — `php tools/trash_purge.php` physically removes trashed threads older than `OPNG_TRASH_RETENTION_DAYS` (default 7), and expired ones if `OPNG_EXPIRED_RETENTION_DAYS` is set, and releases their counters; `php tools/backup_external.php` runs one off-host backup to `OPNG_BACKUP_DIR` or the configured S3-compatible target. Both are CLI-only and suitable for cron.

  ```bash
  php tools/trash_purge.php
  php tools/backup_external.php
  ```

- **Local regression tests** — every file in `tests/` ending in `_test.php` runs with the PHP CLI. The ones that need a database print `SKIP` without the opt-in, except `database_install_test.php` and `database_connection_test.php`, which stop because they are only for CI:

  ```bash
  for test in tests/*_test.php; do php "$test" >/dev/null || echo "FAILED: $test"; done
  ```

- **HTTP tests** — `python3 tests/http_behavior_test.py` and `python3 tests/privacy_flow_test.py` start PHP on the loopback address, against a throwaway database, and submit the forms exactly as visitors receive them. They use the same opt-in variables as the integration tests and need the `mysql` client. [`docs/DEPLOYMENT-HTTP-TEST.md`](docs/DEPLOYMENT-HTTP-TEST.md) describes the test of the container image and the web server profiles.

- **`tools/build_vendor.sh`** — rebuilds the two bundled libraries of `src/assets/vendor/` from the npm packages, with fixed versions. It needs Node and network access; OPNG itself needs neither.

- **Database connection failure test** — CI runs `tests/database_connection_test.php` against an isolated runner with intentionally invalid credentials. It requires `OPNG_TEST_ALLOW_CONNECTION_PROBE=1`; do not set that flag for tests against a shared or production environment.

- **CAPTCHA** — generated locally with GD (160×60, noise, per-character rotation) and served with `Cache-Control: no-store`. The image is the default challenge; users who cannot read it explicitly switch to an accessible text challenge (`auth/captcha.php?mode=text`), which is rate-limited separately. Each challenge allows three attempts before it is discarded. No external service or API key is required.

- **Design** — `src/main.css` uses CSS design tokens (`:root` / `body.dark-mode`) for both light and dark themes, a responsive layout and `prefers-reduced-motion` support. The shared layout lives in `includes/layout_header.php` / `includes/layout_footer.php` (header with the OPNG brand that links home, theme toggle, language selector, auth chips and search; footer with the back-to-top control and the version link to the project website). The view page presents *View / Edit / Reply / History* as tabs.

---

## ❓FAQ

### 🔷 Is it possible to share files, images, or binary files?
No, **Open Pastebin NG** is designed to share plain text and source code only. It does not support file uploads, images, or binary files.

### 🔷 How many pastes can I create? Is there any limitation?
There is no limit on the number of pastes, but there is one on their size: 1 MiB per paste, 100 MiB per account (administrators are exempt) and 10 GiB for the whole site, which `OPNG_STORAGE_QUOTA_BYTES` changes. Your hosting provider may set a lower limit for the database.

### 🔷 Where is my data stored? Is it private and safe?
Your pastes are stored in a **MySQL database** on your web server. Security depends on:

- Your **server configuration** (firewalls, database access, etc.)
- Proper use of **server permissions**
- Whether you enable **HTTPS** for secure connections

By default, **new pastes are public**, but authors can choose **unlisted** or **private** visibility, set an expiry and add password protection. Private pastes are readable only by their author and administrators, and signed-in authors see their own private pastes in the home listing. Unlisted pastes are reachable by link but never listed for regular visitors; administrators see them in the listing for moderation. Replies inherit the parent's access policy, so a reply cannot expose a private or protected thread. However, **registered users** can manage and delete their own pastes, and administrators can see every paste when moderation requires it.

### 🔷 Is Open Pastebin NG available in more languages?
Yes! Open Pastebin NG supports multiple languages.
Currently available:
- 🇬🇧 English
- 🇪🇸 Spanish
- 🇩🇪 German
- 🇫🇷 French
- 🇵🇹 Portuguese
- 🇨🇳 Chinese

### 🔷 Can I download, fork, modify, and/or share again Open Pastebin NG?
Yes! **Open Pastebin NG** is **free and open-source software**, licensed under the **[GNU GPL version 2 or later](LICENSE)**.
You can:

- **Download** and install it on your server
- **Modify** it to fit your needs
- **Fork** the project and contribute improvements
- **Share** your version with the community

### 🔷 I found a bug and I lost my work!
I'm sorry to hear that! Please report the issue so we can fix it. Back up your database before upgrades and keep your own copy of important pastes.

### 🔷 How can I uninstall OPNG and/or delete all data stored?
⚠️ This cannot be undone. The database holds the accounts, their email addresses and the audit log as well as the pastes, and every backup is a complete copy: emptying the pastes from the administration panel is not enough.

1. **Save a backup** somewhere else if you may need the data again.
2. **Remove the scheduled tasks** (cron) that run `tools/`, and stop the website.
3. **Delete the database and its accounts** with an administrative connection. Use your own names if they differ:

   ```sql
   DROP DATABASE opng;
   DROP USER IF EXISTS 'opng_runtime'@'localhost', 'opng_migrator'@'localhost';
   ```

4. **Delete the backups**: the directory in `OPNG_BACKUP_DIR`, the objects in the S3 bucket (with their previous versions, if the bucket keeps them) and the copies that you downloaded.
5. **Delete the files** of the application, including `src/config.php`, and the logs of the web server and PHP.
6. **Delete the keys** (`OPNG_MFA_KEY`, `OPNG_HASH_KEY`, `OPNG_BACKUP_KEY`) from the hosting panel and your secret manager.

With Apple Container, run `./deploy/apple-container/stop.sh --remove` and then `container volume delete opng-db-data opng-backups` instead of steps 3 and 4. The copies outside those volumes are still yours to delete.

🚀 **Need more help?** Feel free to open an issue or reach out.

---

## ✅ Known Issues
- **Pastes created before v0.8** may show literal HTML entities (for example `&lt;` or `&amp;lt;`). Older versions escaped the text *before* storing it; v0.8 stores raw text and escapes at render time. Legacy content is intentionally left untouched — editing a paste and replacing the affected characters corrects it.
- Otherwise, there are no known issues. Report anything unexpected with the version, deployment type and reproduction steps.

---

🔷 **Found a bug?**
If you encounter any issue, please report it by:

- Opening an issue on Github
- Submitting a pull request with a fix

Your feedback is highly appreciated!

---

## 📜 License
Released under the [GNU General Public License, version 2 or later](LICENSE) (`GPL-2.0-or-later`). [`NOTICE`](NOTICE) names the copyright holders and the bundled libraries.

You are free to use, modify, and distribute this software under the terms of the GPL. It comes without any warranty, to the extent permitted by applicable law: see sections 11 and 12 of the license.

---

## 🛠️ Credits & Acknowledgments
This project is based on **Open Pastebin**, originally developed by:
**Ville Särkkälä** - villeveikko@users.sourceforge.net

It also includes the changes of **[OpenPaste](https://github.com/Josh-A-T/OpenPaste)**, by **Joshua Thomas** (bigbrother): the index page, the replies, the topics and more highlighting languages.
