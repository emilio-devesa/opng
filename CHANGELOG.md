# Open Pastebin NG - Changelog
============================

## Unreleased

- **OPS-10:** every release attaches the source code of the GPL, LGPL and MPL programs of the container image, with the Alpine recipes that built them. `deploy/apple-container/sources.sh` makes the same archive for any other image. Until now the guide only said where to find it, and Alpine does not keep a copy of every file.

## Version 1.5.1 (2026-12-31)

This version completes the license notices. The application works like 1.5.0 and the database does not change.

- **DOC-07:** `NOTICE` names the copyright holders (Ville Särkkälä, Joshua Thomas and Emilio Devesa), the origin of the project and the bundled libraries with their source code. The notices of the first versions had been missing since 0.3.1. Every code file names its license, `GPL-2.0-or-later`, and a test checks it.
- **DOC-08:** the README credits Joshua Thomas, and `CONTRIBUTING.md` says under which license contributions are accepted.
- **OPS-09:** the container image and the classic packages include `LICENSE` and `NOTICE`; the image had neither. `docs/APPLE-CONTAINER.md` explains how to list the programs of the image with their licenses, and where their source code is.

## Version 1.5.0 (2026-12-31)

### Supported platform
- **CI-06:** PHP 8.3 and MySQL 8.4 or MariaDB 11 are the minimum. PHP 8.2, MySQL 5.7 and 8.0 and MariaDB 10 are no longer accepted: the installer and the migrations stop before they change anything, and the doctor reports it. The `mbstring` and `openssl` extensions, which were already needed, are now declared. `docs/UPGRADING.md` explains the order: first the platform, then OPNG.

### Broken functions and recovery
- **ROB-24:** guests can reply again. The reply form now shows the CAPTCHA that the server already required, in image and text form.
- **ROB-25:** `tools/restore.php` and the container `restore.sh` read encrypted external copies (`.enc`, both `OPNGBK1` and `OPNGBK2`) with `OPNG_BACKUP_KEY`. The checksum covers the decrypted SQL.
- **ROB-26:** *Purge expired threads now* works from the admin trash: the form asks for the confirmation, password and MFA code that the server required. The install guides schedule `tools/trash_purge.php`, and the doctor warns when trashed threads outlive their retention period.
- **ROB-28:** `tools/restore.php` and `tools/migrate.php` accept the migration account through `OPNG_INSTALL_DB_*`, so they work with the recommended DML-only runtime account. Restore checks its privileges before touching any data.
- **ROB-38:** the home page sends its security headers and request ID even when PHP output buffering is off.
- **SEC-42:** `tools/backup.php` creates the dump readable only by its owner.
- **SEC-43:** `tools/restore.php` always deletes its temporary credentials file, quotes special characters in the password, and never lets `~/.my.cnf` redirect the restore to another server.

### Access, sessions and moderation
- **Every administrator must set up a second factor** when signing in, not only the first one. If `OPNG_MFA_KEY` is missing the others can still sign in, and the doctor fails (OPS-02).
- **SEC-45:** each authentication code works once.
- **SEC-37:** second-factor attempts also have a limit per account, and an IPv6 `/64` counts as one client in every rate limit. Trusted proxies match however their IPv6 address is written.
- **SEC-36/ROB-39:** showing a setup key requires the password. MFA can be moved to another device, and the previous one works until the new one is confirmed; it can no longer be turned off.
- **SEC-32:** authors can restore the threads that they removed, but not the ones that an administrator removed.
- **SEC-33:** trashed and expired pastes can no longer be edited from a form that was already open.
- **SEC-34:** editing somebody else's paste is recorded in the audit log.
- **SEC-35:** a revoked session loses its identity on the first request of every page.
- **SEC-46:** resetting a password revokes the API tokens of the account, and changing it offers to do so.
- **SEC-47:** the thread history lists only the entries that the visitor can open.
- **SEC-38:** signing in and asking for a reset link take the same time for registered and unknown addresses; the reset message is sent after the response.
- **SEC-39:** wrong CAPTCHAs no longer use up the reset attempts of somebody else's account.
- **SEC-48/ROB-32:** registering a username that is taken, or that passes for an anonymous author or the staff, says that it is not available.
- **PERF-22:** the redundant `idx_entries_date` index is gone.
- The code that remembered the page to return to after signing in was removed: no page ever used it.

### Data, expiry and backups
- **ROB-31:** every date is stored and compared in UTC, whatever the time zone of the server, and shown in the time zone of each visitor. API tokens expire at the exact time, the trash keeps threads for the whole retention period, and SQL backups declare their time zone. `docs/UPGRADING.md` explains how to convert dates that earlier versions stored in local time.
- **ROB-27:** deleting an account with its pastes keeps the replies of other people as threads of their own. Migration `0012_orphan_threads` repairs the ones that earlier versions left without a thread, which their authors could not delete.
- **ROB-40:** `tools/link_legacy_replies.php` gives a linked reply the visibility, expiry and password of its thread, and the dry run shows them.
- **SEC-40:** `OPNG_EXPIRED_RETENTION_DAYS` makes the daily purge delete expired pastes. It is off by default, and the form says whether expired text is deleted or only hidden.
- **SEC-41:** copies in S3-compatible storage are encrypted with `OPNG_BACKUP_KEY` like local ones, and their checksum is uploaded next to them. The doctor warns when the provider could read them.
- **ROB-29:** the doctor and the dashboard warn when the text approaches the size limit of SQL backups. Copies started from the panel have the same time limit as the rest.
- **ROB-30:** guests stop publishing at 90% of the storage quota, so they cannot use up the space of registered users. A full quota no longer makes the health check fail: it answers `"storage":"low"`.
- **ROB-33:** the dashboard works when the stored totals are wrong, says so, and computes its figures from one snapshot.
- **ROB-36:** two installers or migrations at the same time wait for each other.
- **SEC-44:** `tools/seed.php` asks for confirmation, stops if the database has accounts that it did not create, and gives the sample accounts a random password.
- **SEC-49:** the log no longer keeps the text of the mail server's rejections, which often repeats the address. Recipients are identified with the `OPNG_HASH_KEY` hash.
- **SEC-50:** the SMTP user and password are never sent without encryption, except to the same machine. `OPNG_MAIL_SMTP_VERIFY_PEER`, which had no effect, is gone: certificates are always verified.

### Editing, search and administration
- **UX-15:** when a paste, an edit or a reply is rejected (wrong CAPTCHA, expired session, a limit), the form comes back with the text, the topic and the options. Only the protection password must be typed again.
- **ROB-35:** if somebody else changed a paste meanwhile, saving shows the stored version next to yours instead of overwriting it.
- **ROB-34:** texts and topics that are too long, or that are not valid UTF-8, get the exact reason. Editing no longer removes a line break at the beginning of the text.
- **UX-16:** the search leaves out the words that the database does not index, and says which. Before, a single short or common word made it find nothing, even with the exact title. If no word is left, it finds the topics that begin with the text. The administrator search and the API do the same.
- **UX-17:** in the search results of the panel, each entry links to its page and has its own delete button, and users show their ID. A dialog no longer opens while the user ID is missing. Without JavaScript the forms of the dialogs are part of the page.
- **UX-19:** every audited action has a readable name in the six languages, on both audit pages. The action filter is a list, and a username made of digits can be found.
- **UX-21:** expired API tokens are shown as expired. The write permission, which never did anything, can no longer be chosen.
- **UX-22:** the trash has pages; it stopped at 100 threads.
- **UX-26:** the searches of the panel no longer offer a previous page on the first one.
- **ROB-37:** `HEAD` requests get the same answer as `GET` instead of a 405.
- **SEC-51:** unlisted, private and protected entries and the account pages ask search engines not to list them. There is a `robots.txt` and an icon.

### Phones, accessibility and themes
- **UX-14:** no page is wider than a phone screen. The header and the long buttons wrap, and tables scroll on their own.
- **UX-18:** the code and the audit tables can be scrolled with the keyboard.
- **UX-20:** the first visit follows the light or dark theme of the system. The theme and language controls work when the browser blocks local storage. The theme no longer fades in: while it did, the text of a dark page could start dark and unreadable.
- **UX-23:** the spoken CAPTCHA is read in the language of the page. Changing the challenge no longer reloads the form.
- **UX-25:** copying works over plain HTTP. If the browser does not allow it, the code is selected and the message gives the keyboard shortcut.
- **UX-27:** the command in the sample-data dialog can be read in the light theme.
- **UX-28:** the text of the fields is larger on touch screens. An iPhone enlarged the whole page when a field was touched, and the page no longer fitted the screen.
- **PERF-21:** the highlighter is downloaded once, with the version in its address, so an update does not leave the old one in the browser cache.
- **PERF-23:** reading does not start a session. The home page, the pastes and the error pages send no cookie to visitors who do not have one, so crawlers no longer fill the session directory, which is in memory in the container.
- **HYG-22:** a class name after `new` is highlighted as a class in PHP code. The bundled highlighter had lost two characters since 1.0.0; it is now rebuilt from its package.

### Tools and diagnosis
- **OPS-02:** the doctor also checks the PHP extensions, the version of the database, the privileges of its account and the storage quota, and explains that `src/config.php` is missing instead of ending with a fatal error.
- **OPS-05:** every command-line tool answers `--help` and refuses an option that it does not know. Before, `backup_external.php --help` made a real backup and `migrate.php --help` applied the migrations.
- **SEC-52:** `tools/create_admin.php` hides what is typed before it asks for the password. An answer that arrived at once, from a script for example, was shown on the screen.
- **DOC-05:** the uninstall guide covers the database, its accounts, the backups and the keys. Following the old one left the accounts and the email addresses behind.
- **DOC-06:** `src/config.example.php` documents every setting, and the guides no longer contradict each other on versions, extensions and support.

