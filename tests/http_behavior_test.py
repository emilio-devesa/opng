"""Opt-in HTTP regressions that submit the forms exactly as a visitor receives them.

Each scenario reads the rendered form, fills in the controls it offers and posts
them back, so a field that the server requires but the page never shows is a
failure. Requires the same disposable database settings as privacy_flow_test.py.
"""

import base64
import html.parser
import os
from pathlib import Path
import re
import secrets
import shutil
import subprocess
import tempfile
import urllib.error
import urllib.parse
import urllib.request

from privacy_flow_test import Browser, ROOT, otp, seed, server

PASSWORD = "fixture-pass"
CAPTCHA = "ABCDE"


class Page:
    def __init__(self, status, url, headers, html):
        self.status, self.url, self.headers, self.html = status, url, headers, html


class Forms(html.parser.HTMLParser):
    """Collect every form with its controls: name -> (value, required)."""

    def __init__(self, page):
        super().__init__()
        self.forms, self._form, self._select = [], None, None
        self.feed(page)

    def handle_starttag(self, tag, attributes):
        a = dict(attributes)
        if tag == "form":
            self._form = {"action": a.get("action", ""), "controls": {}}
            self.forms.append(self._form)
        elif self._form is None:
            return
        elif tag == "input" and a.get("name"):
            unchecked = a.get("type") in ("checkbox", "radio") and "checked" not in a
            self._add(a["name"], None if unchecked else a.get("value", ""), "required" in a, a.get("value", "on"))
        elif tag == "textarea" and a.get("name"):
            self._add(a["name"], "", "required" in a)
        elif tag == "select" and a.get("name"):
            self._select = a["name"]
            self._add(a["name"], None, "required" in a)
        elif tag == "option" and self._select:
            control = self._form["controls"][self._select]
            if control["value"] is None or "selected" in a:
                control["value"] = a.get("value", "")

    def handle_endtag(self, tag):
        if tag == "form":
            self._form = None
        elif tag == "select":
            self._select = None

    def _add(self, name, value, required, checked_value=None):
        known = self._form["controls"].get(name)
        if known is None or known["value"] is None:
            self._form["controls"][name] = {"value": value, "required": required, "checked": checked_value}


class Client(Browser):
    def open(self, path, data=None, method=None):
        payload = None if data is None else urllib.parse.urlencode(data).encode()
        request = urllib.request.Request(self.base + path, payload, method=method)
        try:
            response = self.http.open(request, timeout=15)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            return Page(response.status, response.geturl(), response.headers, response.read().decode())

    def submit(self, page, action, match=None, **values):
        """Submit the form that posts to `action`. True ticks a checkbox."""
        current = urllib.parse.urlsplit(page.url)
        for form in Forms(page.html).forms:
            controls = form["controls"]
            # Like a browser, a form without an action posts to its own page.
            target = urllib.parse.urljoin(current.path, form["action"]) if form["action"] else \
                current.path + (f"?{current.query}" if current.query else "")
            if target.split("?")[0].endswith("/" + action) and all(
                    controls.get(k, {}).get("value") == v for k, v in (match or {}).items()):
                break
        else:
            raise AssertionError(f"{page.url} has no form for {action} {match or ''}")
        data = {name: c["value"] for name, c in controls.items() if c["value"] is not None}
        for name, value in values.items():
            assert name in controls, f"{page.url}: the {action} form does not offer '{name}'"
            data[name] = controls[name]["checked"] if value is True else value
        missing = [name for name, c in controls.items() if c["required"] and not data.get(name)]
        assert not missing, f"{page.url}: required controls left empty: {missing}"
        return self.open(target, data)


class Site:
    def __init__(self, base, sql, directory):
        self.base, self.sql, self.directory = base, sql, directory

    def client(self):
        return Client(self.base)

    def user(self, name):
        client = self.client()
        client.submit(client.open("/auth/login.php"), "login.php", email=f"{name}@example.test", password=PASSWORD)
        return client

    def admin(self, name="admin"):
        """Sign in as an administrator, enrolling the second factor if needed."""
        client = self.client()
        page = client.submit(client.open("/auth/login.php"), "login.php",
                             email=f"{name}@example.test", password=PASSWORD)
        if "mfa-secret-key" in page.html:
            client.secret = seed(page.html)
            page = client.submit(page, "mfa_enroll.php", mfa_code=otp(client.secret))
            assert "recovery-code-list" in page.html, "administrator enrollment failed"
        return client

    def solve_captcha(self, client):
        """Give this synthetic session a known image challenge."""
        sid = urllib.parse.unquote(next(c.value for c in client.cookies if c.name == "opng_session"))
        subprocess.run(["php", "-d", f"session.save_path={self.directory}", "-r",
                        'require "includes/captcha.php"; session_id($argv[1]); session_start();'
                        f' captcha_issue_image("{CAPTCHA}");', sid], cwd=self.directory/"src", check=True)
        return CAPTCHA

    def paste(self, client, **values):
        page = client.open("/pastebin.php")
        fields = {"input_topic": "topic", "input_text": "text", **values}
        page = client.submit(page, "submit.php", **fields)
        assert page.status == 200 and "/view.php?id=" in page.url, (page.status, page.url)
        return urllib.parse.parse_qs(urllib.parse.urlsplit(page.url).query)["id"][0]


SCENARIOS = []


def scenario(function):
    SCENARIOS.append(function)
    return function


