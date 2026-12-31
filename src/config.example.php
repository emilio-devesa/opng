<?php

// SPDX-License-Identifier: GPL-2.0-or-later

/**
 * Open Pastebin NG — example configuration.
 *
 * Copy this file to `config.php` and adjust the values:
 *
 *     cp src/config.example.php src/config.php
 *
 * `config.php` is git-ignored on purpose: it holds credentials and must never
 * be committed. It is also blocked from HTTP access by `src/.htaccess`.
 *
 * Every setting is an environment variable. On hosting that cannot define
 * environment variables, set them in config.php with putenv(), as in the
 * example at the end of this file.
 *
 * Database. The application account should have DML privileges only:
 *
 *     OPNG_DB_HOST                Host, or host:port (default: localhost).
 *     OPNG_DB_USER                (default: opng_runtime)
 *     OPNG_DB_PASS                (default: empty)
 *     OPNG_DB_NAME                (default: opng)
 *     OPNG_DB_CONNECT_TIMEOUT     MySQL connection timeout in seconds
 *                                 (default: 5; accepted range 1-60).
 *     OPNG_DB_READ_TIMEOUT        Optional MySQL read timeout in seconds
 *                                 (unset by default; range 1-3600). Set it
 *                                 above the slowest expected query.
 *
 * Production credentials must be unique: set a non-empty OPNG_DB_PASS (or
 * $mysql_password), never an example value, and rotate it if it was ever
 * committed or shared.
 *
 * Keys. Generate each one with `openssl rand -base64 32`, and keep a copy
 * outside the server and apart from the database backups:
 *
 *     OPNG_MFA_KEY                Encrypts the two-factor secrets of the
 *                                 administrators, who cannot sign in without
 *                                 it: exactly 32 bytes encoded as base64. If
 *                                 it is lost, every administrator has to
 *                                 enroll again.
 *     OPNG_HASH_KEY               Secret used to derive HMAC-SHA-256 audit and
 *                                 rate-limit identifiers. Use 32+ raw bytes or
 *                                 a base64 value that decodes to 32+ bytes.
 *                                 Without it the fallback is an unkeyed
 *                                 SHA-256, which the doctor reports as a
 *                                 warning because IPs and emails are
 *                                 low-entropy values.
 *     OPNG_BACKUP_KEY             Encrypts the external backups before they
 *                                 leave the server: exactly 32 bytes encoded
 *                                 as base64. Without it they are not encrypted,
 *                                 and if it is lost they cannot be restored.
 *
 * Address and proxies:
 *
 *     OPNG_FORCE_HTTPS=1          Mark the session cookie Secure when TLS
 *                                 terminates at a proxy that PHP cannot see.
 *     OPNG_PUBLIC_URL             Canonical public URL (for example
 *                                 https://paste.example.com). Required for
 *                                 password-reset delivery: reset links are
 *                                 never built from the request Host.
 *     OPNG_TRUSTED_HOSTS          Additional comma-separated hosts accepted
 *                                 for password-reset requests (exact match,
 *                                 no wildcards), for example when a proxy
 *                                 rewrites the Host header.
 *     OPNG_TRUSTED_PROXIES        Comma-separated IPs/CIDRs of reverse proxies
 *                                 (for example 10.0.0.0/8,192.0.2.10). Only
 *                                 their X-Forwarded-For header is trusted for
 *                                 rate limiting; leave empty otherwise.
 *     OPNG_HEALTHZ_DETAIL_TOKEN   Makes /healthz.php include the schema version
 *                                 in the requests that send it as a bearer
 *                                 token.
 *
 * Storage, retention and sessions:
 *
 *     OPNG_STORAGE_QUOTA_BYTES    Global paste-text quota in bytes
 *                                 (default: 10 GiB).
 *                                 Guests stop at 90% of it.
 *     OPNG_TRASH_RETENTION_DAYS   Days that deleted threads stay in the trash
 *                                 (default: 7) before tools/trash_purge.php
 *                                 removes them.
 *     OPNG_EXPIRED_RETENTION_DAYS Days after which the same tool deletes
 *                                 expired pastes (0-3650). Unset by default:
 *                                 they are hidden, but never deleted.
 *     OPNG_AUDIT_RETENTION_DAYS   Days that the audit log is kept (default: 90).
 *     OPNG_SESSION_IDLE_SECONDS   Time without activity that ends a session
 *                                 (default: 1800; minimum 60).
 *     OPNG_SESSION_ABSOLUTE_SECONDS
 *                                 Maximum duration of a session
 *                                 (default: 43200; minimum 60).
 *
 * Mail for account recovery. Without it, visitors cannot ask for a reset link:
 *
 *     OPNG_MAIL_TRANSPORT         smtp, sendmail (PHP mail()) or log, which
 *                                 sends nothing and is only for development
 *                                 (default: log).
 *     OPNG_MAIL_FROM              Address of the sender.
 *     OPNG_MAIL_FROM_NAME         (default: Open Pastebin NG)
 *     OPNG_MAIL_SMTP_HOST
 *     OPNG_MAIL_SMTP_PORT         (default: 587)
 *     OPNG_MAIL_SMTP_ENCRYPTION   tls (STARTTLS), ssl or none (default: tls).
 *     OPNG_MAIL_SMTP_USER
 *     OPNG_MAIL_SMTP_PASS
 *     OPNG_MAIL_SMTP_TIMEOUT      Seconds (default: 10; range 1-60).
 *     OPNG_MAIL_LOG               File used by the log transport (default: the
 *                                 application log).
 *
 * Backups. The first two apply to every SQL backup, and the rest to
 * tools/backup_external.php and its page in the panel:
 *
 *     OPNG_BACKUP_MAX_SECONDS     Maximum duration (default: 300 seconds).
 *     OPNG_BACKUP_MAX_BYTES       Maximum size (default: 512 MiB).
 *     OPNG_BACKUP_TARGET          none, local or s3 (default: none).
 *     OPNG_BACKUP_DIR             Absolute directory of the local copies, used
 *                                 for nothing else and outside src/.
 *     OPNG_BACKUP_RETENTION_DAYS  Days that local copies are kept (default: 30;
 *                                 range 1-3650). It does not apply to s3.
 *     OPNG_BACKUP_S3_ENDPOINT     For example https://s3.example.com
 *     OPNG_BACKUP_S3_BUCKET
 *     OPNG_BACKUP_S3_REGION       (default: us-east-1)
 *     OPNG_BACKUP_S3_ACCESS_KEY
 *     OPNG_BACKUP_S3_SECRET_KEY
 *     OPNG_BACKUP_S3_PREFIX       (default: opng)
 *     OPNG_BACKUP_S3_PATH_STYLE=0 Put the bucket in the host name instead of
 *                                 the path.
 *     OPNG_BACKUP_TIMEOUT         Seconds to wait for the S3 server (default:
 *                                 30; range 1-600).
 *     OPNG_VERIFY_DB_HOST         Separate, disposable database server where
 *     OPNG_VERIFY_DB_PORT         backups are restored to verify them. Never
 *     OPNG_VERIFY_DB_USER         the server of this site.
 *     OPNG_VERIFY_DB_PASS
 *
 * Command line. The installer, the migrations and the restore tool use a
 * separate, temporary migration account; do not keep it in this file:
 *
 *     OPNG_INSTALL_DB_HOST        (default: OPNG_DB_HOST)
 *     OPNG_INSTALL_DB_PORT        (default: mysqli.default_port)
 *     OPNG_INSTALL_DB_USER
 *     OPNG_INSTALL_DB_PASS
 *     OPNG_ADMIN_PASSWORD         Password for tools/create_admin.php when
 *                                 nobody can type it.
 *     OPNG_MYSQL_CLIENT           Path of the mysql or mariadb program for
 *                                 tools/restore.php.
 *
 * OPNG_DEV_RESET is intentionally not set here. Setting it to 1 enables a
 * local-only password-reset email simulation; never enable it in production.
 */

$mysql_server   = getenv('OPNG_DB_HOST') ?: 'localhost';
$mysql_username = getenv('OPNG_DB_USER') ?: 'opng_runtime';
$mysql_password = getenv('OPNG_DB_PASS') ?: '';
$mysql_dbname   = getenv('OPNG_DB_NAME') ?: 'opng';

// putenv('OPNG_MFA_KEY=replace-with-the-output-of-openssl-rand-base64-32');