### Deployment
- **OPS-07:** the container image starts under Docker with the documented `--read-only` and `--tmpfs` options. The unprivileged user could not write to the temporary file systems there, so the container stopped at once. Apple Container was not affected.
- **OPS-08:** the image starts whatever the permissions of the checkout that it is built from. With private files (`umask 077`), as the quick start of the website creates them, the application could not read its own configuration and the container stopped. The published images were not affected.
- **ROB-38/OPS-04:** each web server profile is the only source of the security headers, so they are no longer duplicated, and a test compares the five copies. The Apache virtual host blocks internal files by itself, without `.htaccess`. Hidden-file rules allow `/.well-known/`, which certificate renewal needs.
- **UX-24:** missing `.php` pages show the localized 404 document on Apache, Nginx and the container.
- **PERF-20:** the container image compresses CSS, JavaScript, JSON and SVG.
- **OPS-03:** `stop.sh`, `backup.sh` and `restore.sh` use the container names of `opng.env` and accept `--env FILE`; `start.sh` honours `OPNG_IMAGE` and quoted values from that file.
- **DOC-03:** the upgrade guide no longer excludes the bundled libraries from the copy.
- **OPS-06:** the code of the container image belongs to root, so the application cannot change it even without `--read-only`. The base image is pinned by digest, and the start warns when the database lacks a migration of the image.
- **HYG-20:** `tools/build_release.sh` packages the last commit and stops if there are changes that are not committed; it used to copy whatever was on the disk. The panel offers the sample data only when the tool that loads it is there.

### Continuous integration
- **CI-03:** one pipeline publishes a version: tests, classic archives, container image and, only at the end, the GitHub Release with every file. `latest` never moves backwards. Run it again from a tag to rebuild that version; it replaces the manual *Release assets* workflow.
- **CI-04:** CI builds and starts the image on `linux/amd64` and `linux/arm64`, and sends the same requests through Apache, Nginx and the container.
- **CI-05:** external actions are pinned to a commit, only the publishing jobs get write permissions, and Dependabot proposes updates: every week for the base image and every month for the rest.
- **CI-07:** every job has a time limit, and the syntax check also covers the tests.
- **HYG-18:** a new HTTP suite submits the forms exactly as visitors receive them. The accessibility check also covers a phone, the editor, the searches and the audit log.
- `tests/release_contract_test.php` compares `composer.json`, the CI matrix, the image and the guides with the platform, the version and the settings that the code declares.
- **HYG-19/HYG-21:** functions, texts and styles that nothing used are gone, `tools/build_vendor.sh` rebuilds the bundled libraries, and the recovery pages no longer choose a translation by comparing English sentences.

## Version 1.4.0 (2026-12-05)

### Maintenance and hardening
- Password-reset links are now built only from `OPNG_PUBLIC_URL`; the request Host must match it or an exact `OPNG_TRUSTED_HOSTS` entry, closing Host-header injection. Recovery mail is disabled when the URL is missing.
- `tools/doctor.php --strict` now fails when `OPNG_HASH_KEY` is missing, so production checks require keyed audit and rate-limit identifiers.
- Web requests force `display_errors=0` at runtime and the Apache mod_php profiles disable it; CLI tools keep their configured value.
- `deploy/php/opng.ini` now sets `max_execution_time=60`; the backup endpoint raises its own limit with `set_time_limit()`.
- Creating an API token now requires the current password and, when enrolled, an MFA code, matching revocation.
- Protected-thread unlock attempts are rate limited per thread root and client IP, so replies share one budget.
- The Apple Container image runs as `www-data` (`USER` in the Containerfile); the entrypoint rejects root, so supervisord, Nginx and PHP-FPM are unprivileged and `container logs` keeps working. `start.sh` hands the root-owned `opng-backups` volume to `www-data` before starting the app.
- Added `/api/v2/` with cursor pagination (`meta.next_cursor`) and explicit rejection of `offset`; `/api/v1/` keeps its offset contract for compatibility.
- The release workflow now runs the full reusable CI suite (`.github/workflows/ci-tests.yml`) before building or publishing artifacts.
- Added migration `0010_users_reset_token_index` and `idx_users_reset_token` so password-reset lookups no longer scan the `users` table. The canonical schema and the installer create the index idempotently.
- CI now runs `tests/database_timeout_test.php`, `tests/lock_order_test.php` and `tests/distribution_inventory_test.sh`.
- The admin backup warning now states that password-reset tokens are exported as NULL and must be reissued, matching the dump behavior.
- Documentation standardizes `tools/install.php` as the installer entry point and documents the version-specific PHP-FPM socket in the Nginx example.

## Version 1.3.0 (2026-11-30)

### Security and access control
- **S01/S02:** the read-only API withholds protected paste bodies from valid tokens and reports the detail as not found; trash actions are authorized against the thread root instead of the selected reply.
- **H01:** protected-thread unlocks belong to the authenticated identity and are cleared on sign-in and on identity revocation.
- **MFA:** enrollment and confirmation are bound to the account state, recovery codes are one-time, and classic installs load `config.php` before the MFA key is read. The enrollment and security pages show a locally generated QR code and present the secret, `otpauth` URI and recovery codes in a readable layout.
- New sessions use a cookie-safe 5-bit session-ID alphabet (48 characters, 240 bits); existing session IDs remain valid.
- **P02:** protection passwords are hashed only after admission and outside database locks.
- Private paste access is enforced consistently for guests, authors and administrators. Unlisted roots redirect their creator to `view.php`, the page that exposes the only reachable link.

### Data integrity, backups and limits
- **D01/D02:** restores preserve empty text and binary values and validate the restored table inventory on a separate verifier instance (`OPNG_VERIFY_DB_*`).
- **P01:** dumps, encryption, S3 uploads and verification are streamed; encrypted backups use the chunked `OPNGBK2` format, and `OPNGBK1` archives remain readable.
- **P03:** the trash purge processes one thread per transaction with thread/time budgets and resumes the remaining backlog on the next run.
- **P04:** API `last_used_at` is recorded only for admitted requests, at most once per minute per token.
- Migrations run in isolation, deployment profiles harden Apache, Nginx and PHP-FPM, thread expiry keeps its UTC value on edit, trash restore is serialized with purge, and backup retention only touches generated files.

### Listing, layout and usability
- The home listing shows public entries plus the viewer's own private entries; administrators see every visibility, and unlisted entries stay hidden from everyone else. The guest private-entry notice links to the sign-in form, and the visibility/password fields have accessible inline help.
- New public, private and unlisted entries land on `view.php` with the localized success message; replies already did.
- The header is now the `</>` OPNG brand linking home, document titles use the `OPNG - ...` prefix, the redundant index heading is visually hidden, and the footer keeps the back-to-top control plus only the version link.
- Inline help icons and the creation-form quota notice and CAPTCHA frame are aligned with their labels.

### Packaging, CI and documentation
- CI publishes multi-architecture container images (linux/amd64 and linux/arm64) with SBOM/provenance attestations and portable OCI/Docker archives; a manual release-assets workflow rebuilds and attaches classic artifacts to an existing tag.
- CI fixes cover tag-safe PR container builds, the MySQL `REFERENCES` grant, PHPStan configuration, PHP 8.2/8.5, accessibility checks and SIGPIPE. Required database jobs fail instead of skipping when a fixture is unavailable, and `v*-development` pushes run the suite.
- Added `AGENTS.md` and updated the README, security, backup/restore, architecture, performance, website and deployment guides, plus the i18n catalogs and contract/integration tests.

## Version 1.2.0 (2026-11-18)

### Phase 8 — Security and UX fixes
#### 🔐 Authentication and anti-abuse
- **SEC-18:** the login page hides *Forgot your password?* when the reset flow is unavailable (`OPNG_DEV_RESET` simulation off), so it no longer advertises a flow that ends in an "unavailable" page.
- **SEC-19:** guest paste creation and password-reset requests now record the rate limit **before** validating the CAPTCHA. The image is the default challenge; the accessible arithmetic challenge requires an explicit opt-in through `auth/captcha.php?mode=text`, is rate-limited separately, and each challenge allows three attempts before it is discarded. The image endpoint reuses the current challenge unless the refresh control requests a new code, so the attempt budget applies across form reloads. A failed login CAPTCHA also counts as a failed authentication attempt. The refresh control is centered below the challenge in both image and text modes. The text alternative remains inherently automatable, so the finding is marked **partially resolved**: the rate limit and attempt budget are the effective controls.
- **SEC-20:** `db_connect()` now fails closed when the session cannot be validated against the database: it drops the authenticated identity with `session_forget_account()` instead of keeping stale privileges. Public pages keep working.
- **SEC-22:** audit log IP hashes now use `client_ip()`, so they honour `OPNG_TRUSTED_PROXIES` and match the rate-limit address behind a proxy.

#### 🛠️ Operations and hardening
- **SEC-23:** `tools/create_admin.php` rejects `--password=` unless `--allow-argv-password` is explicit; the environment variable and hidden prompt remain the recommended paths. `--print-sql` now warns on stderr that its output contains a reusable password hash.
- **SEC-24:** added `form-action 'self'` to the CSP and the `Permissions-Policy`, `Cross-Origin-Opener-Policy: same-origin` and `Cross-Origin-Resource-Policy: same-origin` headers in PHP, the Apache configurations, both Nginx examples and `healthz.php`.
- **UX-11:** an explicit `?sort=date` without `?order=` now defaults to descending order, matching the default listing; other columns still default to ascending.
- The `+` create-entry control now uses a color-inheriting text glyph instead of an emoji, so it keeps the action colors' contrast in both themes.
- The admin entry delete trigger and its help text now sit beside *Search entries* in the Manage Entries search form.
- Updated the README, security guide, classic and container install guides, i18n catalogs and contract tests for the new behaviour.

