# Architecture notes

This document records the ordering rules that the write paths depend on. They
are part of the correctness contract, not implementation detail: changing one
flow without the others can reintroduce deadlocks (ROB-15) or quota drift.

## Entry points and bootstrap

Web entry points load `src/bootstrap.php` once. It registers a lightweight
autoloader for `Opng\` classes (`src/classes/`) and loads the foundation
libraries: version/requirements, session, input validation, error messages,
i18n, logging, assets, CSRF, icons, hashing and the database helper. Domain
modules (auth, MFA, captcha, pagination, backups, ...) stay in the entry point
that needs them, so the load order is explicit without repeating the same
foundation list in every file. The legacy `src/database.php` wrapper was
removed; `database_connect()` lives in `src/includes/db.php` and never runs DDL.

The bootstrap also turns `HEAD` into `GET`, so an entry point only checks for
`GET` and PHP leaves the body out (ROB-37).

## Supported platform

`includes/requirements.php` declares the PHP patches, the PHP extensions and the
database versions once (CI-06). The doctor reports anything else, and
`schema_lock()`, the first step of the installer and of the migrations, refuses
to continue. `tests/release_contract_test.php` compares `composer.json`, the CI
matrix, the container image and the guides with those constants.

## Sessions

`session_start_secured()` starts the session of the visitor. A public page that
only reads it calls `session_resume_secured()`, which uses the session that the
visitor already has but never creates one, so crawlers do not fill the session
directory (PERF-23). A page that prints a form must start it before any output,
because the CSRF token lives there.

## Command-line tools

A tool must not go on to its task when it does not understand its options
(OPS-05). The ones without a parser of their own call `cli_arguments()` and
`cli_reject()` (`includes/cli.php`) before they load `config.php`: `--help`
prints the usage and ends with 0, and an unknown option ends with 2.

## Global lock order

Every web flow that writes more than one row takes InnoDB row locks in this
order:

```
storage_counters → users → entries
```

The `storage_counters` row with `counter_key = 'global'` is the first lock in
all paste-writing and destructive admin flows. It therefore doubles as the
global write mutex: a transaction that holds it cannot race a paste insertion,
an edit, an admin deletion or an account-role change.

| Flow | Locks, in order |
|---|---|
| `src/submit.php` | global counter → account (if signed in) → parent entry (if reply) → insert |
| `src/update.php` | global counter → paste owner (if any) → entry `FOR UPDATE` → update |
| `src/admin/drop_id.php` | global counter → entry owner (if any) → entry `FOR UPDATE` → soft-delete the whole thread |
| `src/admin/user_action.php` | global counter → target user → administrator rows (`ORDER BY id`) → entries |
| `src/admin/empty.php` | global counter → every `users` counter → entries (batched delete) |
| `src/includes/trash.php` purge | per thread: global counter → affected users (`ORDER BY id`) → trashed or expired entries |

Rules for new code:

1. Take the global counter before any `users` row.
2. Take `users` rows before any `entries` row.
3. When several `users` rows are locked, always use `ORDER BY id`.
4. Never lock an entry and then go back to `users` or `storage_counters`.
5. Run `audit_log_record()` after `commit()`, never inside the transaction.

The non-locking `SELECT` used to discover an entry owner is not a lock. The row
is re-read with `FOR UPDATE` after the owner and counter are locked, and the
owner is checked again before the update or delete.

## Denormalized storage counters

The request path never aggregates `entries` to enforce a quota or to draw the
dashboard:

| Value | Column | Maintained by |
|---|---|---|
| Global paste bytes | `storage_counters.used_bytes` (`counter_key = 'global'`) | `global_quota_consume()` |
| Global entry count | `storage_counters.used_entries` (`counter_key = 'global'`) | `global_entry_consume()` |
| Account paste bytes | `users.used_bytes` | `user_quota_consume()` |

The byte and entry deltas are applied in the same transaction as the entry
write, after the rows from the lock order have been taken. Negative deltas are
clamped at zero so a reconciliation mistake cannot produce a negative usage.
`lock_user_quota()` reads `users.used_bytes` and the username from the locked
account row instead of running `SUM(OCTET_LENGTH(text))` per write (PERF-10).

Bulk paths that bypass the normal write flow (`tools/seed.php`, manual imports)
must rebuild the counters. `tools/recount_storage.php` recalculates every value
from the authoritative `entries` table and takes the global counter lock first;
`--check` reports drift without changing anything and exits non-zero, so it can
run from cron or monitoring.

The admin dashboard reads the same counters for the totals. It only falls back
to `COUNT(*)`/`SUM()` when the global counter row is missing, which keeps a
recovery path without paying the aggregate on every refresh (PERF-17). All its
queries share one read-only snapshot, and it warns when the stored total differs
from the entries that it counted (ROB-33).

Guests are rejected at `OPNG_GUEST_QUOTA_PERCENT` (90%) of the global quota, so
anonymous writes cannot use up the space of registered users (ROB-30).
`tools/metrics_refresh.php` can warm the dashboard cache from cron.

The before/after measurements for these paths (and the i18n and listing
changes below) are recorded in [`PERFORMANCE.md`](PERFORMANCE.md) and can be
reproduced with `php tools/benchmark_queries.php` against a disposable
database.

## Listing and history query shapes

- `entries.author_label` is the denormalized display author (username or
  `Guest`). The global listing orders by `entries.author_label` through
  `idx_entries_author (author_label, id)` and does not join `users` (PERF-12).
  The label is written on insert, copied on edit, backfilled by migration
  `0006_entry_author_label.sql` and reset to `Guest` when an account is deleted
  with the preserve option. Usernames cannot be changed, so no rename maintenance
  is required.
- `thread_page_query()` builds the production history SQL as
  `UNION ALL` of the `root_id` branch and the legacy-root branch
  (`id = ? AND (root_id IS NULL OR root_id <> ?)`). Each branch uses its own
  index instead of the previous `root_id = ? OR id = ?` index-merge plan, and
  the outer sort only sees the rows that belong to the thread (PERF-13). The
  root branch excludes the normal case where the root already belongs to the
  first branch, so it never duplicates a row.
- Admin entry search still joins `users` when filtering by author prefix; that
  query is admin-only and benefits from the unique username index.
- `topic_search_filter()` (`includes/topic_search.php`) is the only place that
  turns a search into SQL, for the listing, the administrator search and both
  API versions. A required word that InnoDB does not index makes a boolean
  search find nothing, so the server is asked which words it indexes and the
  others are left out (UX-16). Its stopword list is copied from the default of
  InnoDB because reading it needs the `PROCESS` privilege; with a custom
  `innodb_ft_server_stopword_table`, change `OPNG_SEARCH_STOPWORDS` too.

## The paste editor

`includes/paste_form.php` renders the form for new pastes, edits and replies,
and shows it again when `submit.php` or `update.php` reject it (UX-15). A field
that those scripts require must be there, and nowhere else.

The edit form carries `entry_revision()`, a hash of everything that it can
change. `update.php` compares it under the entry lock and answers 409 with the
stored version when somebody saved in between (ROB-35). Text that the visitor
could not read otherwise, because the thread got a password meanwhile, is not
shown there either.

## Transaction boundaries

- Paste writes, edits, entry deletion and account actions use one transaction
  for the entry change and the counter update.
- Audit logging is best-effort and runs after the business transaction commits
  (ROB-20). A failed audit insert never rolls back the action, and the
  opportunistic retention `DELETE` cannot extend a business lock.
- `admin/empty.php` deletes entries in batches of 1,000 (`DELETE ... ORDER BY
  id LIMIT 1000`) inside one transaction while holding the global counter. The
  transaction stays atomic, but no single statement processes the whole table.

## Deleting an account with its pastes

Every row of a thread needs its root: moderation, the trash and the purge all
work on `root_id`. `thread_split_from_account()` therefore runs before the
pastes of an account are deleted, and gives the surviving branches a root of
their own (ROB-27). Any new path that deletes part of a thread must do the same.

## Audit actions and retention

`OPNG_AUDIT_ACTIONS` (`includes/audit_log.php`) lists every action. Its text is
in the catalogs under the same name (`auth.login` is `audit_auth_login`), and a
test fails when an action or a translation is missing.

`audit_log_prune()` removes at most one bounded batch (1,000 rows by default)
and is safe for the occasional request-time call. `audit_log_prune_all()` drains
the backlog in batches and is used by `tools/audit_prune.php` from cron. Both
rely on `idx_audit_created (created_at, id)`.

## Schema migrations

- `schema_split_sql()` understands single/double-quoted strings, backtick
  identifiers, `--`/`#` line comments and block comments. A semicolon inside a
  literal or identifier does not split a statement (ROB-18).
