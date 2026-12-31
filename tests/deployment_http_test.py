# SPDX-License-Identifier: GPL-2.0-or-later
"""Run inside a disposable OPNG container with the three web profiles and MariaDB.

See docs/DEPLOYMENT-HTTP-TEST.md. No real accounts or email delivery are used.
"""

import hashlib
import http.client
import http.cookies
import json
import os
from pathlib import Path
import re
import secrets
import ssl
import subprocess
import sys
import urllib.parse


def sql(statement):
    host, _, port = os.environ["OPNG_DB_HOST"].partition(":")
    return subprocess.run(
        ["mariadb", "--batch", "--skip-column-names", "-h", host, "-P", port or "3306",
         "-u", os.environ["OPNG_DB_USER"], os.environ["OPNG_DB_NAME"]],
        input=statement, text=True, stdout=subprocess.PIPE, check=True,
        env=dict(os.environ, MYSQL_PWD=os.environ["OPNG_DB_PASS"]),
    ).stdout.strip()


APACHE, APACHE_WITHOUT_HTACCESS, NGINX, CONTAINER = 443, 444, 8443, 8080
POLICY = ("default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; worker-src 'self'; "
          "object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'")
SECURITY_HEADERS = {
    "X-Content-Type-Options": "nosniff",
    "X-Frame-Options": "DENY",
    "Referrer-Policy": "strict-origin-when-cross-origin",
    "Content-Security-Policy": POLICY,
    "Permissions-Policy": "geolocation=(), camera=(), microphone=()",
    "Cross-Origin-Opener-Policy": "same-origin",
    "Cross-Origin-Resource-Policy": "same-origin",
    "Strict-Transport-Security": "max-age=15768000",
}


def request(port, path, headers=None, data=None):
    if port == 8080:
        conn = http.client.HTTPConnection("127.0.0.1", port, timeout=10)
    else:
        # Fixture-only loopback certificate.
        conn = http.client.HTTPSConnection("127.0.0.1", port, timeout=10, context=ssl._create_unverified_context())
    try:
        conn.request("GET" if data is None else "POST", path, data, headers or {})
        res = conn.getresponse()
        return res.status, res.headers, res.read()
    finally:
        conn.close()


def supervisor(action):
    subprocess.run(["supervisorctl", "-c", "/etc/supervisord.conf", action, "php-fpm"], check=True)


def code_is_read_only():
    """OPS-06: www-data owned the code that it runs. This container is writable."""
    root = Path("/var/www/opng")
    paths = [root, *root.rglob("*")]
    writable = [str(path) for path in paths if os.access(path, os.W_OK)]
    assert os.geteuid() != 0 and len(paths) > 100 and not writable, (len(paths), writable[:5])
    report = json.loads(subprocess.run(["php", "tools/doctor.php", "--json"], cwd=root, text=True,
                                       stdout=subprocess.PIPE).stdout)
    states = {check["id"]: check["status"] for check in report["checks"]}
    for check in ("php_version", "php_extensions", "config_file", "database_connection", "database_account",
                  "schema_version", "mfa_key"):
        assert states[check] == "ok", (check, report["checks"])


def profiles():
    """Every profile sends each security header once and hides internal files."""
    for port in (APACHE, APACHE_WITHOUT_HTACCESS, NGINX, CONTAINER):
        pages = [("/", 200), ("/index.php", 200), ("/auth/login.php", 200), ("/auth/captcha.php", 200),
                 ("/main.css", 200), ("/healthz.php", 200), ("/missing", 404), ("/missing.php", 404)]
        if port != APACHE_WITHOUT_HTACCESS:  # API routing lives in src/api/*/.htaccess
            pages.append(("/api/v1/entries", 401))
        for path, expected in pages:
            status, h, body = request(port, path)
            assert status == expected, (port, path, status)
            wanted = dict(SECURITY_HEADERS)
            if path == "/healthz.php":
                wanted["Referrer-Policy"] = "no-referrer"
                wanted["Content-Security-Policy"] = "default-src 'none'; frame-ancestors 'none'"
            for name, value in wanted.items():
                assert h.get_all(name) == [value], (port, path, name, h.get_all(name))
            if expected == 404:
                assert b"<html" in body and b"index.php" in body, (port, path, body[:80])
        for path in ("/includes/db.php", "/classes/", "/install.php", "/config.php", "/config.example.php",
                     "/.htaccess", "/assets/.hidden", "/tools/doctor.php", "/database/schema.sql"):
            status, _, body = request(port, path)
            assert status in (403, 404), (port, path, status)
        # Certificate renewal must keep working behind the hidden-file rule.
        status, _, body = request(port, "/.well-known/acme-challenge/probe")
        assert (status, body) == (200, b"acme-probe\n"), (port, status, body)
    # The image has no front server to compress for it. Pages stay as they are.
    gzip = {"Accept-Encoding": "gzip"}
    for path in ("/main.css", "/assets/vendor/highlight.min.js", "/assets/lang/es.json"):
        _, h, _ = request(CONTAINER, path, gzip)
        assert h["Content-Encoding"] == "gzip" and "Accept-Encoding" in h["Vary"], (path, h.items())
    assert request(CONTAINER, "/", gzip)[1]["Content-Encoding"] is None