### Phase 9 — Transactional integrity and concurrency
#### 🔒 Lock order and transactions
- **ROB-15:** all write flows now follow one documented order: `storage_counters → users → entries`. `submit.php`, `update.php`, `drop_id.php`, `user_action.php` and `empty.php` lock the global counter first; `update.php` and `drop_id.php` re-read the entry with `FOR UPDATE` after locking its owner. Administrator rows are locked with `ORDER BY id`.
- **ROB-16:** `admin/empty.php` deletes entries in batches of 1,000 (`DELETE ... ORDER BY id LIMIT 1000`) inside one transaction while holding the global counter, so the operation stays atomic without one table-wide statement.
- **ROB-20:** administrative audit events are written after `commit()`. `audit_log_prune()` deletes one bounded batch (`ORDER BY id LIMIT 1000`) and `audit_log_prune_all()` drains the backlog from `tools/audit_prune.php`, keeping opportunistic pruning outside business transactions.
- Added [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) with the lock order, transaction boundaries, audit retention and migration rules. Added `tests/lock_order_test.php` and `tests/lock_order_integration_test.php`.

#### 🧱 Schema and connection robustness
- **ROB-17:** the reset form now accepts only the short-lived token already exchanged in the session; a token posted by a legacy form is rejected instead of being stored before validation.
- **ROB-18:** `schema_split_sql()` now respects single/double-quoted strings, backtick identifiers, line comments and block comments, so a semicolon inside a literal or identifier no longer splits a migration. Migration `0004_entry_threads.sql` checks `information_schema` before adding each column, index and foreign key, so an interrupted run can be replayed safely.
- **ROB-19:** `db_connect()` applies `MYSQLI_OPT_CONNECT_TIMEOUT` from `OPNG_DB_CONNECT_TIMEOUT` (default 5 seconds) and an optional `OPNG_DB_READ_TIMEOUT`, preventing a down database from exhausting PHP-FPM workers.
- Added `tests/database_timeout_test.php`, extended `tests/migration_system_test.php`, `tests/audit_log_test.php`, `tests/password_reset_security_test.php` and `tests/thread_integration_test.php`, and wired the new concurrency test into both CI database jobs.

### Phase 10 — Rendering, storage and query efficiency
#### ⚡ Storage and listing
- **PERF-10:** account quota checks read the denormalized `users.used_bytes` counter instead of running `SUM(OCTET_LENGTH(text))` over the account's entries on every create or edit. The counter is updated in the same transaction as the write, and `tools/recount_storage.php` can rebuild it.
- **PERF-11:** a successful registration invalidates the dashboard cache, so the user total is not stale for up to the five-minute TTL.
- **PERF-12:** `entries.author_label` stores the displayed author (username or `Guest`) and `idx_entries_author (author_label, id)` serves `?sort=author` without joining `users` or filesorting. The label is written on insert/edit, backfilled by migration `0006_entry_author_label`, and reset to `Guest` when an account is preserved after deletion.
- **PERF-17:** `storage_counters.used_entries` joins the existing global byte counter, so the dashboard reads total pastes and paste bytes in O(1) instead of scanning `entries`. The authoritative query remains as a recovery fallback when the counter row is missing, and `tools/metrics_refresh.php` warms the cache from cron.
- Migration `0005_storage_counters` adds `users.used_bytes` and `storage_counters.used_entries` and backfills both. Both new migrations are idempotent.
- `tools/seed.php` now writes `author_label` and reconciles every counter after its direct inserts.

#### 🧵 History and i18n
- **PERF-13:** `thread_page_query()` builds the history SQL as `UNION ALL` of the `root_id` branch and the legacy-root branch (`id = ? AND (root_id IS NULL OR root_id <> ?)`). Each branch uses its own index instead of an index-merge plan, while preserving roots with `root_id = NULL` and excluding the normal case so no row is duplicated. The page also exposes a `guest` flag from `user_id`, so the history keeps rendering the translatable **Guest** label instead of the raw `author_label`.
- **PERF-14:** the server-side translator temporarily replaces `<pre>` and `<textarea>` payloads before the `DOMDocument` pass and restores them afterwards, so translating a page no longer parses or serializes a 1 MiB paste. The protected-block scanner locates the closing tag with `stripos()` instead of a lazy-dot pattern over the payload.

#### 🎨 Frontend behaviour
- **PERF-15 / UX-13:** pastes up to 200 KiB keep automatic syntax highlighting; larger pastes show a translated notice and a **Highlight** button with progress and error states, giving the browser a frame to paint before highlight.js runs.
- The manual **Highlight** control only appears when it is usable: a global `[hidden]` rule stops the base `button { display: inline-block }` style from overriding the HTML attribute, and the button is hidden again after highlighting a large paste.
- **PERF-16:** `dark-mode.js` reuses the catalog already fetched by `language.js` through `window.opngLanguageCatalog` and the `languageChanged` event, removing a duplicate request.
- **UX-12:** the line-number notice now states that numbers are hidden above 5,000 lines to keep the page responsive.
- The paste length meter debounces input measurement with a 120 ms timer, keeping typing responsive for 1 MiB pastes.
- `language.js` now exposes the loaded catalog and dispatches a `CustomEvent` with `lang`/`catalog` details, and the new highlight strings were added to all six catalogs.

#### 🧪 Tests and docs
- **HYG-15:** `tests/performance_query_plan_test.php` now EXPLAINs the exact `thread_page_query()` SQL and covers the `author` listing index; it also checks that the quota and dashboard lookups are primary-key reads instead of aggregates.
- Added `tests/storage_counters_integration_test.php` (disposable database: recount, signed deltas, clamping and bulk reset) and wired it into both CI database jobs.
- Added `tools/benchmark_queries.php` and [`docs/PERFORMANCE.md`](docs/PERFORMANCE.md) with reproducible before/after measurements for PERF-10/12/13/14/17 and the manual browser procedure for PERF-15.
- Extended `tests/search_pagination_test.php`, `tests/thread_integration_test.php`, `tests/database_install_test.php`, `tests/migration_system_test.php`, `tests/i18n_test.php`, `tests/global_quota_test.php`, `tests/frontend_contract_test.php`, `tests/lock_order_test.php` and `tests/thread_test.php`.
- Added a guest-flag assertion to `tests/thread_integration_test.php` so the history keeps its translated guest author label.
- Updated `README.md`, `docs/ARCHITECTURE.md`, `docs/UPGRADING.md` and `docs/BACKUP-RESTORE.md` with the counters, author label, thread query, upgrade migrations and reconciliation commands.

### Phase 11 — Operational robustness and backups
#### 💾 Backup format
- **ROB-21:** the shared dump now groups rows into bounded multi-row `INSERT` statements (`OPNG_BACKUP_BATCH_ROWS = 200`, `OPNG_BACKUP_BATCH_BYTES = 1 MiB`) instead of one statement per row. The dump is smaller and restores faster, and a failure inside the read-only snapshot is rolled back before the exception is rethrown. The byte/time limits and the portable format are unchanged.
- `docs/BACKUP-RESTORE.md` documents the batching, the internal rollback and when a native `mysqldump --single-transaction --quick` is preferable for very large databases.

#### 🔐 Administrative confirmations and monitoring
- **ROB-22:** `reauthenticate_user()` returns a `ReauthResult` enum (`Allowed`, `InvalidPassword`, `RateLimited`, `Unavailable`). Infrastructure failures return `Unavailable`, which all four callers map to `error_service_unavailable` (503) through `reauth_error_key()`; wrong passwords and rate limits keep `error_reauth` (403). The failure is also logged.
- **SEC-26:** `/healthz.php` returns only `{"status":"ok"}` by default. The schema version is included only when the request sends `OPNG_HEALTHZ_DETAIL_TOKEN` as an `Authorization: Bearer` token, compared with `hash_equals()`. The container healthcheck and public monitoring keep working without the token.
- Added `tests/write_concurrency_integration_test.php` and extended `tests/sql_backup_test.php`, `tests/backup_restore_test.php`, `tests/reauth_test.php` and `tests/health_endpoint_test.php` for the new contracts.

### Phase 12 — Hygiene, CI and documentation
- **HYG-12:** added `src/includes/requirements.php` as the single source of truth for the supported PHP patch range, mirroring `composer.json`. `tools/doctor.php` now reports a `php_version` check, and `docs/INSTALL-CLASSIC.md` lists the real patch floors instead of a bare "8.2 or newer".
- **HYG-13:** PHPStan runs at **level 6** for `src/` and `tools/` with `reportUnmatchedIgnoredErrors: true`. All missing iterable/return types were fixed instead of adding ignores, and the CI step and contributor docs were renamed accordingly.
- **HYG-14:** added a behavioural concurrency test for the write paths: quota race, concurrent edits, double delete and a role change. It opens two connections, fails on a deadlock or lost update, and is wired into both CI database jobs.
- `docs/ARCHITECTURE.md` lists the new lock-order and write-concurrency coverage; `docs/SECURITY.md` documents the 503 mapping and the health-check detail token.

### Phase 13 — New features (10.1–10.8)
#### 📧 Account recovery (10.1)
- Added a pluggable mail layer (`includes/mailer.php`) with a native SMTP client (STARTTLS/implicit TLS and AUTH LOGIN/PLAIN), PHP `mail()` for local `sendmail`, and a `log` transport for development. No Composer dependency.
- Added localized reset templates (`includes/mail_templates.php`), absolute links via `OPNG_PUBLIC_URL`, audit events for requests/deliveries and a doctor check for the selected transport. The login page only advertises *Forgot your password?* when the transport validates and can deliver; the loopback-only `OPNG_DEV_RESET` simulation remains available for development.
- Reset tokens remain SHA-256 hashed, single-use and short-lived.

#### 🔐 Administrator MFA (10.2)
- Added RFC 6238 TOTP enrollment and challenges (`includes/mfa.php`, `auth/mfa.php`, `auth/mfa_enroll.php`, `auth/security.php`). The lowest-id administrator must enroll on the next login; other administrators may enroll voluntarily.
- TOTP secrets are encrypted with AES-256-GCM under `OPNG_MFA_KEY`; recovery codes are one-time, 80-bit values stored as SHA-256 hashes. Enrollment, disable and recovery-code replacement run in transactions.
- Destructive administrator actions now require the password **and** an MFA code/recovery code when MFA is enabled. The doctor fails while MFA is active without a valid key.