- Migrations are applied in filename order and recorded in `schema_migrations`.
- MySQL DDL commits implicitly, so a migration cannot be rolled back as a unit.
  Each migration must therefore be idempotent: check `information_schema`
  before adding columns, indexes or constraints, as `0004_entry_threads.sql`,
  `0005_storage_counters.sql` and `0006_entry_author_label.sql` do. A migration
  interrupted halfway can then be re-run safely.
- `0005_storage_counters` backfills `users.used_bytes` and
  `storage_counters.used_entries`; `0006_entry_author_label` backfills
  `entries.author_label` from `users.username`.
- `0007_admin_mfa` adds the encrypted TOTP secret, enrollment timestamp and
  recovery-code table; `0008_entry_retention` adds visibility, expiry,
  protection and soft-delete columns plus their indexes; `0009_api_tokens` adds
  the hashed personal-token table; `0010_users_reset_token_index` indexes the
  password-reset lookup; `0011_trash_actor_and_totp_step` adds
  `entries.deleted_by` (backfilled from the audit log) and `users.mfa_last_step`,
  and drops the redundant `idx_entries_date`. All of them check
  `information_schema` first and are safe to replay. `0012_orphan_threads`
  repairs replies without a root in one repeatable `UPDATE`.
- `schema_lock()` serializes installers and migrations on the same database with
  `GET_LOCK()`; the server releases it when the connection ends (ROB-36).
