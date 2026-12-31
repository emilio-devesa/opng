# SPDX-License-Identifier: GPL-2.0-or-later
"""Opt-in HTTP regressions using two PHP workers and an isolated fixture database."""

import base64
import concurrent.futures
import contextlib
import hashlib
import hmac
import http.cookiejar
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import socket
import subprocess
import tempfile
import threading
import time
import urllib.error
import urllib.parse
import urllib.request


ROOT = Path(__file__).resolve().parents[1]


class Browser:
    def __init__(self, base):
        self.base = base
        self.cookies = http.cookiejar.CookieJar()
        self.http = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.cookies))

    def request(self, path, data=None):
        payload = None if data is None else urllib.parse.urlencode(data).encode()
        try:
            response = self.http.open(self.base + path, payload, timeout=15)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            return response.status, response.geturl(), response.read().decode()

    def login(self, name):
        page = self.request("/auth/login.php")[2]
        return self.request("/auth/login.php", dict(csrf_token=csrf(page), email=name+"@example.test", password="fixture-pass"))


def csrf(page):
    return re.search(r'name="csrf_token" value="([^"]+)"', page)[1]


def seed(page):
    return re.search(r'class="mfa-secret-key">([A-Z2-7]+)<', page)[1]


def otp(secret):
    counter = (int(time.time()) // 30).to_bytes(8, "big")
    digest = hmac.digest(base64.b32decode(secret), counter, "sha1")
    offset = digest[-1] & 15
    return f"{(int.from_bytes(digest[offset:offset+4], 'big') & 0x7fffffff) % 1000000:06d}"


def instrument_events(path):
    if not path.exists():
        return []
    return [json.loads(line) for line in path.read_text().splitlines() if line.strip()]


def clear_instrument(path):
    path.write_text("")


@contextlib.contextmanager
def server(directory, env):
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
    address = f"127.0.0.1:{port}"
    process = subprocess.Popen(["php", "-d", f"session.save_path={directory}", "-S", address, "-t", directory/"src"],
                               env=dict(env, OPNG_PUBLIC_URL="http://" + address), stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    try:
        for _ in range(100):
            if process.poll() is not None:
                raise RuntimeError("PHP fixture server stopped")
            try:
                with socket.create_connection(("127.0.0.1", port), timeout=.2):
                    break
            except OSError:
                time.sleep(.05)
        yield "http://" + address
    finally:
        process.terminate()
        process.wait(timeout=10)


def edit_revision(browser, entry):
    """The version of the entry that the edit form was opened with."""
    return re.search(r'name="revision" value="([0-9a-f]{64})"', browser.request(f"/view.php?id={entry}&tab=edit")[2])[1]


def exercise(first, second, sql, directory):
    guest, user = Browser(first), Browser(first)
    page = guest.request("/pastebin.php")[2]
    assert 'value="private"' not in page and 'value="unlisted"' in page
    assert re.search(r'<a href="auth/login\.php"[^>]* data-i18n="sign_in_new_tab"', page)
    paste = dict(input_topic="fixture", input_text="original", input_language="Plaintext")
    assert guest.request("/submit.php", dict(paste, visibility="private", csrf_token=csrf(page)))[0] == 403
    assert sql("SELECT COUNT(*) FROM entries") == "0"
    user.login("writer")
    page = user.request("/pastebin.php")[2]
    assert 'value="private"' in page
    fields = dict(paste, visibility="private", csrf_token=csrf(page))
    assert user.request("/submit.php", dict(fields, protection_password="é"*37))[0] == 400
    assert sql("SELECT COUNT(*) FROM entries") == "0"
    created = user.request("/submit.php", fields)
    assert created[0] == 200
    entry = sql("SELECT id FROM entries WHERE visibility='private'")
    assert f"/view.php?id={entry}" in created[1]
    private_link = f"view.php?id={entry}"
    assert private_link not in guest.request("/index.php")[2]
    assert private_link in user.request("/index.php")[2]
    assert user.request("/view.php?id="+entry)[0] == 200 and guest.request("/view.php?id="+entry)[0] == 404
    edit = dict(fields, input_ID=entry, input_text="original", protection_password="é"*36, revision=edit_revision(user, entry))
    assert user.request("/update.php", edit)[0] == 200
    stored_hash = sql("SELECT protection_hash FROM entries")
    assert stored_hash
    edit.update(input_text="changed", protection_password="", remove_protection="yes", expiry="unknown")
    assert user.request("/update.php", edit)[0] == 400
    assert sql("SELECT CONCAT(visibility,':',text) FROM entries") == "private:original"
    assert sql("SELECT protection_hash FROM entries") == stored_hash
    unlock = f"/unlock.php?id={entry}"
    user.request(unlock, dict(csrf_token=csrf(user.request(unlock)[2]), protection_password="é"*36))
    assert user.request("/update.php", dict(fields, input_ID=entry, remove_protection="yes",
                                            revision=edit_revision(user, entry)))[0] == 200
    assert sql("SELECT protection_hash IS NULL FROM entries") == "1"
    # Simulate elapsed time: neither the root nor its reply has a preset TTL left.
    assert user.request("/submit.php", dict(fields, parent_id=entry))[0] == 200
    deadline = sql("SELECT UTC_TIMESTAMP() + INTERVAL 12 HOUR")
    sql(f"UPDATE entries SET expires_at='{deadline}'")
    edit = dict(fields, input_ID=entry, input_text="edited")
    for change in [{}, {"expiry": "keep"}]:
        assert user.request("/update.php", dict(edit, revision=edit_revision(user, entry), **change))[0] == 200
        assert sql("SELECT expires_at FROM entries").splitlines() == [deadline, deadline]
    assert user.request("/update.php", dict(edit, expiry="never", revision=edit_revision(user, entry)))[0] == 200
    assert sql("SELECT COUNT(*) FROM entries WHERE expires_at IS NULL") == "2"
    sql("UPDATE users SET session_version=session_version+1 WHERE username='writer'")
    status, _, page = user.request("/submit.php", fields)
    assert status == 400 and 'data-i18n="error_form_expired"' in page
    assert re.search(r'<option value="private"[^>]* selected>', page) and "original</textarea>" in page
    assert sql("SELECT COUNT(*) FROM entries") == "2"
    # Give only this synthetic session a known image challenge. The POST
    # still has to pass the real CSRF, rate-limit and CAPTCHA validators.
    # PHP percent-encodes cookie values that need it; the session module
    # decodes them on the next request, but this subprocess receives the raw
    # value and would reject an encoded ID.
    sid = urllib.parse.unquote(next(c.value for c in guest.cookies if c.name == "opng_session"))
    subprocess.run(["php", "-d", f"session.save_path={directory}", "-r",
                    'require "includes/captcha.php"; session_id($argv[1]); session_start(); captcha_issue_image("ABCDE");',
                    sid], cwd=directory/"src", check=True)
    result = guest.request("/submit.php", dict(paste, visibility="unlisted", csrf_token=csrf(guest.request("/pastebin.php")[2]),
                                                captcha_answer="ABCDE"))
    unlisted_entry = sql("SELECT id FROM entries WHERE user_id IS NULL AND visibility='unlisted'")
    assert result[0] == 200 and unlisted_entry
    assert result[1].endswith("/view.php?id=" + unlisted_entry)
    assert f"view.php?id={unlisted_entry}" not in guest.request("/index.php")[2]

    a, b = Browser(first), Browser(second)
    page = a.login("admin")[2]
    old = seed(page)
    assert seed(a.request("/auth/mfa_enroll.php")[2]) == old
    a.request("/auth/mfa.php?cancel=1")
    page = a.login("admin")[2]
    assert seed(page) != old
    sql("UPDATE users SET session_version=session_version+1 WHERE username='admin'")
    assert a.request("/auth/mfa_enroll.php", dict(csrf_token=csrf(page), mfa_code=otp(seed(page))))[0] != 200
    assert sql("SELECT SUM(mfa_enabled) FROM users") == "0"
    page = a.login("admin")[2]
    sql("UPDATE users SET role='user' WHERE username='admin'")
    assert a.request("/auth/mfa_enroll.php", dict(csrf_token=csrf(page), mfa_code=otp(seed(page))))[0] != 200
    assert sql("SELECT COUNT(*) FROM mfa_recovery_codes") == "0"
    sql("UPDATE users SET role='admin',session_version=session_version+1 WHERE username='admin'")

    # Independent password-verified sessions start at the same account version.
    pages = [a.login("admin")[2], b.login("admin")[2]]
    barrier = threading.Barrier(2)

    def confirm(pair):
        browser, form = pair
        barrier.wait(timeout=10)
        return browser.request("/auth/mfa_enroll.php", dict(csrf_token=csrf(form), mfa_code=otp(seed(form))))

    with concurrent.futures.ThreadPoolExecutor(2) as pool:
        responses = list(pool.map(confirm, zip([a, b], pages)))
    winners = [i for i, (status, _, html) in enumerate(responses) if status == 200 and "recovery-code-list" in html]
    assert len(winners) == 1
    winner = winners[0]
    assert sql("SELECT COUNT(*) FROM mfa_recovery_codes") == "10"
    codes = re.findall(r"<code>([A-F0-9-]{23})</code>", responses[winner][2])
    expected = sorted(hashlib.sha256(code.replace("-", "").encode()).hexdigest() for code in codes)
    assert len(expected) == 10
    assert sql("SELECT code_hash FROM mfa_recovery_codes ORDER BY code_hash").splitlines() == expected
    assert [a, b][winner].request("/auth/security.php")[0] == 200
    assert [a, b][1-winner].request("/auth/security.php")[0] == 403
    fresh = Browser(first)
    challenge = fresh.login("admin")[2]
    secret = seed(pages[winner])
    # Only so that this test does not wait 30 seconds for the next code.
    sql("UPDATE users SET mfa_last_step=NULL WHERE username='admin'")
    fresh.request("/auth/mfa.php", dict(csrf_token=csrf(challenge), mfa_code=otp(secret)))
    assert fresh.request("/auth/security.php")[0] == 200
    assert fresh.request("/view.php?id="+entry)[0] == 200
    assert fresh.request("/view.php?id="+unlisted_entry)[0] == 200
    admin_listing = fresh.request("/index.php")[2]
    assert f"view.php?id={entry}" in admin_listing
    assert f"view.php?id={unlisted_entry}" in admin_listing
    recovered = Browser(second)
    challenge = recovered.login("admin")[2]
    recovered.request("/auth/mfa.php", dict(csrf_token=csrf(challenge), mfa_code=codes[0]))
    status, location, _ = recovered.request("/admin/admin.php")
    assert status == 200 and location.endswith("/admin/admin.php")
    replay = Browser(first)
    challenge = replay.login("admin")[2]
    replay.request("/auth/mfa.php", dict(csrf_token=csrf(challenge), mfa_code=codes[0]))
    assert replay.request("/auth/security.php")[0] == 403
    stale = Browser(first)
    challenge = stale.login("admin")[2]
    sql("UPDATE users SET session_version=session_version+1, mfa_last_step=NULL WHERE username='admin'")
    stale.request("/auth/mfa.php", dict(csrf_token=csrf(challenge), mfa_code=otp(secret)))
    assert stale.request("/auth/security.php")[0] == 403

    # The other administrators must enroll too.
    other = Browser(second)
    page = other.login("secondadmin")[2]
    assert other.request("/admin/admin.php")[0] == 403
    response = other.request("/auth/mfa_enroll.php", dict(csrf_token=csrf(page), mfa_code=otp(seed(page))))
    assert response[0] == 200 and "recovery-code-list" in response[2]
    assert other.request("/auth/security.php")[0] == 200


def exercise_p02(first, instrument, sql):
    """Measure the P02 hash placement with the opt-in instrumentation."""
    guest = Browser(first)
    user = Browser(first)
    user.login("p02")
    paste = dict(input_topic="p02", input_text="body", input_language="Plaintext")

    page = guest.request("/pastebin.php")[2]
    clear_instrument(instrument)
    assert guest.request("/submit.php", dict(paste, visibility="private", protection_password="secret",
                                             csrf_token=csrf(page)))[0] == 403
    assert not [event for event in instrument_events(instrument) if event["event"] == "protection_hash"]

    page = guest.request("/pastebin.php")[2]
    clear_instrument(instrument)
    guest.request("/submit.php", dict(paste, visibility="public", protection_password="secret",
                                      captcha_answer="WRONG", csrf_token=csrf(page)))
    assert not [event for event in instrument_events(instrument) if event["event"] == "protection_hash"]

    page = user.request("/pastebin.php")[2]
    clear_instrument(instrument)
    assert user.request("/submit.php", dict(paste, visibility="unlisted", protection_password="secret",
                                            csrf_token=csrf(page)))[0] == 200
    protected_events = instrument_events(instrument)
    assert len([event for event in protected_events if event["event"] == "protection_hash"]) == 1
    protected_tx = [event for event in protected_events
                    if event["event"] == "transaction" and event["outcome"] == "commit"]
    assert len(protected_tx) == 1
    parent = sql("SELECT id FROM entries WHERE topic='p02' AND parent_id IS NULL "
                 "ORDER BY date DESC, id DESC LIMIT 1")
    assert parent
    unlock_page = user.request(f"/unlock.php?id={parent}")[2]
    assert user.request(f"/unlock.php?id={parent}", dict(csrf_token=csrf(unlock_page),
                                                         protection_password="secret"))[0] == 200

    page = user.request("/pastebin.php")[2]
    clear_instrument(instrument)
    assert user.request("/submit.php", dict(paste, visibility="public", parent_id=parent,
                                            protection_password="secret", csrf_token=csrf(page)))[0] == 200
    assert not [event for event in instrument_events(instrument) if event["event"] == "protection_hash"]

    page = user.request("/pastebin.php")[2]
    clear_instrument(instrument)
    assert user.request("/submit.php", dict(paste, visibility="public", csrf_token=csrf(page)))[0] == 200
    unprotected_events = instrument_events(instrument)
    assert not [event for event in unprotected_events if event["event"] == "protection_hash"]
    unprotected_tx = [event for event in unprotected_events
                      if event["event"] == "transaction" and event["outcome"] == "commit"]
    assert len(unprotected_tx) == 1

    hash_ms = float(subprocess.check_output([
        "php", "-r",
        "$a=defined('PASSWORD_ARGON2ID')?PASSWORD_ARGON2ID:PASSWORD_DEFAULT;"
        "$s=microtime(true);password_hash('secret',$a);echo (microtime(true)-$s)*1000;",
    ], text=True))
    print("P02: protected commit %.3f ms, unprotected commit %.3f ms, single hash %.3f ms; "
          "hash calls rejected/inherited/protected = 0/0/1"
          % (protected_tx[0]["duration_ms"], unprotected_tx[0]["duration_ms"], hash_ms))


def main():
    if os.environ.get("OPNG_TEST_ALLOW_DATABASE_FIXTURES") != "1":
        raise SystemExit("Enable database fixtures on a disposable server first")
    host = os.environ.get("OPNG_TEST_DB_HOST", "127.0.0.1")
    port = os.environ.get("OPNG_TEST_DB_PORT", "3306")
    user = os.environ["OPNG_TEST_DB_USER"]
    password = os.environ.get("OPNG_TEST_DB_PASS", "")
    database = "opng_privacy_" + secrets.token_hex(6)

    def sql(query, use_db=True):
        args = ["mysql", "--no-defaults", "--protocol=TCP", "-h", host, "-P", port, "-u", user, "-NB"]
        return subprocess.run(args + ([database] if use_db else []), input=query, text=True,
                              env=dict(os.environ, MYSQL_PWD=password), check=True, stdout=subprocess.PIPE).stdout.strip()

    sql(f"CREATE DATABASE `{database}` CHARACTER SET utf8mb4", False)
    try:
        sql((ROOT/"database/schema.sql").read_text())
        hashed = subprocess.check_output(["php", "-r", "echo password_hash('fixture-pass',PASSWORD_DEFAULT);"], text=True)
        for name, role in [("admin", "admin"), ("writer", "user"), ("secondadmin", "admin"), ("p02", "user")]:
            sql(f"INSERT INTO users(username,email,password_hash,role) VALUES ('{name}','{name}@example.test','{hashed}','{role}')")
        with tempfile.TemporaryDirectory() as tmp:
            d = Path(tmp)
            shutil.copytree(ROOT/"src", d/"src", ignore=shutil.ignore_patterns("config.php"))
            shutil.copyfile(d/"src/config.example.php", d/"src/config.php")
            instrument = d/"instrument.jsonl"
            instrument.write_text("")
            env = dict(os.environ, OPNG_DB_HOST=f"{host}:{port}", OPNG_DB_NAME=database, OPNG_DB_USER=user,
                       OPNG_DB_PASS=password, OPNG_MFA_KEY=base64.b64encode(os.urandom(32)).decode(),
                       OPNG_TEST_INSTRUMENT="1", OPNG_TEST_INSTRUMENT_FILE=str(instrument))
            with server(d, env) as first, server(d, env) as second:
                exercise(first, second, sql, d)
                exercise_p02(first, instrument, sql)
    finally:
        sql(f"DROP DATABASE `{database}`", False)
    print("PASS: privacy, revoked identity, MFA cancellation, version checks and concurrent enrollment")


if __name__ == "__main__":
    main()