#### 🗑️ Trash and retention (10.3)
- Deleting a paste now moves the whole thread (root and replies) to the trash; restoring brings the whole thread back. Storage and quota counters stay charged until the physical purge.
- Added author trash (`auth/trash.php`) and administrator trash (`admin/trash.php`) with restore and immediate purge. The purge refuses live rows and keeps the `storage_counters → users → entries` lock order.
- Added `tools/trash_purge.php` and `OPNG_TRASH_RETENTION_DAYS` (default 7) for scheduled purges with structured audit events.

#### 🔑 Read-only API and tokens (10.4)
- Added personal token management (`auth/tokens.php`) and administrator review/revocation (`admin/tokens.php`). Tokens use `read`/`write` scopes, optional expiry and are stored only as SHA-256 hashes.
- Added the read-only `src/api/v1/` router: `GET /api/v1/me`, `GET /api/v1/entries` (optional `?topic=`), `GET /api/v1/entries/{id}`. Bearer authentication, scope checks, per-token rate limits and the public visibility filter are enforced; private/unlisted entries are never returned.
- Added the API front-controller rewrite and documented the `.htaccess` requirement.

#### 👁️ Visibility, expiry and protection (10.5)
- Added `public`, `unlisted` and `private` visibility, absolute expiry presets and Argon2id password protection (`includes/entry_access.php`, `src/unlock.php`).
- Replies inherit the parent's visibility, expiry and protection hash, and reject replies to threads the account cannot view. Editing a thread root propagates access fields to the whole thread.
- The public listing excludes deleted, expired and non-public rows; administrators retain access for moderation.

#### 🧾 Observability (10.6)
- Added `admin/audit.php` with action/actor/date filters plus a rate-limit and quota observability panel.
- Added structured JSON logging with request IDs (`includes/logging.php`) and the `X-Request-ID` response header. API, backup and error paths log structured events.

#### 💾 External backups (10.7)
- Added `admin/external_backup.php`, `admin/external_backup_action.php` and `tools/backup_external.php`: local mounted-directory or S3-compatible targets with native SigV4 signing, SHA-256 checksums, configurable retention, optional local AES-256-GCM encryption and disposable-schema restore verification.
- Extended `tools/doctor.php` with mail, MFA and external-backup checks.

#### ⚡ Progressive highlighting and editor (10.8)
- Added a syntax-highlighting Web Worker (`src/assets/js/highlight-worker.js`) with an automatic main-thread fallback, and virtualized line numbers above 1,000 lines (`src/assets/js/line-gutter.js`).
- Added `worker-src 'self'` to the PHP, Apache and Nginx CSPs; reduced-motion handling and the global `[hidden]` rule remain in place.

#### 🧪 Tests, schema and docs
- Added migrations `0007_admin_mfa`, `0008_entry_retention` and `0009_api_tokens` (idempotent, `information_schema` guarded) and updated `database/schema.sql`.
- Added `tests/mfa_test.php`, `tests/entry_visibility_test.php`, `tests/external_backup_test.php`, `tests/api_contract_test.php`, `tests/frontend_phase13_test.php`, `tests/trash_integration_test.php` and `tests/api_token_integration_test.php`; extended the doctor, password-reset, session, audit, quota, schema-drift, migration and query-plan tests.
- Added 153 translation keys to all six catalogs (now 440 keys each) and updated the README, architecture, security, backup/restore and upgrade guides.

### Remaining audit closure (SEC-21, SEC-25, SEC-15, PERF-08, ROB-10, ROB-13, UX-08, UX-10, HYG-08, HYG-09)
#### 🔐 Identifier hashing (SEC-21)
- Added `includes/hashing.php`: audit targets, client IPs and rate-limit keys use HMAC-SHA-256 when `OPNG_HASH_KEY` is configured (32+ raw bytes or base64). The unkeyed SHA-256 fallback keeps existing rows and development installs working; the doctor fails on invalid key material and warns while the key is missing.

#### 🐳 Container migration warning (SEC-25)
- The Apple Container entrypoint logs a warning when `OPNG_AUTO_MIGRATE=1` is used without `OPNG_INSTALL_DB_USER`/`OPNG_INSTALL_DB_PASS`, so operators know the runtime account keeps DDL. A contract test covers the warning and the docs describe the two-account flow.

#### 💾 Backup redaction (SEC-15)
- `sql_backup_dump()` exports `reset_token` and `reset_token_expires` as `NULL`; a restored database never keeps a pending reset link alive. The download remains CSRF-protected, reauthenticated and served with `no-store`, and external backups can still be encrypted.

#### 🧹 Dead code and cursor cleanup (PERF-08, ROB-10, HYG-09)
- Removed the legacy listing-cursor fallback, the `date IS NULL` cursor branches, the redundant `src/database.php` wrapper and other dead compatibility paths. `database_connect()` now lives in `src/includes/db.php`; old cursors are rejected and users restart pagination.

#### 🛑 Custom error documents (ROB-13)
- Added `src/404.php` and `src/500.php`, localized in all six catalogs and wired through Apache `ErrorDocument` and container Nginx `error_page`. The pages use the shared layout, set the correct status and never expose exception details.

#### ♿ Icons and reading comfort (UX-08, UX-10)
- Header and delete actions use decorative inline SVG icons (`includes/icons.php`) with the existing accessible labels; theme labels no longer contain emoji and the toggle swaps icons through CSS.
- Added `@media print` styles and a three-step code font-size control that persists a CSS class in `localStorage` without inline styles or CSP exceptions.