- `DELIMITER` is a native-client command, not SQL. Do not put stored routines
  with embedded semicolons in a migration file; apply those with `mysql` or
  `mariadb` and document the manual step.

## Database timeouts

`db_connect()` configures `MYSQLI_OPT_CONNECT_TIMEOUT` from
`OPNG_DB_CONNECT_TIMEOUT` (default 5 seconds, range 1–60). This prevents a
non-responsive MySQL server from exhausting the PHP-FPM worker pool (ROB-19).
`OPNG_DB_READ_TIMEOUT` optionally bounds an individual query (range 1–3600);
leave it unset unless it is above the slowest expected operation, such as a
large admin backup.

## Dates

Every stored date is UTC. `db_configure_session()` (`includes/db_session.php`)
sets utf8mb4 and `time_zone = '+00:00'` on each connection, so `NOW()` and the
column defaults agree with `UTC_TIMESTAMP()` whatever the time zone of the
server; a test checks that no connection skips it (ROB-31). SQL dumps declare
the same zone. Pages and the API send UTC, and `language.js` shows it in the
time zone of the visitor.

## Who is asking

`current_viewer($db)` (`includes/account_role.php`) returns the id and role of
the visitor. Call it after `db_connect()`, which is what revokes a stale
session: reading `$_SESSION['user_id']` before connecting keeps a revoked
identity for one more request.

Two predicates decide what a query returns, both in `includes/entry_access.php`:
`entry_listing_filter_sql()` for listings, and `entry_reachable_filter_sql()`
for entries that the viewer could open by link, such as the thread history.

Rate-limit keys use `rate_limit_client()` (an IPv6 `/64` is one client); the
audit log hashes the exact `client_ip()`.

## Phase 13 components

- **Mail and recovery** (`includes/mailer.php`, `mail_templates.php`,
  `password_reset.php`, `public_url.php`): a native SMTP client with
  STARTTLS/implicit TLS and AUTH, PHP `mail()` for local sendmail, and a
  development log transport. The doctor validates the selected transport before
  the login page advertises recovery. Reset links are built only from
  `OPNG_PUBLIC_URL`; the request Host must match it or an exact
  `OPNG_TRUSTED_HOSTS` entry. Reset tokens are hashed and short-lived; the local
  simulation is loopback-only.
- **MFA** (`includes/mfa.php`, `auth/mfa.php`, `auth/mfa_enroll.php`): RFC 6238
  TOTP, AES-256-GCM secret storage under `OPNG_MFA_KEY`, hashed one-time
  recovery codes, mandatory enrollment for every administrator and an MFA
  challenge folded into destructive reauthentication. `users.mfa_last_step`
  holds the last accepted period; one conditional `UPDATE` accepts each code
  once, also between simultaneous requests. Enrollment, device replacement and
  recovery-code replacement run in transactions.
- **Trash and retention** (`includes/trash.php`, `auth/trash*.php`,
  `admin/trash*.php`, `tools/trash_purge.php`): whole-thread soft delete,
  restore, an immediate administrator purge that refuses live rows, and a
  scheduled purge that removes one thread per transaction, releases the
  global/account counters only after the rows are deleted and resumes a large
  backlog across bounded runs. With `OPNG_EXPIRED_RETENTION_DAYS` the same purge
  removes threads in which every entry expired that long ago. Counters stay charged while a thread is in the
  trash. `entries.deleted_by` records who removed the thread: authors restore
  only their own removals. It is not a foreign key, so deleting a moderator's
  account does not hand the thread back to its author.