@scenario
def security_headers_reach_every_page(site):
    """ROB-38: output before the layout made PHP drop the headers of the home page."""
    client = site.client()
    for path in ("/index.php", "/pastebin.php", "/auth/login.php", "/error.php"):
        headers = client.open(path).headers
        for name in ("Content-Security-Policy", "X-Frame-Options", "Permissions-Policy",
                     "Cross-Origin-Opener-Policy", "Cross-Origin-Resource-Policy", "X-Request-ID"):
            assert len(headers.get_all(name) or []) == 1, (path, name, headers.get_all(name))


@scenario
def guests_can_reply(site):
    """ROB-24: the reply form must offer the CAPTCHA that submit.php requires."""
    owner, guest = site.user("writer"), site.client()
    parent = site.paste(owner, input_topic="guest reply")
    page = guest.open(f"/view.php?id={parent}&tab=reply")
    assert "refresh-captcha.js" in page.html
    guest.submit(page, "submit.php", input_text="first", captcha_answer="WRONG")
    replies = f"SELECT COUNT(*) FROM entries WHERE parent_id='{parent}'"
    assert site.sql(replies) == "0"
    page = guest.open(f"/view.php?id={parent}&tab=reply")
    answer = site.solve_captcha(guest)
    page = guest.submit(page, "submit.php", input_text="second", captcha_answer=answer)
    assert page.status == 200 and site.sql(replies) == "1"
    # The accessible challenge returns to the same reply form.
    page = guest.open(f"/view.php?id={parent}&tab=reply")
    link = html.unescape(re.search(r'class="captcha-mode-link" href="([^"]+)"', page.html)[1])
    page = guest.open("/" + link)
    left, right = re.search(r"data-captcha-question>(\d+) \+ (\d+)", page.html).groups()
    assert f"id={parent}" in page.url and "tab=reply" in page.url
    guest.submit(page, "submit.php", input_text="third", captcha_answer=str(int(left) + int(right)))
    assert site.sql(replies) == "2"
    # Signed-in users are not asked for one.
    assert "captcha_answer" not in owner.open(f"/view.php?id={parent}&tab=reply").html


@scenario
def administrators_can_purge_expired_threads(site):
    """ROB-26: the purge form must offer the confirmation and credentials it requires."""
    owner, admin = site.user("writer"), site.admin()
    old, recent = site.paste(owner, input_topic="old"), site.paste(owner, input_topic="recent")
    site.sql(f"UPDATE entries SET deleted_at=UTC_TIMESTAMP() - INTERVAL 30 DAY WHERE id='{old}'")
    site.sql(f"UPDATE entries SET deleted_at=UTC_TIMESTAMP() WHERE id='{recent}'")
    page = admin.open("/admin/trash.php")
    page = admin.submit(page, "trash_action.php", {"action": "purge_expired"},
                        confirm_purge=True, current_password=PASSWORD, mfa_code=otp(admin.secret))
    assert page.url.endswith("/admin/trash.php?msg=purged_expired"), page.url
    assert site.sql(f"SELECT id FROM entries WHERE id IN ('{old}','{recent}')") == recent
    site.sql(f"UPDATE entries SET deleted_at=NULL WHERE id='{recent}'")


def main():
    if os.environ.get("OPNG_TEST_ALLOW_DATABASE_FIXTURES") != "1":
        raise SystemExit("Enable database fixtures on a disposable server first")
    host = os.environ.get("OPNG_TEST_DB_HOST", "127.0.0.1")
    port = os.environ.get("OPNG_TEST_DB_PORT", "3306")
    user = os.environ["OPNG_TEST_DB_USER"]
    password = os.environ.get("OPNG_TEST_DB_PASS", "")
    database = "opng_http_" + secrets.token_hex(6)

    def sql(query, use_db=True):
        args = ["mysql", "--no-defaults", "--protocol=TCP", "-h", host, "-P", port, "-u", user, "-NB"]
        return subprocess.run(args + ([database] if use_db else []), input=query, text=True,
                              env=dict(os.environ, MYSQL_PWD=password), check=True, stdout=subprocess.PIPE).stdout.strip()

    failed = []
    sql(f"CREATE DATABASE `{database}` CHARACTER SET utf8mb4", False)
    try:
        sql((ROOT/"database/schema.sql").read_text())
        hashed = subprocess.check_output(["php", "-r", f"echo password_hash('{PASSWORD}',PASSWORD_DEFAULT);"], text=True)
        for name, role in [("admin", "admin"), ("writer", "user"), ("reader", "user")]:
            sql("INSERT INTO users(username,email,password_hash,role) "
                f"VALUES ('{name}','{name}@example.test','{hashed}','{role}')")
        with tempfile.TemporaryDirectory() as tmp:
            directory = Path(tmp)
            shutil.copytree(ROOT/"src", directory/"src", ignore=shutil.ignore_patterns("config.php"))
            shutil.copyfile(directory/"src/config.example.php", directory/"src/config.php")
            env = dict(os.environ, OPNG_DB_HOST=f"{host}:{port}", OPNG_DB_NAME=database, OPNG_DB_USER=user,
                       OPNG_DB_PASS=password, OPNG_MFA_KEY=base64.b64encode(os.urandom(32)).decode())
            with server(directory, env) as base:
                for check in SCENARIOS:
                    # Scenarios share the server but not the rate-limit budgets.
                    sql("DELETE FROM rate_limits")
                    label = check.__name__.replace("_", " ")
                    try:
                        check(Site(base, sql, directory))
                        print(f"PASS: {label}")
                    except AssertionError as error:
                        failed.append(label)
                        print(f"FAIL: {label}: {error}")
    finally:
        sql(f"DROP DATABASE `{database}`", False)
    if failed:
        raise SystemExit(1)
    print("HTTP behavior passed: every scenario used the rendered forms.")


if __name__ == "__main__":
    main()