#### 🧱 Bootstrap and autoloader (HYG-08)
- Added `src/bootstrap.php`: it registers a lightweight `Opng\` class autoloader (`src/classes/`) and loads the foundation libraries once. Web entry points now require the bootstrap instead of repeating the same fragile require list; domain modules stay explicit.

#### 🧪 Tests and docs
- Added `tests/hashing_test.php`, `tests/bootstrap_test.php` and `tests/error_pages_test.php`; extended the doctor, audit, backup, pagination, frontend and container contract tests and wired the new tests into CI.
- Added `OPNG_HASH_KEY` to the example configuration and container environment, and updated the README, SECURITY, ARCHITECTURE, BACKUP-RESTORE, APPLE-CONTAINER and UPGRADING guides.

## Version 1.1.0 (2026-11-10)

### Phase 7 — Code hygiene
#### 🧹 Strict types and coding standard (HYG-07)
- Enabled `declare(strict_types=1)` in every file under `src/includes/`, the gradual first step recommended by the audit. Entry points and CLI tools keep their current coercion behaviour until their call sites are reviewed.
- Added `PHP_CodeSniffer` with an adapted PSR-12 ruleset (`phpcs.xml`) for `src/includes/`. The ruleset excludes the procedural-file, namespace and closing-tag rules that do not apply to shared includes, and ignores long template lines. Fixed the existing violations in the directory.
- Added `composer phpcs` and a dedicated `style` CI job. New includes must pass the ruleset; other directories will be added as they are cleaned up.

#### 🌐 Comment language consistency (HYG-10)
- Translated the remaining Spanish code comments in `src/` and `tools/` to English, keeping user-facing strings in the six i18n catalogs and Spanish documentation unchanged.
- Removed stale `(v0.8)` and historical-fix prefixes that added no value to current readers. Seeded paste samples keep their original language because they are content, not comments.

#### 🐛 Paste view and history fixes
- The reply editor starts with the parent paste text, so replying keeps the original content instead of opening an empty textarea.
- The owner's delete button now opens a centred floating dialog with the current-password reauthentication field, the confirmation checkbox and Cancel/Delete actions. The confirmation always starts unchecked, the dialog closes on Escape or Cancel, closing clears the password and unchecks the confirmation again, and the server-side checks remain the only authority.
- History also matches the thread root by primary key, so legacy or seeded roots with `root_id = NULL` no longer disappear from their own thread. The seeder now stores `root_id = id` and `depth = 0`, and the integration suite covers a `NULL`-rooted legacy entry.

#### 🛠️ Admin panel
- Entry deletion, role changes, user deletion, sample-data instructions, backup download, emptying the database and deleting the database now use compact action buttons that open centred native `<dialog>` modals. Passwords and confirmation checkboxes start empty and unchecked, and reopening a dialog never restores a previous confirmation.
- The Manage Users form now has independent role-change and account-deletion forms, so each POST carries only its own password, confirmation and paste-handling option.
- Database actions are arranged as a responsive 2×2 card grid. The audit log is a collapsible `<details>` card, so the page no longer ends with a permanently expanded table.
- Global paste storage moved into Metrics as an accessible `<progress>` bar with used/total bytes, percentage and the near-quota warning. It sits below the language and user charts and is no longer repeated as plain text above the database actions.
- Emptying the database now requires both the current password and a server-enforced `confirm_empty` checkbox, before reauthentication and before any deletion.

#### 📚 Documentation and project website
- Updated the README, backup/restore guide and security guide to describe the admin confirmation dialogs, collapsible audit log and storage progress chart.
- Added [`docs/WEBSITE.md`](docs/WEBSITE.md) and a static GitHub Pages site on the `gh-pages` branch, including refreshed screenshots.
- Refreshed the project screenshots used by the README and website.

## Version 1.0.0 (2026)

### Phase 3 — Feature Historial (F1)
#### 🧵 Thread model and migration
- Added migration `0004_entry_threads` and the canonical `database/schema.sql` columns `entries.parent_id`, `entries.root_id` and `entries.depth`. Existing rows are backfilled as roots (`root_id = id`, `depth = 0`); legacy `RE: ` topics are intentionally not linked heuristically.
- `parent_id` references `entries.id` with `ON DELETE SET NULL`, so deleting a node detaches its replies without deleting them; `root_id` is preserved so the orphaned subtree remains reachable. Added `idx_entries_parent` and `idx_entries_root` for history queries and child checks.
- Added `src/includes/thread.php`: parent lookup with optional row lock, position calculation (maximum depth 32), one-query chronological page fetch (maximum 500 nodes), ancestor derivation and tree grouping. Corrupt cycles are guarded without extra queries.
- Added `tools/link_legacy_replies.php` for reviewed migrations of legacy `RE: ` pastes: `--dry-run` lists candidates, `--apply` requires explicit `--reply`/`--parent` IDs, validates topic/date/depth, recalculates the subtree and writes `entry.link_legacy` to `audit_log`. It does not use recursive CTEs, so MySQL 5.7 remains supported.

#### ✍️ Replies and history UI
- `view.php?tab=reply` now submits a hidden `parent_id`; `submit.php` validates the ID with the shared input helpers, locks the parent inside the quota transaction, rejects missing parents and depth 33, stores `parent_id`/`root_id`/`depth`, and redirects to the new reply. The reply textarea starts empty instead of copying the parent text.
- Added the **History** tab for entries that are replies or have replies. It shows a chronological `<ol>` with topic, `<time>`, author (`Guest` when anonymous) and *Ancestor*/*Current*/*Descendant* badges, plus a semantic nested `<ul>` branch graph with connector CSS, `aria-current="page"` and no JavaScript dependency.
- Large threads show the first 500 entries, a translated “very large thread” notice, a `<details>` branch toggle and a `date, id` “Load more” cursor. Deleted parents/roots show a preserved-replies notice; links and topics are escaped.
- Added `error_thread_too_deep`, the history UI strings and both notice/toggle strings to all six catalogs (268 keys each).

#### 🧪 Tests and docs
- Added `tests/thread_test.php` (position, depth 32, grouping, cycle guard, migration/schema/UI/catalog contracts) and `tests/thread_integration_test.php` (disposable database: root → reply → nested reply, chronological history and authors, parent/root deletion, depth-32 chain, `delete_entries`/`preserve`, `DELETE FROM entries`).
- Extended `tests/database_install_test.php` (migration/columns/indexes/SET NULL FK/backfill on an upgraded legacy schema), `tests/performance_query_plan_test.php` (`idx_entries_root` plan and 500-node page) and `tests/backup_restore_test.php` (threaded rows survive a portable restore).
- Documented the feature, migration and integration tests in `README.md`; CI now runs both thread suites.

### Phase 4 — Release clásica para hosting compartido (F2)
#### 📦 Artefacto y herramientas
- Added `tools/build_release.sh`, which validates PHP syntax and builds `dist/opng-<version>-classic.zip`, `.tar.gz` and `SHA256SUMS`. The package excludes `tests/`, `.github/`, Composer/PHPStan files, screenshots, `.git/`, `src/config.php`, `tools/seed.php` and the container deployment, and always ships `src/config.example.php`.
- Added `tools/install.php` as the canonical CLI wrapper, `tools/create_admin.php` for the first administrator (`--if-empty`, `--force`, `--print-sql`, `OPNG_ADMIN_PASSWORD`) and `tools/restore.php` for checksum-verified restores. The restore tool rejects `CREATE DATABASE`/`USE` unless explicitly allowed, uses a temporary `0600` options file and supports `OPNG_MYSQL_CLIENT`.
- `database/schema.sql` now records migrations `0001_baseline` through `0004_entry_threads`, so a phpMyAdmin import produces the same recorded end state as the CLI installer. Added `tests/schema_drift_test.php`, which compares every `SHOW CREATE TABLE` from the two installation paths.
- Added `tests/release_contract_test.php`: it builds a real artifact, checks exclusions, required docs/configs and published checksums.

#### 🌐 Servidores, documentación y CI
- Added `deploy/apache/opng.conf`, `deploy/apache/htaccess` and moved the canonical Nginx example to `deploy/nginx/opng.conf`. All three deny the document root, internal PHP files and development directories, and set body-size, CSP, HSTS and cache headers.
- Added `docs/INSTALL-CLASSIC.md`, `docs/UPGRADING.md`, `docs/BACKUP-RESTORE.md` and `docs/SECURITY.md`, covering the CLI and phpMyAdmin paths, 0.9→1.0 migrations, portable backups and the production checklist.
- Added `.github/workflows/release.yml`: on `v*` tags it runs the contracts, builds the classic artifacts, installs them into MySQL 8.0, smoke-tests the health endpoint, login provisioning and backup, and publishes the zip/tarball with `SHA256SUMS`.

### Phase 5 — Apple Container (F3)
#### 🍎 Imagen y orquestación
- Added one arm64 application image (`deploy/apple-container/Containerfile`) with Nginx on port 8080, PHP-FPM on loopback, supervisord, OPcache, GD and mysqli. It keeps the document root at `/var/www/opng/src`, never bakes secrets into the image and removes `src/config.php` at build time.
- Added `entrypoint.sh` (tmpfs preparation, MariaDB wait, idempotent schema bootstrap/migrations via `OPNG_AUTO_MIGRATE`, first-admin provisioning and credential scrubbing before supervisord), `healthcheck.sh`, and host scripts `start.sh`/`stop.sh`/`backup.sh`/`restore.sh`.
- `start.sh` creates the private `opng-net` network and persistent `opng-db-data`/`opng-backups` volumes, runs MariaDB 11 without publishing 3306, starts the app read-only with tmpfs mounts, publishes only `127.0.0.1:8080` and filters `OPNG_DB_ROOT_PASSWORD` out of the application environment.
- Added `.containerignore`, `.dockerignore` and `deploy/apple-container/opng.env.example`. Real environment files and `src/config.php` are excluded from the build context.
- Added `tests/container_contract_test.php` and `.github/workflows/container.yml` (Buildx `linux/arm64`, GHCR on tags, SBOM and provenance). Documented installation, upgrades, backups, security and troubleshooting in `docs/APPLE-CONTAINER.md`.

### Phase 6 — CI y cierre de release
#### ♿ Accesibilidad, i18n y confirmaciones (UX-04…UX-09, HYG-02)
- Added `src/includes/i18n.php`: the `opng_lang` cookie (then `Accept-Language`, then English) selects the locale, sets `<html lang>` and translates the buffered layout with `DOMDocument` before the first paint. `language.js` keeps the cookie and `localStorage` in sync, prefers the server-rendered `lang`, and never overwrites elements with nested markup.
- Added a dependency-free `<time datetime>` renderer with locale-aware date formats and the raw stored value in `title`; the public listing now has an explicit empty state with a “create the first entry” link.
- Auth forms keep their inline errors, preserve safe posted values and now expose `id="form-error"`, `aria-invalid`, `aria-describedby` and `autofocus` on the first invalid field. The shared CAPTCHA accepts an error association for the same purpose.
- Paste deletion, admin entry deletion and admin user actions now require a visible, server-enforced `confirm_delete`/`confirm_action` checkbox. The JavaScript-only confirmation (`confirm.js`) was removed, so the destructive actions remain confirmed with JavaScript disabled.
- Added the `accessibility` CI job (`MySQL 8.0` + seeded data + PHP server + Playwright): `tools/a11y_check.mjs` validates rendered HTML with `html-validate` and runs axe WCAG 2.x rules on index, view, login, register and admin in English and Spanish. Serious/critical violations and HTML errors fail the job. Added `tests/i18n_test.php`, `tests/form_accessibility_test.php` and `tests/destructive_confirmation_test.php`; the classic artifact excludes the Node-based a11y tooling.
- Fixed the History tab query-string limit (`tab=history` exceeded the previous five-byte limit) and added a regression assertion.

#### 🧪 Matriz de bases de datos (HYG-03)
- Added a `database-mariadb` CI job alongside the existing MySQL 8.0 job. Both run the same legacy-schema migration, CLI installer, `database_install_test`, `backup_restore_test`, `thread_integration_test`, `schema_drift_test` and ambiguous-case guard, so `lower_case_table_names`, collation and FULLTEXT differences are exercised on both engines.
- `performance_query_plan_test.php` stays MySQL-only: its `EXPLAIN` assertions encode MySQL optimizer choices, while MariaDB legitimately chooses a full scan for the small single-user fixture. MariaDB still receives the same indexes and is checked by the schema drift test.
- Fixed `tests/backup_restore_test.php` to insert a unique `9999_backup_fixture` migration version instead of a duplicate recorded version, so the test works with the new `database/schema.sql` migration history on both engines.

## Version 0.9.0 (2026)

### Phase 1 — Integrity and error reporting
#### 🧱 Data integrity
- **Paste text is no longer trimmed on save.** `submit.php` and `update.php` now read `input_text` with `trim: false`, preserving leading indentation and trailing newlines (relevant for Python, YAML, Makefiles and copy/paste fidelity). Whitespace-only pastes are still rejected by `paste_validation_error()`.
- Added `tests/paste_text_preservation_test.php`, which covers the `http_string_parameter()` trimming contract and asserts that both save paths opt out of trimming.

#### 🧭 Error handling
- **Error redirects now use canonical i18n keys instead of free-text messages.** Added `src/includes/error_messages.php` with the `OPNG_ERROR_KEYS` allowlist plus `opng_error_key()`, `opng_error_status()`, `opng_error_text()` and `opng_error_redirect()` helpers; replaced ~95 text-based redirects across `src/` (auth, admin, index, view, submit, update, pastebin).
- `error.php` validates the incoming key against the allowlist, always renders a server-side English fallback from `assets/lang/en.json` (so the page still explains the problem without JavaScript) and returns the HTTP status associated with the key.
- `paste_validation_error()` now returns canonical keys (`error_empty_text`, `error_text_too_large`, `error_topic_required`, `error_topic_too_large`); the new keys and `error_invalid_sort` were added to all six catalogs.
- Added `tests/error_messages_test.php` to verify catalog coverage for every key, the server-side fallback, and that no legacy text-based redirect remains in `src/`.

#### 🧾 Forms and UX
- **Registration errors are shown inline** in `src/auth/register.php` instead of redirecting to `error.php`, and the form repopulates `username` and `email` (never the password) after a failed attempt.
- **Live remaining-length meter** for create/edit/reply textareas: `src/assets/js/length-meter.js` counts UTF-8 bytes, updates a small right-aligned progress bar and switches to the danger color past the 1 MiB limit. Translations added as `length_mb_remaining` / `length_meter_label` in all six catalogs.

#### 🌐 Languages
- Split the legacy `Java/C/C++` rule into **C**, **C++** and **Java**, and added **Ruby** to `src/rules.xml`, matching the README and the bundled Highlight.js build. `view.php` maps each rule to its `language-*` class and keeps a `java/c/c++` → `language-cpp` fallback for existing pastes; edit/reply selects preselect `C++` for legacy values.
- Updated `tools/seed.php` language distribution and snippets for C, C++, Java and Ruby.

### Phase 2 — Performance and scalability
#### ⚡ Listing and schema
- **Removed `COALESCE()` from listing sorts.** `entries.date` is now `DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP`, `entries.topic` is `VARCHAR(255) NOT NULL` and `entries.language` is `NOT NULL`; legacy `NULL` dates become `1970-01-01 00:00:00` during the idempotent installer migration. The public listing now uses bare `date`/`topic`/`language` columns so `idx_entries_cursor`, `idx_entries_topic` and `idx_entries_language` can serve `ORDER BY` without filesort. The migration account needs `UPDATE` for the one-time backfills.
- Extracted `build_listing_query()` so the production `WHERE`/`ORDER BY` and the query-plan test share the same SQL (M9). The performance test now refreshes statistics with `ANALYZE TABLE` after its synthetic 5,000-row load.

#### 🖥️ Admin panel
- **Dashboard metrics are cached in MySQL** (`admin_metrics_cache`, 5-minute TTL) and invalidated by entry deletion, database emptying and user-management actions.
- Entry and user result lists now use keyset cursors (`date,id` / `created_at,id`) instead of `OFFSET`; topic search uses `MATCH ... AGAINST`, while author/username/email keep substring `LIKE` matching.

#### 🎨 Rendering and assets
- **Line numbers are capped at 5,000**; longer pastes render the full code without a gutter and show a translated notice. Highlight.js is only loaded for non-Plaintext pastes.
- A single memoized `opng_asset_version()` now supplies the cache-busting version for CSS, JavaScript, vendor bundles and language catalogs instead of repeated `filemtime()` calls per asset.

#### 🔐 Rate limiting
- Rate-limit hits are recorded with a single `INSERT ... ON DUPLICATE KEY UPDATE` statement using `LAST_INSERT_ID(expr)`, reducing four queries to one (plus an opportunistic cleanup), with a read fallback for drivers that do not expose the expression value.

### Phase 3 — Abuse resistance and operations
#### 🔐 Authentication and abuse limits
- **Login now uses three persistent limits** in addition to the session counter: IP+account (5/10 min), IP-wide (30/10 min) and account-wide (10/10 min). After three failed attempts in the same session, an adaptive CAPTCHA is required before another password check, reusing the local GD CAPTCHA.
- **Guest paste creation requires the local CAPTCHA.** Authenticated accounts keep a 20/min budget while guests are limited to 5/min. Both remain keyed by the hashed client IP.
- Added a configurable **global paste-text quota** (default 10 GiB) via `OPNG_STORAGE_QUOTA_BYTES`; the admin panel shows current usage and warns from 90%. The existing per-account 100 MiB quota is unchanged.
- Rate-limit outcomes now distinguish **`Allowed`, `Limited` and `Unavailable`**. A database/table failure during login, registration, reset or paste creation returns HTTP 503 with the new `error_service_unavailable` key instead of claiming that the user made too many attempts.

#### 🧾 Audit and administrative operations
- Added the `audit_log` table (`actor_id`, `action`, `target`, `ip_hash`, `created_at`) and `audit_log_record()`. Entry deletion, database emptying, role changes, account deletion and backup downloads are recorded with a SHA-256 IP hash.
- The admin panel renders the **latest 20 audit entries** and falls back gracefully when the table has not been migrated yet.
- **Backup downloads now use a CSRF-protected POST** instead of GET, and the download itself is audited.
- The CLI installer creates `audit_log` alongside the existing tables; `tests/database_install_test.php` checks its columns.

#### 🛡️ Deployment hardening
- The shared layout, Apache `.htaccess` and Nginx example now send `frame-ancestors 'none'` and `X-Frame-Options: DENY`.
- Added `OPNG_FORCE_HTTPS=1`, which marks the session cookie `Secure` for TLS-terminating proxies without adding redirects.
- Documented the Nginx `rules.xml` denial, the `src/` document-root requirement, and the new environment variables.

#### 🧪 Tests
- Added `tests/rate_limit_result_test.php`, `tests/global_quota_test.php` and `tests/audit_log_test.php`; extended session, frontend-contract and database-install coverage for forced HTTPS, frame headers, backup POST/CSRF, the audit log and the new rate-limit outcomes.

### Phase 4 — Deployment robustness
#### 🧱 Installer and schema migration
- **Legacy `users` tables are migrated idempotently.** The CLI installer now adds missing `role`, `reset_token`, `reset_token_expires` and `created_at` columns, validates `password_hash`, the primary key and the unique `username`/`email` indexes, and stops with an actionable message when a core column cannot be migrated safely.
- **`entries` is validated and normalized.** The installer converts the table to InnoDB and `utf8mb4_unicode_ci` when needed, adds a missing `user_id`, checks `id`, the primary key and the required columns, and prints a migration report listing every change.
- The CI legacy fixture now omits the user role/reset columns and uses a MyISAM/latin1 `Entries` table, so the migration path is exercised end to end.

#### 🛡️ Shared guards and backup limits
- Added `src/includes/admin_guard.php` with `require_authenticated_user()` and `require_admin()`; the admin scripts now share one authorization path instead of repeating session/role checks. Owner entry deletion uses the authenticated guard.
- Admin backups are bounded by `OPNG_BACKUP_MAX_SECONDS` (default 300) and `OPNG_BACKUP_MAX_BYTES` (default 512 MiB). The new `error_backup_limit` key explains how to raise the limits.

#### 📦 Dependencies and credentials
- `composer.json` now declares `ext-dom` and `ext-ctype`, matching the runtime requirements already documented in the README.
- Documented that deployed installations must use a unique, non-empty runtime password, must not reuse the development example credentials, and should rotate any credential that was committed or shared.

#### 🧪 Tests and docs
- Extended `tests/database_install_test.php` and `tests/frontend_contract_test.php` for the user/entries migration, shared guards, backup limits and Composer extensions; added `error_backup_limit` to all six catalogs.
- Updated `README.md`, `CONTRIBUTING.md` and `src/config.example.php` with the migration behavior, extension requirements, backup limits and credential guidance.

### Phase 5 — UX and accessibility
#### 🔑 Account security
- **Added `src/auth/change_password.php`.** Signed-in accounts can rotate their password with the current password, the new password and a confirmation. The page uses CSRF validation, a persistent 5/10-minute rate limit, the shared 12–72 byte password policy, `session_regenerate_id(true)` after success and invalidates any pending reset token.
- The account navigation now links to the change-password page for both regular users and administrators.

#### ♿ Accessibility and headings
- Added a **skip-to-content link** as the first body element and exposed `#Content` as a focusable `<main>` landmark.
- The header now renders the site name (`title_index`) instead of duplicating the page title; each page has a single content `h1` (index, create, view topic, auth, error and admin pages) and section headings were demoted accordingly.
- The language selector no longer overrides its translated label with a fixed `aria-label`; each option now exposes a flag plus the native language name (for example `🇬🇧 English`) and its `lang` attribute.
- Search help is an accessible disclosure: `aria-expanded`/`aria-controls` with a click/touch toggle, outside-click dismissal and Escape support, in addition to hover/focus.