- **Visibility and protection** (`includes/entry_access.php`, `src/unlock.php`):
  server-side public/unlisted/private checks, absolute expiry, Argon2id password
  protection and session unlock per thread root. Unlock attempts are rate
  limited per thread root and client IP, so replies share the same budget. The
  home listing is viewer-aware: guests see public entries, signed-in authors
  also see their own private entries and administrators see every visibility;
  unlisted entries stay out of the listing except for administrators. Replies
  copy the parent's access fields; editing a root propagates them to the thread.
- **API tokens** (`includes/api_tokens.php`, `src/api/v1/`, `src/api/v2/`):
  SHA-256 token storage, expiry, revocation, per-token rate limits, throttled
  `last_used_at` after admission and a read-only API that reuses the public
  visibility filter. The table also accepts a `write` scope, but nothing uses it
  and the page only creates `read` tokens. v1 keeps offset pagination; v2 uses
  opaque date/id cursors (`meta.next_cursor`) and rejects offset. Both versions
  share the same per-token budget. Creating a token requires the current
  password and, when enrolled, an MFA code, like revocation. A password reset
  revokes every token in the transaction that changes the password (`users`
  first, then `api_tokens`).
- **Observability** (`includes/logging.php`, `admin/audit.php`): single-line JSON
  logs with request IDs, an audit viewer with filters and a rate-limit/quota
  panel.
- **External backups** (`includes/external_backup.php`,
  `admin/external_backup*.php`, `tools/backup_external.php`): local or
  S3-compatible targets, SHA-256 checksums, local retention, optional
  AES-256-GCM encryption and disposable-schema restore verification. A bucket
  receives the same two files as a directory. Dumps,
  encryption, uploads and verification are streamed; encrypted files use the
  chunked `OPNGBK2` format and `OPNGBK1` remains readable.

## Error documents and UI polish

`src/404.php` and `src/500.php` render the shared layout and the localized
catalog without touching the database. Apache (`ErrorDocument`) and the
container Nginx (`error_page`/`try_files`) route unmatched URLs and server
errors to them. Header actions use decorative inline SVG (`includes/icons.php`)
instead of emoji, and the code view offers a three-step font-size control that
persists a CSS class in `localStorage`; `@media print` removes navigation and
controls so pastes print cleanly.

`dark-mode.js` runs right after the header, before the content is painted, and
marks the document with `has-scripts`. Without that class `main.css` shows every
`<dialog>` as part of the page, so its form works when scripts do not run
(UX-17). A page must not be wider than a 320px screen: tables scroll inside
`.table-scroll`, which is a named, focusable `<section>` when nothing inside it
can take the focus (UX-14, UX-18). On touch screens the text of a field must be
at least 16px, set by the `--field-text` tokens: below that, an iPhone enlarges
the page when the field takes the focus (UX-28). `tools/a11y_check.mjs` checks
all of this.

## Regression coverage

- `tests/lock_order_test.php`: source-level contract for the order above.
- `tests/lock_order_integration_test.php`: two connections prove the order and
  wait behaviour on a disposable schema.
- `tests/write_concurrency_integration_test.php`: behavioural coverage for a
  quota race, concurrent edits, a double delete and a role change; it fails on
  a deadlock, a lost update or counter drift.
- `tests/audit_log_test.php`: bounded retention and audit-after-commit checks.
- `tests/cli_options_test.php`: every tool answers `--help` and refuses a
  misspelled option without doing its task.
- `tests/release_contract_test.php`: the declared platform, versions and
  settings, and the contents of a package built from a real commit.
- `tests/migration_system_test.php`: SQL splitting and idempotent migration
  markers.
- `tests/database_timeout_test.php`: timeout parsing and documentation.
- `tests/thread_integration_test.php` and the other disposable-database tests
  exercise the real schema and deletion rules.
- `tests/mfa_test.php`, `tests/entry_visibility_test.php`,
  `tests/external_backup_test.php`, `tests/api_contract_test.php` and
  `tests/frontend_phase13_test.php` cover the Phase 13 helpers and frontend
  contracts without a database.
- `tests/http_behavior_test.py` submits the forms that visitors receive to a real
  server, on both database engines; `tests/paste_form_test.php` covers the editor
  without a database.
- `tests/trash_integration_test.php` and `tests/api_token_integration_test.php`
  exercise the trash/counter and token lifecycles on disposable schemas.