def exercise(evidence):
    suffix = secrets.token_hex(8)
    user = "http_" + suffix
    digest = lambda s: hashlib.sha256(s.encode()).hexdigest()
    markers = []
    failures = []
    sql(f"INSERT INTO users(username,email,password_hash) VALUES ('{user}','{user}@example.test','fixture')")
    uid = int(sql(f"SELECT id FROM users WHERE username='{user}'"))
    try:
        sql(f"INSERT INTO entries(id,topic,language,text,user_id) VALUES ('{suffix}','{suffix}','text','fixture',{uid})")
        for port in (APACHE, NGINX, CONTAINER):
            token = "opng_" + secrets.token_hex(32)
            markers.append(token)
            sql(f"INSERT INTO api_tokens(user_id,token_hash) VALUES ({uid},'{digest(token)}')")
            bearer = {"Authorization": "Bearer " + token}
            for route, headers, expected in [
                ("entries", {}, 401), ("entries?topic=" + suffix, bearer, 200),
                ("entries/" + suffix, bearer, 200), ("missing", bearer, 404),
            ]:
                status, h, body = request(port, "/api/v1/" + route, headers)
                assert status == expected, (port, route, status)
                assert h.get_content_type() == "application/json" and "no-store" in h["Cache-Control"]
                assert h["X-Request-ID"] and h["X-Content-Type-Options"] == "nosniff"
                payload = json.loads(body)
                if expected == 401:
                    assert h["WWW-Authenticate"].startswith("Bearer")
                if "?" in route:
                    assert [r["id"] for r in payload["data"]] == [suffix]
                elif expected == 200:
                    assert payload["data"]["text"] == "fixture"

            marker = secrets.token_hex(32)
            markers.append(marker)
            sql(f"UPDATE users SET reset_token='{digest(marker)}', reset_token_expires=UTC_TIMESTAMP()+INTERVAL 1 HOUR WHERE id={uid}")
            path = "/auth/reset_password.php"
            status, h, _ = request(port, path + "?token=" + marker)
            assert status == 303 and h["Location"] == "reset_password.php", (port, status)
            assert h.get_all("Referrer-Policy") == ["no-referrer"], (port, h.get_all("Referrer-Policy"))
            cookie = http.cookies.SimpleCookie()
            for value in h.get_all("Set-Cookie", []):
                cookie.load(value)
            # Even an older client forwarding the previous URL must not copy
            # its query into an access log through the Referer header.
            origin = ("http" if port == 8080 else "https") + f"://127.0.0.1:{port}"
            headers = {"Cookie": "; ".join(v.key + "=" + v.value for v in cookie.values()),
                       "Referer": origin + path + "?token=" + marker}
            status, _, page = request(port, path, headers)
            assert status == 200
            csrf = re.search(rb'name="csrf_token" value="([^"]+)"', page)[1].decode()
            headers["Content-Type"] = "application/x-www-form-urlencoded"
            status, _, _ = request(port, path, headers, urllib.parse.urlencode(
                {"csrf_token": csrf, "password": secrets.token_hex(20)}))
            assert status == 303 and sql(f"SELECT reset_token IS NULL FROM users WHERE id={uid}") == "1"
            # A new password also revokes the API tokens of the account.
            status, _, _ = request(port, "/api/v1/entries", bearer)
            assert status == 401, (port, "the token survived the reset", status)
        audit = sql(f"SELECT action,target FROM audit_log WHERE actor_id={uid}")
        assert audit.count("auth.reset_completed") == 3 and not any(m in audit for m in markers)
        supervisor("stop")
        try:
            for port in (APACHE, NGINX, CONTAINER):
                status, h, _ = request(port, "/auth/reset_password.php?token=" + markers[-1],
                                       {"Referer": "https://localhost/auth/reset_password.php?token=" + markers[-1]})
                assert status in (502, 503), (port, status)
                assert h["X-OPNG-Trace"], port
                failures.append([port, h["X-OPNG-Trace"], status])
        finally:
            supervisor("start")
        evidence.write_text(json.dumps([markers, failures]))
    finally:
        sql(f"DELETE FROM entries WHERE id='{suffix}'; DELETE FROM users WHERE id={uid}")


def check(evidence, paths):
    markers, failures = json.loads(evidence.read_text())
    logs = "\n".join(Path(path).read_text() for path in paths)
    assert "/var/www/opng/src/auth/reset_password.php" in logs, "missing PHP-FPM access records"
    if any(value in logs for value in markers):
        raise SystemExit("FAIL: credential marker found in captured logs")
    if "PHP Warning" in logs or "PHP Fatal" in logs:
        raise SystemExit("FAIL: PHP reported warnings:\n" + "\n".join(
            line for line in logs.splitlines() if "PHP Warning" in line or "PHP Fatal" in line)[:4000])
    for port, trace, status in failures:
        assert any(trace in line and str(status) in line and "reset_password.php" in line
                   for line in logs.splitlines()), (port, "failure not correlated")
    evidence.unlink()
    print("PASS: no credential markers in captured logs; all three failures correlated")


if __name__ == "__main__":
    os.umask(0o077)
    if sys.argv[1] == "check" and len(sys.argv) >= 4:
        check(Path(sys.argv[2]), sys.argv[3:])
    elif sys.argv[1] == "exercise" and os.getenv("OPNG_TEST_ALLOW_DATABASE_FIXTURES") == "1":
        code_is_read_only()
        print("PASS: www-data cannot change the code and the doctor approves the image")
        profiles()
        print("PASS: single security headers and hidden internals on every profile")
        exercise(Path(sys.argv[2]))
        print("PASS: API, session exchange, reset and backend failure on all three profiles")
    else:
        raise SystemExit("Expected an explicitly enabled fixture or captured logs")