#### 🧪 Tests and docs
- Added `tests/change_password_test.php`; extended `tests/frontend_contract_test.php` (skip link, headings, language selector, search-help disclosure, change-password contracts) and `tests/input_validation_test.php` (11-byte rejection).
- Added nine keys to all six catalogs (230 keys each) and documented the new password flow and accessibility behavior in `README.md`.

### Phase 6 — Version close-out
#### 🏷️ Versioning
- **Centralized the application version.** `src/includes/version.php` defines `OPNG_VERSION` (currently `0.9.0`); the shared footer renders it instead of a hard-coded `v0.8`, and `README.md` points to the same constant.
- Consolidated the five audit phase entries under a single `## Version 0.9.0 (2026)` release heading.

#### 🛡️ Deployment review
- Rechecked `src/.htaccess` and `deploy/nginx.example.conf`: both keep `frame-ancestors 'none'`, `X-Frame-Options: DENY`, the `rules.xml`/`config*.php`/`database.php` denials and the `src/` document-root guidance, while the session cookie honours `OPNG_FORCE_HTTPS=1` without redirects.

#### 🎨 Theme and header controls
- Header chips (home, theme, language, account and logout) now use dedicated `--control-*` tokens: light mode gets a white surface, a stronger border and a subtle shadow instead of blending into the page, while dark mode keeps its existing surfaces.
- Replaced the native language-select arrow with a centered custom triangle and removed the browser's default select chrome, so the flag and language name stay aligned.
- Search and "create entry" actions now use `--action-*` tokens: a tonal light chip in light mode and the filled accent in dark mode, making the theme switch visibly change their appearance.

## Version 0.8 (2026)
### 🛠️ Administration and database recovery
- Reorganized the admin panel around entry management, user management and database actions; added parameterized search with ID selection, role updates, and guarded account deletion with a choice to anonymize or delete associated pastes.
- Added an administrator-only SQL backup download using a read-only consistent snapshot and safe value serialization. The UI warns that dumps contain password hashes/reset tokens and that restore replaces tables; complete database deletion remains a manual MAMP operation so the web runtime needs no `DROP` privilege.
- Added admin metrics for total pastes/users, language distribution, the five most active users plus the remainder, and the total byte size of paste text.
- Added a first database-action button that opens administrator-only CLI seeder instructions, including its fixture cleanup scope and known development password; the seeder remains inaccessible through HTTP.
- Added responsive admin controls with role radio buttons, search/action separators and reduced login autofill on the numeric account-ID field; added deletion confirmation, translations in all six locales, SQL serialization regression coverage and documented backup/restore handling.

### ⚡ Performance and scalability — Phase 3
- Replaced wildcard topic scans with a bounded, sanitized FULLTEXT query; installer now adds topic, cursor-ordering and owner indexes.
- Replaced numbered OFFSET pagination and per-request COUNT(*) with stable date/ID keyset cursors and a 51-row window.
- Added a concurrency-safe 100 MiB cumulative content quota for normal accounts; admins and guest pastes are exempt, and over-quota content is never deleted.
- Versioned and browser-cached translation catalogs; documented the search semantics, quota, and schema-upgrade procedure.
- Added regression coverage for search normalization, bidirectional cursors, quota boundaries, paste permissions, controlled database-connection failures, frontend contracts, and indexed EXPLAIN plans on a synthetic 5,000-row MySQL dataset.

### 🎨 UX, accessibility and CSP — Phase 2
- Vendored a local Highlight.js 11.12.0 bundle limited to the supported languages, with its BSD-3-Clause license. Paste code is highlighted only after HTML escaping; copy uses the Clipboard API with visible, translated success/error feedback.
- Authentication and error pages now use the shared layout and six-language catalogs. Added associated labels, accessible names, password guidance, translated server messages and correct document language updates.
- Logout now requires a CSRF-protected POST and expires the session cookie. Destructive confirmations use external event listeners; removed inline handlers/styles and `unsafe-inline` from Apache/Nginx CSPs, including static and CAPTCHA locations.
- Improved view/navigation semantics, current-page state, focus visibility, responsive table scrolling and code line-number accessibility. Standardized redirect-after-POST feedback for reset requests and successful password changes.

### 🔐 Security and robustness — Phase 1
- The schema installer is CLI-only, requires a pre-created database, and uses separate `OPNG_INSTALL_DB_*` credentials. Runtime defaults now target a dedicated DML-only account; migration rights can be revoked after installation.
- The installer creates lowercase table names, safely renames only unambiguous legacy case variants, and stops on ambiguous schemas. Existing `entries.text` is widened to `MEDIUMTEXT` without deleting rows.
- Replaced `TRUNCATE` with `DELETE` in the admin empty action so the runtime account does not need `DROP`; added Linux/MySQL CI coverage for case-sensitive migration, data preservation, input limits, and DML-only runtime privileges.
- Nginx's example redirects HTTP to TLS, blocks web execution of the installer, sets PHP's HTTPS state at TLS termination, and documents HSTS and request-size limits. Session cookies no longer trust arbitrary `X-Forwarded-Proto`.
- Added server-side limits of 1 MiB per paste and 255 bytes per topic, plus a 12–72-byte password policy for registration and reset. Critical auth and paste routes now validate scalar inputs and handle database exceptions without reporting success on failed writes.
- Large pastes use constant-memory line counting and a bounded editor height instead of allocating one array element per line.
- Composer and CI now target the documented patched PHP release branches (8.2–8.5).

### 🔐 Security — password reset hardening
- **Disabled public password-reset requests by default.** Until real email delivery is configured, a simulated reset link is shown only when `OPNG_DEV_RESET=1` and both the request host and remote address are loopback/local.
- Reset tokens are now stored as SHA-256 hashes, expire after 10 minutes, and are consumed by a single conditional password update. The local simulation displays a one-time link only; it never exposes or recovers a plaintext password.
- Added independent hourly limits for reset requests by client IP and account. Rate-limit storage/query failures now deny the action and are logged instead of silently bypassing the limit.
- Added regression tests for default-off behavior, local-only request checks and token hashing, and wired them into CI.

### 🌐 Internationalization
- **Admin panel translations:** new i18n keys (`admin_title`, `admin_db_actions`, `empty_pastes`, `admin_manage_entries`, `id_to_remove`, `drop_entry`, `drop_confirm`) added to all language files (en, es, de, fr, pt, zh) and wired into the admin panel markup with `data-i18n` (panel title, database actions legend/button, manage entries legend, ID label, drop button). The drop confirmation dialog now reads the translated message instead of a hardcoded string.

### 🎨 Design refinements
- **Index:** removed the redundant "List of Entries" heading (the header now owns the page title).
- **Index:** the "Create New Entry" button is now right-aligned.
- **Pagination:** restyled as pill-shaped chips (navigation links + current page).
- **Header:** theme toggle and language selector kept on the same line; auth buttons (Login/Register/Logout) as right-aligned chips; new admin chip (when the logged-in user is admin) linking to the admin panel.
- **Index:** "Create New Entry" button now left-aligned; search form made smaller and right-aligned; theme toggle and language selector kept in line with the title, aligned right.
- **Index:** list toolbar row with "Create" (left) + pagination (center) + search form (right); added "Back to top" link.
- **View:** stacked the view/edit/reply boxes vertically (`.container` column) so the code/edit/reply text fields get full width instead of squeezed side-by-side columns.
- **View:** converted the three boxes into tabs (Ver / Editar / Responder) via `?tab=` (with `can_edit` guard for the Edit tab).

### 🔐 Runtime and deployment hardening
- Composer enforces PHP patch floors of 8.2.35 / 8.3.36 / 8.4.27 / 8.5.12. The README links to the PHP supported-versions policy and the NVD records used to set these floors; it makes no unverified exploitation-status claims.
- OPNG does not use file uploads or session upload progress. Apache disables upload progress in the shipped `.htaccess`; the Nginx/PHP-FPM example documents the equivalent as optional hardening, without attributing it to an unverified advisory.
- Added a production deployment checklist covering the actual HTTP PHP SAPI, TLS, database privilege separation, installer access, backups, logs, request limits and smoke tests.
- Shipped hardened `src/.htaccess` for Apache:
    - Blocks direct HTTP access to `config.php`, `database.php` and `rules.xml`.
    - Disables `session.upload_progress` automatically under mod_php.
- Documented verification against the actual HTTP PHP SAPI and optional upload-progress hardening for PHP-FPM.
- Added a server-admin migration checklist covering branch v0.8 work in the security audit report (`opng_audit_0.7.md`).
### 🔒 Security — Application fixes (Phase 1 of the audit)
- **`admin/empty.php` rewritten** (critical, fixes S1/S2/R1):
    - Replaced the fragile `require_once('login.php')` guard with an explicit admin role check (`$_SESSION['role'] === 'admin'`).
    - Replaced the destructive `DROP DATABASE` with `TRUNCATE TABLE entries` — "Empty Database" now only removes pastes and **preserves user accounts**.
    - Added CSRF verification on the POST action and unified the response pattern (redirect with `?msg=`).
    - DB errors are now logged via `error_log()` and shown generically to the user (no more schema/driver leaks in this script).
- **XSS hardening in `view.php`** (fixes S3 / double-escaping):
    - `submit.php` now stores the paste text and topic **raw**; `view.php` applies `htmlspecialchars(…, ENT_QUOTES, 'UTF-8')` on output (code block and edit textarea).
    - This is the correct escape-at-output strategy: highlight.js keeps working (it reads the decoded `textContent`) and the content is no longer re-escaped on every "Reply".
- **`submit.php` — guaranteed `NULL` for guest pastes** (fix R3): the INSERT now binds `user_id` explicitly (`VALUES (?, NULL, …)` for guests) instead of relying on driver behavior for `null` bound as an integer.
- **`exit` added after every redirect** (fix R5): `admin/drop_id.php` returned HTML after `header("Location: …")`.
- **`auth/login.php` reordered** (fix H3/U5): authentication failures now redirect *before* any HTML output (previously the `header()` was called inside the `<body>`, triggering "headers already sent" and hiding the error). Also removed the double encoding (`urlencode(htmlspecialchars(…))` → `urlencode(…)`).
### 🔧 Infrastructure & UX refactor (Phase 2 of the audit)
- **New `src/includes/` layer — shared logic now lives in one place:**
    - `db.php` — `db_connect()` opens the MySQL connection **without running any DDL** (previous behavior migrated the schema on every request; fixes P1/P3).
    - `csrf.php` — centralized CSRF token generation (`csrf_token()`, `csrf_input()`, `csrf_valid()`).
    - `rules.php` — single implementation of the `rules.xml` allowlist loader (`load_rules()`), previously duplicated in 3 files.
    - `session.php` — `session_start_secured()` sets hardened cookie params (`httponly`, `samesite=Lax`, `secure` when HTTPS) before starting the session. Applied across all pages.
    - `layout_header.php` / `layout_footer.php` — shared HTML layout with the theme/language controls and the session navigation (Login/Register/Logout), replacing the blocks previously copy-pasted in each page.
- **Key behavior note (`samesite`)**: `Lax` chosen over `Strict` on purpose — `Strict` drops the session cookie when following an external link, which hurts navigation on a public pastebin.
- **New `src/install.php`** — idempotent installer that creates the database, `Users`/`Entries` tables and the new `idx_entries_date` index. **Deployment change: run it once and delete it** — the app no longer auto-migrates on every visit.
- **`index.php`: pagination + search** (fixes P2/U4):
    - Listing query (`ORDER BY entries.date DESC`) now backed by the new index (no filesort).
    - **50 entries per page**, handled via `?p=`, with Prev/Next navigation keeping the search filter (out-of-range pages are clamped).
    - Search box filtering by topic (`?q=...` LIKE search).
    - Flash message display for success messages reaching `index.php?msg=` (e.g. after emptying pastes).
- **Real paste editing (UPDATE)** (fixes U1):
    - New `src/update.php`: validates CSRF, requires a session and enforces ownership (author of the paste or admin) before running the UPDATE.
    - `view.php` now shows an **Edit** box (pre-filled, bound to current language) only to users who can edit, and the previous "RE:" form is renamed **Reply (new paste)**.
    - `view.php` also displays the `?msg=` flash after a successful edit.
- **i18n completed** (fixes U2/U7):
    - All previously hard-coded Spanish/English texts now default to English and are tagged with `data-i18n` keys: submit.php, update.php, view.php, login.php, register.php, request_reset.php, reset_password.php, error.php and the admin empty-database page.
    - 49 keys per language file (en, es, de, fr, pt, zh); a consistency check confirms every `data-i18n` key used in the code exists in all six files.
    - Backend flash/error messages were also normalized to English (they were mixed Spanish/English).
- **Runtime verification (PHP 8.3.30 + MySQL, local smoke test)** — bugs found and fixed:
    - `index.php` passed the `ENTRIES_PER_PAGE` constant to `bind_param()`, which requires variables by reference → fatal error (`Argument #2 could not be passed by reference`). Fixed by binding a local `$limit` variable.
    - Broken relative redirects: `admin/admin.php` and `auth/login.php` pointed to `error.php` instead of `../error.php` (404 instead of the error page).
    - Login now detects an existing session via `$_SESSION['user_id']` (the previous check used `$_SESSION['logged_in']`, which is never set), and `redirect_after_login` is validated to prevent open redirects.
    - `admin/drop_id.php` no longer lets a registered user delete **anonymous** pastes through a crafted POST; only the owner or an admin can delete (matches the documented permissions).
    - `submit.php` no longer prints raw `$db->error` to the user (S6): the detail goes to `error_log()` and the user gets a generic message.
    - CSRF protection extended to **`register.php`, `request_reset.php` and `reset_password.php`** (previously only login and destructive actions verified the token).
    - Auth pages: fixed the reset link (was an absolute `/auth/...` path that broke subdirectory installs), the `main.css` path and the remaining Spanish strings in `request_reset.php`.
    - **Language selector fixed**: `dark-mode.js` and `language.js` both declared `const basePath` in the global scope. Classic scripts share the same scope, so the second file failed with `SyntaxError: Identifier 'basePath' has already been declared` and never ran (the selector did nothing). Both scripts are now wrapped in IIFEs and translations are applied with `textContent`.
    - Added **`tools/seed.php`** (CLI-only, re-runnable): seeds 10 users (8 normal + 2 admins), 60 pastes and 12 replies (72 entries) to exercise pagination, search and role permissions.
    - Every PHP file passes `php -l` (PHP 8.3.30) and the main flows (create, view, edit, reply, delete, pagination, search, login/logout, register, password reset pages, admin panel, empty DB) were exercised end-to-end against a local MySQL instance.
### 🛡️ Hardening & maturity (Phase 3 of the audit)
- **Configuration no longer versioned (fix S4):**
    - `src/config.php` was removed from git (`git rm --cached`; the local file is kept) and added to `.gitignore`.
    - New `src/config.example.php` to copy (`cp src/config.example.php src/config.php`), with optional `OPNG_DB_HOST` / `OPNG_DB_USER` / `OPNG_DB_PASS` / `OPNG_DB_NAME` environment-variable overrides for Docker/CI.
    - `config.php` and `config.example.php` are blocked by `src/.htaccess`; the README now explains the copy step.
- **Persistent rate limiting (fixes S5/R8):**
    - New `rate_limits` table created by `install.php`; keys are stored as SHA-256 hashes (no IPs or emails in clear).
    - New `src/includes/ratelimit.php` (`client_ip()`, `rate_limit_hit()`) with opportunistic cleanup of old windows and fail-open behavior on DB errors (logged).
    - Applied limits: login **5 attempts / 10 min per IP+account** (the old session counter could be bypassed by deleting the cookie), paste creation **5/min per IP**, registration and password-reset requests **5/hour per IP**.
- **Stronger local CAPTCHA (fix S7):** `auth/captcha.php` rewritten — 160×60 truecolor image, background/foreground noise, random colour/size/offset/rotation per character, soft row distortion, `Cache-Control: no-store`, and a GD bitmap fallback when no TTF font is available. Still self-hosted, no API keys.
- **Web-server hardening (fix R7):**
    - `src/.htaccess`: `Options -Indexes`, security headers (`X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, CSP) and denial of `config.example.php`.
    - New `src/includes/.htaccess` denying HTTP access to the internal layer.
    - New `deploy/nginx.example.conf` with the equivalent rules (internal files, `includes/`, hidden files, CAPTCHA no-cache, security headers).
- **CI and static analysis (fix H7):**
    - `composer.json` + `composer.lock` (requires PHP ≥ 8.2, `ext-gd`, `ext-mysqli`; dev dependency `phpstan/phpstan`).
    - `phpstan.neon` at **level 5** over `src/` and `tools/`; no baseline needed.
    - `.github/workflows/ci.yml`: matrix **PHP 8.3/8.4** running `php -l` on every file and PHPStan.
    - Fixed the real issues PHPStan surfaced: `bind_result()` variables that might not be defined (replaced with `get_result()` + `fetch_assoc()` in login/reset flows) and a redundant always-true comparison in `login.php`.
- **New visual style:** complete rewrite of `src/main.css` (design tokens in `:root` / `body.dark-mode`, modern typography, cards for auth forms, modern tables, dark code blocks, responsive layout and `prefers-reduced-motion`). Light and dark modes share the token mechanism; no external fonts or frameworks.
- **Design refinements:** new `#SiteHeader` (title, theme toggle, language selector, auth buttons, search form), "Create New Entry" link above the list, pagination above and below the paste list, copy button no longer floats over the code, code block constrained with `max-width: 100%`, new footer (`#Content` closing + `<footer>` with copyright: "© year author → GitHub, app name + version → repo"). Fixed the missing `dark-mode.js` / `language.js` includes that broke the theme toggle and language selector after moving the controls to the new header.
- **Verification:** rate limits exercised over HTTP (6th attempt blocked for login, paste creation, registration and reset), full register → captcha → reset → login flow, and CAPTCHA headers/image checked (160×60 PNG, `no-store`). `php -l` and PHPStan level 5 pass.

---

## Version 0.7 (2025)
### 🔒 Security & Access Control
- Implemented user roles:
    - Admin: Full access to the admin panel and can manage all pastes.
    - Registered User: Can create, view and delete their own pastes.
    - Guest: Can only create and view pastes.
- Paste deletion is now restricted:
    - Users can only delete their own pastes.
    - Administrators can delete any paste.

- CSRF protection added to paste deletion (drop_id.php).

### 👤 User Authentication & Management
- Added user_id field to the entries table to track paste ownership.
- Login system enhancements:
    - Role is now stored in the session for permission checks.
    - Users without admin privileges can not access admin.php.
- Fixed session-related errors in view.php and drop_id.php.

### 🛠️ Bug Fixes & Improvements
- 🐛 Fix: "user_id cannot be null" error in submit.php
- 🐛 Fix: CSRF validation errors in drop_id.php
- 🐛 Fix: "Invalid ID" error when creating a paste
- 🐛 Fix: Database connection errors in drop_id.php
- 🐛 Fix: Prevented session warnings in view.php

✨ New Features & UI Improvements
- Pastes now display the author and programming language in the entry list.
- Improved entry listing in index.php:
    - The Author and Language columns were added.
    - Displays "Guest" when the paste was created by an anonymous user.

---

## Version 0.6 (2025)
### New Features:
- **Dark Mode** with persistent theme selection using `localStorage`
- **Multi-language Support** with dynamic JSON-based translations (English, Spanish, German, French, Portuguese, and Mandarin)
- **Copy Code Button** in `view.php` for easy clipboard access

### Improvements:
- **Refactored JavaScript**: New modular structure for dark mode, language switching, and copy functionality
- **Enhanced UI**: Better CSS styles for consistency across themes
- **Localization Fixes**: Improved handling of language persistence across pages

---

## Version 0.5 (2025)
### Major Improvements:
- **Full Migration to MySQLi**: Replaced deprecated MySQL functions for modern MySQLi support
- **Security Enhancements**:
  - CSRF protection added for all forms
  - Password hashing using `password_hash()`
  - Session-based authentication for admin pages
  - Improved Input Sanitization to prevent XSS or SQLi attacks
- **Highlight.js Integration**: Replaced old XML-based syntax highlighting with client-side JavaScript
- **UI and UX Enhancements**:
  - Modernized the interface with improved styles
  - Admin panel restructured for better security and usability
- **Code Cleanup**: Removed obsolete files (`highlight.php`, `rule.php`, `sanitize.php`, `xmlparser.php`)

---

## Version 0.4 (2016)
### New Features (suggested by Mr. Jarret Stevens):
- **Short URL Feature Toggle**: Option to enable/disable via `config.php`
- **MD5 Hash-based URLs**: Avoids problematic characters in generated links

### Security Fixes:
- **MySQL Injection Prevention**: Improved validation in `submit.php`

---

## Version 0.3.1 (2014)
### Contributions from Josh (a.k.a. bigbrother) (GitHub):
- **New CSS Layout** for improved styling
- **Revamped Index Page** with better structure
- **New Features**:
  - Reply to code functionality
  - Topic database field added
  - Ability to delete entries by ID
  - Multi-language syntax highlighting (Bash, PHP, Ruby, Python)

---

## Version 0.3 (2010)
### Major Changes:
- **Pascal Syntax Highlighting** added
- **New URL Generation System**: Uses text hashing instead of sequential numbers
- **Short URL Support** via is.gd API (PHP function by David Walsh, a.k.a. darkwing)
- **Bug Fixes**: Minor improvements to the original source code
- **Updated README and Screenshots**

---

## Version 0.2 (2004)
### Improvements by Ville Särkkälä:
- **Code Cleanup**: Improved and cleaned all parts of the code
- **Customizable Syntax Highlighting** via XML configuration
- **Modify and Resubmit Entries** feature added
- **New Highlighting Options**: "None" (no syntax highlighting) and support for C/C++

---

## Version 0.1 (2004)
- **Initial Release by Ville Särkkälä** on SourceForge: Basic framework up and running
