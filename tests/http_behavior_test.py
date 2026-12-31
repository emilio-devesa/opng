# SPDX-License-Identifier: GPL-2.0-or-later
"""Opt-in HTTP regressions that submit the forms exactly as a visitor receives them.

Each scenario reads the rendered form, fills in the controls it offers and posts
them back, so a field that the server requires but the page never shows is a
failure. Requires the same disposable database settings as privacy_flow_test.py.
"""

import base64
import email
import html.parser
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import socket
import socketserver
import subprocess
import tempfile
import threading
import time
import traceback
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
        self.forms, self._form, self._select, self._textarea = [], None, None, None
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
        elif tag == "button" and a.get("name"):
            self._add(a["name"], None, False, a.get("value", ""))
        elif tag == "textarea" and a.get("name"):
            self._textarea = a["name"]
            self._add(a["name"], "", "required" in a)
        elif tag == "select" and a.get("name"):
            self._select = a["name"]
            self._add(a["name"], None, "required" in a)
        elif tag == "option" and self._select:
            control = self._form["controls"][self._select]
            if control["value"] is None or "selected" in a:
                control["value"] = a.get("value", "")

    def handle_data(self, data):
        if self._textarea:
            self._form["controls"][self._textarea]["value"] += data

    def handle_endtag(self, tag):
        if tag == "form":
            self._form = None
        elif tag == "textarea" and self._textarea:
            # Browsers ignore one line break right after the opening tag.
            control = self._form["controls"][self._textarea]
            control["value"], self._textarea = control["value"].removeprefix("\n"), None
        elif tag == "select":
            self._select = None

    def _add(self, name, value, required, checked_value=None):
        known = self._form["controls"].get(name)
        if known is None or known["value"] is None:
            self._form["controls"][name] = {"value": value, "required": required, "checked": checked_value}
        else:
            # A checkbox after a hidden field that stands for the unticked box.
            known["checked"] = checked_value


def offered(page, action):
    """What the form that posts to `action` contains, as the visitor finds it."""
    form = next(form for form in Forms(page.html).forms if form["action"] == action)
    return {name: control["value"] for name, control in form["controls"].items()}


def links(page):
    """The texts of the links in a page."""
    return {html.unescape(text.strip()) for text in re.findall(r"<a [^>]*>([^<]*)</a>", page.html)}


def reason(page):
    """The message with which a form was shown again."""
    found = re.search(r'id="form-error" role="alert" data-i18n="(\w+)">[^<]+<', page.html)
    return found and found[1]


class Mailbox(socketserver.StreamRequestHandler):
    """SMTP server that keeps the messages; `delay` makes every session slow."""
    messages, delay = [], 0

    def handle(self):
        time.sleep(self.delay)
        self.wfile.write(b"220 fixture\r\n")
        while line := self.rfile.readline():
            command = line[:4].upper()
            if command == b"DATA":
                self.wfile.write(b"354 go\r\n")
                lines = iter(self.rfile.readline, b".\r\n")
                self.messages.append(email.message_from_bytes(b"".join(lines)))
            self.wfile.write(b"221 bye\r\n" if command == b"QUIT" else b"250 ok\r\n")

    @classmethod
    def wait(cls, count):
        for _ in range(100):
            if len(cls.messages) >= count:
                return cls.messages
            time.sleep(.05)
        raise AssertionError(f"{len(cls.messages)} messages were delivered instead of {count}")


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *_):
        return None


class Client(Browser):
    def __init__(self, base, address=None):
        super().__init__(base)
        self.direct = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(self.cookies))
        if address:
            self.http.addheaders.append(("X-Forwarded-For", address))

    def open(self, path, data=None, method=None, follow=True):
        payload = None if data is None else urllib.parse.urlencode(data).encode()
        request = urllib.request.Request(self.base + path, payload, method=method)
        try:
            response = (self.http if follow else self.direct).open(request, timeout=15)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            return Page(response.status, response.geturl(), response.headers, response.read().decode())

    def submit(self, page, action, match=None, /, follow=True, **values):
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
        return self.open(target, data, follow=follow)


class Site:
    def __init__(self, base, keyless, sql, directory):
        self.base, self.keyless, self.sql, self.directory = base, keyless, sql, directory
        self.secrets = {}

    def client(self, address=None):
        """A new visitor, optionally from another network address."""
        return Client(self.base, address)

    def login(self, client, name, password=PASSWORD):
        return client.submit(client.open("/auth/login.php"), "login.php", email=f"{name}@example.test", password=password)

    def user(self, name):
        client = self.client()
        self.login(client, name)
        return client

    def code(self, name="admin"):
        """A valid code. Forgetting the last one avoids waiting for the next period."""
        self.sql(f"UPDATE users SET mfa_last_step=NULL WHERE username='{name}'")
        return otp(self.secrets[name])

    def admin(self, name="admin"):
        """Sign in as an administrator, enrolling the second factor if needed."""
        client = self.client()
        page = self.login(client, name)
        if "mfa-secret-key" in page.html:
            self.secrets[name] = seed(page.html)
            page = client.submit(page, "mfa_enroll.php", mfa_code=otp(self.secrets[name]))
            assert "recovery-code-list" in page.html, "administrator enrollment failed"
        else:
            page = client.submit(page, "mfa.php", mfa_code=self.code(name))
            assert page.url.endswith("/index.php"), page.url
        return client

    def trash(self, client, entry, **credentials):
        page = client.open(f"/view.php?id={entry}")
        return client.submit(page, "drop_id.php", confirm_delete=True, current_password=PASSWORD, **credentials)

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
        # A protected paste asks even its author for the password.
        assert page.status == 200 and re.search(r"/(view|unlock)\.php\?id=", page.url), (page.status, page.url)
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
def reading_does_not_start_a_session(site):
    """PERF-23: every page that a crawler visited left a session file behind."""
    entry = site.paste(site.user("writer"))
    reading = ["/index.php"] * 20 + [f"/view.php?id={entry}", "/view.php?id=missing", "/error.php", "/404.php"]
    before = set(site.directory.glob("sess_*"))
    for path in reading:
        page = site.client().open(path)
        assert "Set-Cookie" not in page.headers and "no-store" in page.headers["Cache-Control"], path
    assert set(site.directory.glob("sess_*")) == before
    # The forms still get one, and nothing is saved without its token.
    count = "SELECT COUNT(*) FROM entries"
    for path in ("/pastebin.php", f"/view.php?id={entry}&tab=reply"):
        guest = site.client()
        page, saved = guest.open(path), int(site.sql(count))
        for token, expected in (("0" * 64, 0), (offered(page, "submit.php")["csrf_token"], 1)):
            guest.submit(page, "submit.php", input_topic="guest", input_text="text", csrf_token=token,
                         captcha_answer=site.solve_captcha(guest))
            assert int(site.sql(count)) == saved + expected, (path, expected)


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
                        confirm_purge=True, current_password=PASSWORD, mfa_code=site.code())
    assert page.url.endswith("/admin/trash.php?msg=purged_expired"), page.url
    assert site.sql(f"SELECT id FROM entries WHERE id IN ('{old}','{recent}')") == recent
    site.sql(f"UPDATE entries SET deleted_at=NULL WHERE id='{recent}'")


@scenario
def a_revoked_session_loses_its_identity_at_once(site):
    """SEC-35: some pages read the account before the database revoked it."""
    revoke = "UPDATE users SET session_version=session_version+1 WHERE username='writer'"
    private = site.paste(site.user("writer"), visibility="private", protection_password="secret")
    for path in (f"/view.php?id={private}", f"/unlock.php?id={private}"):
        client = site.user("writer")
        site.sql(revoke)
        assert client.open(path).status == 404, path
    client = site.user("writer")
    page = client.open("/auth/change_password.php")
    before = site.sql("SELECT password_hash FROM users WHERE username='writer'")
    site.sql(revoke)
    client.submit(page, "change_password.php", current_password=PASSWORD,
                  new_password="another-long-password", confirm_password="another-long-password")
    assert site.sql("SELECT password_hash FROM users WHERE username='writer'") == before


WRITTEN = {"input_topic": "kept topic", "input_text": "\n  kept <text> &amp;\n", "input_language": "Python",
           "visibility": "unlisted", "expiry": "1d"}


def kept(page, action, **expected):
    """The form still has what the author wrote."""
    form = offered(page, action)
    assert {name: form[name] for name in expected} == expected, form


@scenario
def a_rejected_paste_keeps_what_was_written(site):
    """UX-15: a wrong CAPTCHA discarded the text, the topic and the access options."""
    guest = site.client()
    page = guest.submit(guest.open("/pastebin.php"), "submit.php", protection_password="secret",
                        captcha_answer="WRONG", **WRITTEN)
    assert (page.status, reason(page)) == (400, "captcha_incorrect"), (page.status, page.url)
    kept(page, "submit.php", **WRITTEN)
    # The password is not repeated, and without it the paste is not published.
    assert "secret" not in page.html and offered(page, "submit.php")["protection_password"] == ""
    try:
        guest.submit(page, "submit.php", captcha_answer="WRONG")
        raise SystemExit("the password was not required again")
    except AssertionError as error:
        assert "protection_password" in str(error), error
    page = guest.submit(page, "submit.php", protection_password="secret", captcha_answer=site.solve_captcha(guest))
    assert "/unlock.php?id=" in page.url, page.url
    stored = "SELECT CONCAT_WS('|',topic,HEX(text),language,visibility,expires_at IS NOT NULL,protection_hash IS NOT NULL) " \
             "FROM entries WHERE topic='kept topic'"
    assert site.sql(stored) == f"kept topic|{WRITTEN['input_text'].encode().hex().upper()}|Python|unlisted|1|1"

    # A reply keeps its thread too, and its challenge returns to the reply form.
    parent = site.paste(site.user("writer"))
    page = guest.submit(guest.open(f"/view.php?id={parent}&tab=reply"), "submit.php", input_text="my reply", captcha_answer="WRONG")
    kept(page, "submit.php", input_text="my reply", parent_id=parent)
    link = html.unescape(re.search(r'class="captcha-mode-link" href="([^"]+)"', page.html)[1])
    page = guest.open("/" + link)
    assert page.url.endswith(f"/view.php?tab=reply&id={parent}"), page.url


@scenario
def an_expired_session_keeps_what_was_written(site):
    """UX-15: the author was sent to the sign-in form and lost the text."""
    author = site.user("writer")
    written = dict(WRITTEN, input_topic="late topic", visibility="private")
    page = author.open("/pastebin.php")
    site.sql("UPDATE users SET session_version=session_version+1 WHERE username='writer'")
    page = author.submit(page, "submit.php", **written)
    assert reason(page) == "error_form_expired", page.url
    kept(page, "submit.php", **written)
    # The visitor can no longer publish it as private, and it does not become public.
    page = author.submit(page, "submit.php", captcha_answer="WRONG")
    assert (page.status, reason(page)) == (403, "error_private_requires_login"), (page.status, reason(page))
    kept(page, "submit.php", **written)
    site.login(author, "writer")  # in another tab
    page = author.submit(page, "submit.php", captcha_answer="WRONG")
    assert reason(page) == "error_form_expired"
    page = author.submit(page, "submit.php")
    assert "/view.php?id=" in page.url
    assert site.sql("SELECT CONCAT_WS('|',u.username,e.visibility) FROM entries e JOIN users u ON u.id=e.user_id "
                    "WHERE topic='late topic'") == "writer|private"

    entry = site.paste(author)
    page = author.open(f"/view.php?id={entry}&tab=edit")
    site.sql("UPDATE users SET session_version=session_version+1 WHERE username='writer'")
    page = author.submit(page, "update.php", input_text="late edit")
    kept(page, "update.php", input_text="late edit", input_ID=entry)
    assert site.sql(f"SELECT text FROM entries WHERE id='{entry}'") == "text"


@scenario
def limits_are_explained(site):
    """ROB-34: long topics and texts got a generic answer, and invalid UTF-8 an internal error."""
    user, limit = site.user("writer"), 1024 * 1024
    for topic, text, expected in (
            ("例" * 85, "x", None), ("例" * 86, "x", "error_topic_too_large"), ("例" * 200, "x", "error_topic_too_large"),
            ("limit", "x" * limit, None), ("limit", "x" * (limit + 1), "error_text_too_large"),
            ("limit", "x" * (limit + 2), "error_text_too_large"),
            (b"\xff", "x", "error_invalid_encoding"), ("limit", b"\xff", "error_invalid_encoding")):
        page = user.submit(user.open("/pastebin.php"), "submit.php", input_topic=topic, input_text=text)
        case = (len(topic), len(text), page.status, page.url)
        assert reason(page) == expected, case
        assert page.status == (400 if expected else 200), case


@scenario
def crossed_edits_do_not_overwrite_each_other(site):
    """ROB-35: the last of two people to save silently replaced the text of the other."""
    owner, admin = site.user("writer"), site.admin()
    entry = site.paste(owner, input_text="original")
    form, text = f"/view.php?id={entry}&tab=edit", f"SELECT text FROM entries WHERE id='{entry}'"
    mine, theirs = owner.open(form), admin.open(form)
    admin.submit(theirs, "update.php", input_text="by the administrator")
    page = owner.submit(mine, "update.php", input_text="by the author")
    assert (page.status, reason(page)) == (409, "error_edit_conflict"), (page.status, page.url)
    assert site.sql(text) == "by the administrator" and "<code>by the administrator</code>" in page.html
    kept(page, "update.php", input_text="by the author")
    # Saving again is a decision taken after seeing the other version.
    assert "/view.php" in owner.submit(page, "update.php").url and site.sql(text) == "by the author"
    # A double click on the button is not a conflict.
    mine = owner.open(form)
    for _ in range(2):
        assert "/view.php" in owner.submit(mine, "update.php", input_text="twice").url

    # The access options count: an old form does not publish it again.
    mine = owner.open(form)
    admin.submit(admin.open(form), "update.php", visibility="private")
    page = owner.submit(mine, "update.php", input_text="with the old options")
    assert (page.status, reason(page)) == (409, "error_edit_conflict"), (page.status, page.url)
    assert site.sql(f"SELECT visibility FROM entries WHERE id='{entry}'") == "private"

    # A password set meanwhile protects the text here as well.
    admin.submit(admin.open(form), "update.php", input_text="now protected", protection_password="secret")
    page = owner.submit(page, "update.php")
    assert (page.status, reason(page)) == (403, "error_protection_required"), (page.status, page.url)
    assert "now protected" not in page.html
    kept(page, "update.php", input_text="with the old options")
    unlock = owner.open(f"/unlock.php?id={entry}")
    owner.submit(unlock, "unlock.php", protection_password="secret")
    page = owner.submit(page, "update.php")
    assert reason(page) == "error_edit_conflict" and "<code>now protected</code>" in page.html
    owner.submit(page, "update.php")
    assert site.sql(text) == "with the old options"


@scenario
def trashed_and_expired_pastes_cannot_be_edited(site):
    """SEC-33: a form opened before the removal still saved its changes."""
    owner = site.user("writer")
    for column in ("deleted_at", "expires_at"):
        entry = site.paste(owner, input_text="original")
        page = owner.open(f"/view.php?id={entry}&tab=edit")
        site.sql(f"UPDATE entries SET {column}=UTC_TIMESTAMP() - INTERVAL 1 HOUR WHERE id='{entry}'")
        page = owner.submit(page, "update.php", input_text="changed")
        assert page.status == 404, (column, page.status)
        assert site.sql(f"SELECT text FROM entries WHERE id='{entry}'") == "original", column


@scenario
def editing_somebody_elses_paste_is_audited(site):
    """SEC-34: an administrator could change a paste without leaving a trace."""
    owner, admin = site.user("writer"), site.admin()
    entry = site.paste(owner)
    trace = f"SELECT u.username FROM audit_log a JOIN users u ON u.id=a.actor_id WHERE action='entry.update' AND target='{entry}'"
    for client, text, expected in ((owner, "by the author", ""), (admin, "by the administrator", "admin")):
        client.submit(client.open(f"/view.php?id={entry}&tab=edit"), "update.php", input_text=text)
        assert site.sql(f"SELECT text FROM entries WHERE id='{entry}'") == text
        assert site.sql(trace) == expected, (text, site.sql(trace))


@scenario
def only_administrators_restore_what_they_removed(site):
    """SEC-32: the author could restore a thread that moderation had removed."""
    owner, admin = site.user("writer"), site.admin()
    entry = site.paste(owner, input_topic="moderated")
    state = f"SELECT deleted_at IS NULL FROM entries WHERE id='{entry}'"

    # The author removes and restores their own thread.
    site.trash(owner, entry)
    own_trash = owner.open("/auth/trash.php")
    owner.submit(own_trash, "trash_action.php", {"input_ID": entry})
    assert site.sql(state) == "1"

    site.trash(admin, entry, mfa_code=site.code())
    assert site.sql(state) == "0"
    page = owner.open("/auth/trash.php")
    assert "trash_removed_by_admin" in page.html and f'value="{entry}"' not in page.html
    # A form from before the removal does not help.
    assert owner.submit(own_trash, "trash_action.php", {"input_ID": entry}).status == 403
    assert site.sql(state) == "0"
    admin.submit(admin.open("/admin/trash.php"), "trash_action.php", {"input_ID": entry, "action": "restore"})
    assert site.sql(state) == "1"


@scenario
def replies_outlive_the_account_that_started_the_thread(site):
    """ROB-27: nobody could delete them, and the trash and its purge ignored them."""
    reader, admin = site.user("reader"), site.admin()
    site.sql("INSERT INTO users(username,email,password_hash) SELECT 'leaver','leaver@example.test',password_hash "
             "FROM users WHERE username='writer'")
    thread = site.paste(site.user("leaver"), input_topic="abandoned")
    reader.submit(reader.open(f"/view.php?id={thread}&tab=reply"), "submit.php", input_text="still here")
    reply = site.sql(f"SELECT id FROM entries WHERE parent_id='{thread}'")
    admin.submit(admin.open("/admin/admin.php"), "user_action.php", {"delete_mode": "preserve"},
                 admin_record_number=site.sql("SELECT id FROM users WHERE username='leaver'"), action=True,
                 delete_mode="delete_entries", confirm_action=True, current_password=PASSWORD, mfa_code=site.code())
    assert site.sql(f"SELECT COUNT(*) FROM entries WHERE id='{thread}'") == "0"
    assert "still here" in reader.open(f"/view.php?id={reply}").html
    site.trash(reader, reply)
    assert f'value="{reply}"' in reader.open("/auth/trash.php").html
    admin.submit(admin.open("/admin/trash.php"), "trash_action.php", {"input_ID": reply, "action": "purge"},
                 confirm_purge=True, current_password=PASSWORD, mfa_code=site.code())
    assert site.sql(f"SELECT COUNT(*) FROM entries WHERE id='{reply}'") == "0"
    assert site.sql("SELECT used_bytes=(SELECT SUM(OCTET_LENGTH(text)) FROM entries) AND "
                    "used_entries=(SELECT COUNT(*) FROM entries) FROM storage_counters WHERE counter_key='global'") == "1"


@scenario
def the_form_says_what_happens_to_expired_text(site):
    """SEC-40: the text of an expired paste stays stored unless the operator decides otherwise."""
    page = site.client().open("/pastebin.php").html
    assert "expiry_note_kept" in page and "expiry_note_deleted" not in page
    page = Client(site.keyless).open("/pastebin.php").html  # OPNG_EXPIRED_RETENTION_DAYS=30
    assert "expiry_note_kept" not in page and re.search(r'expiry_note_deleted">[^<]+</span> 30</p>', page)


@scenario
def a_full_quota_does_not_look_like_an_outage(site):
    """ROB-30: guests could fill the quota, and then the health check failed."""
    owner, guest, quota = site.user("writer"), site.client(), 10 * 1024 ** 3

    def publish(client, used):
        site.sql(f"UPDATE storage_counters SET used_bytes={used} WHERE counter_key='global'")
        page = client.open("/pastebin.php")
        captcha = {"captcha_answer": site.solve_captcha(client)} if client is guest else {}
        return client.submit(page, "submit.php", input_topic="quota", input_text="text", **captcha)

    try:
        for used, health, for_guest, for_account in (
                (quota // 2, {"status": "ok"}, "/view.php", "/view.php"),
                (quota * 95 // 100, {"status": "ok", "storage": "low"}, "error_guest_storage_quota", "/view.php"),
                (quota, {"status": "ok", "storage": "low"}, "error_global_storage_quota", "error_global_storage_quota")):
            for client, expected in ((guest, for_guest), (owner, for_account)):
                page = publish(client, used)
                assert expected in (urllib.parse.urlsplit(page.url).path, reason(page)), (expected, used, page.url)
            page = guest.open("/healthz.php")
            assert page.status == 200 and json.loads(page.html) == health, (used, page.status, page.html)
    finally:
        site.sql("UPDATE storage_counters SET used_bytes=(SELECT SUM(OCTET_LENGTH(text)) FROM entries) "
                 "WHERE counter_key='global'")


@scenario
def the_dashboard_survives_and_reports_wrong_totals(site):
    """ROB-33: it divided by the counter. ROB-29: backups failed without a warning."""
    admin = site.admin()
    assert not re.search("admin_counters_mismatch|admin_backup_limit_warning", admin.open("/admin/admin.php").html)
    site.sql("DELETE FROM admin_metrics_cache; "
             f"UPDATE storage_counters SET used_entries=0, used_bytes={200 * 1024 ** 2} WHERE counter_key='global'")
    try:
        page = admin.open("/admin/admin.php")
        assert page.status == 200 and "admin_counters_mismatch" in page.html, page.status
        assert re.search(r"admin_backup_limit_warning.*?</span> 78%</p>", page.html)
    finally:
        site.sql("DELETE FROM admin_metrics_cache; UPDATE storage_counters SET used_entries=(SELECT COUNT(*) FROM "
                 "entries), used_bytes=(SELECT SUM(OCTET_LENGTH(text)) FROM entries) WHERE counter_key='global'")


@scenario
def the_panel_offers_the_sample_data_only_if_it_can_be_loaded(site):
    """HYG-20: published versions do not include the tool that the dialog asks to run."""
    admin, tool = site.admin(), site.directory/"tools/seed.php"
    assert "admin-backup-dialog" in (page := admin.open("/admin/admin.php").html) and "admin-seed-dialog" not in page
    tool.parent.mkdir()
    try:
        tool.touch()
        assert "admin-seed-dialog" in admin.open("/admin/admin.php").html
    finally:
        shutil.rmtree(tool.parent)


@scenario
def the_history_hides_entries_that_the_visitor_cannot_open(site):
    """SEC-47: the topics of private replies were listed to everybody."""
    owner, reader, guest = site.user("writer"), site.user("reader"), site.client()
    root = site.paste(owner, input_topic="open thread")
    page = reader.submit(reader.open(f"/view.php?id={root}&tab=reply"), "submit.php", input_topic="hidden reply",
                         input_text="reply")
    reply = urllib.parse.parse_qs(urllib.parse.urlsplit(page.url).query)["id"][0]
    # Threads linked before replies inherited their access can mix both.
    site.sql(f"UPDATE entries SET visibility='private' WHERE id='{reply}'")
    second = f"/view.php?id={root}&tab=reply"
    owner.submit(owner.open(second), "submit.php", input_topic="shown reply", input_text="reply")
    for client, visible in ((guest, False), (owner, False), (reader, True), (site.admin(), True)):
        history = client.open(f"/view.php?id={root}&tab=history").html
        assert "shown reply" in history
        assert ("hidden reply" in history) == visible
    # Later pages look up the topic of a root that they do not list.
    site.sql(f"UPDATE entries SET visibility='private', topic='hidden root' WHERE id='{root}'")
    first = json.dumps({"date": site.sql(f"SELECT date FROM entries WHERE id='{root}'"), "id": root})
    cursor = base64.urlsafe_b64encode(first.encode()).decode().rstrip("=")
    shown = site.sql(f"SELECT id FROM entries WHERE topic LIKE '%shown reply'")
    for client, visible in ((guest, False), (reader, False), (owner, True), (site.admin(), True)):
        history = client.open(f"/view.php?id={shown}&tab=history&cursor={cursor}")
        assert history.status == 200 and "shown reply" in history.html
        assert ("hidden root" in history.html) == visible


@scenario
def six_digit_codes_have_a_budget_per_account(site):
    """SEC-37: every new address, even inside one IPv6 network, had its own attempts."""
    site.admin()
    def attempt(address, code):
        client = site.client(address)
        page = client.submit(site.login(client, "admin"), "mfa.php", mfa_code=code)
        return page.status, *re.findall(r'data-i18n="(error_mfa\w+)"', page.html)
    wrong, limited = (403, "error_mfa_code"), (429, "error_mfa_rate_limit")
    for host in range(5):
        assert attempt(f"2001:db8:1:1::{host}", "000000") == wrong
    assert attempt("2001:db8:1:1:ffff::1", "000000") == limited
    for network in range(5):
        assert attempt(f"2001:db8:2:{network}::1", "000000") == wrong
    # The right code, from an address that has not failed yet.
    assert attempt("203.0.113.5", site.code()) == limited


@scenario
def an_authentication_code_works_once(site):
    """SEC-45: a code stayed valid for up to 90 seconds after its use."""
    site.admin()
    code = site.code()
    first, second = site.client(), site.client()
    assert first.submit(site.login(first, "admin"), "mfa.php", mfa_code=code).url.endswith("/index.php")
    page = second.submit(site.login(second, "admin"), "mfa.php", mfa_code=code)
    assert "error_mfa_code" in page.html and second.open("/auth/security.php").status == 403


@scenario
def every_administrator_sets_up_a_second_factor(site):
    """Without OPNG_MFA_KEY only the first one is stopped, so nobody else is locked out."""
    site.sql("INSERT INTO users(username,email,password_hash,role) SELECT 'deputy','deputy@example.test',password_hash,'admin' "
             "FROM users WHERE username='writer'")
    client = site.client()
    assert "mfa-secret-key" in site.login(client, "deputy").html
    assert client.open("/admin/admin.php").status == 403
    keyless = Client(site.keyless)
    assert site.login(keyless, "deputy").url.endswith("/index.php")
    assert keyless.open("/admin/admin.php").status == 200
    site.sql("UPDATE users SET mfa_enabled=0, mfa_secret=NULL WHERE username='admin'")
    keyless = Client(site.keyless)
    assert site.login(keyless, "admin").status == 503
    assert keyless.open("/admin/admin.php").status == 403
    site.sql("DELETE FROM users WHERE username='deputy'")


@scenario
def the_second_factor_changes_only_with_the_password(site):
    """SEC-36/ROB-39: a stolen session could enroll its own device."""
    admin = site.admin()
    old = site.secrets["admin"]
    stored = "SELECT CONCAT(mfa_enabled, ':', SHA2(mfa_secret, 256)) FROM users WHERE username='admin'"
    before = site.sql(stored)
    assert "mfa-secret-key" not in admin.open("/auth/security.php?enroll=1").html
    start = {"action": "start_enroll"}
    page = admin.submit(admin.open("/auth/security.php"), "security.php", start,
                        current_password="wrong", mfa_code=site.code())
    assert "mfa-secret-key" not in page.html and "error_reauth" in page.html
    page = admin.submit(admin.open("/auth/security.php"), "security.php", start,
                        current_password=PASSWORD, mfa_code=site.code())
    new = seed(page.html)
    # The current device keeps working until the new one is confirmed.
    page = admin.submit(page, "security.php", mfa_code="000000")
    assert seed(page.html) == new and site.sql(stored) == before
    site.admin()
    page = admin.submit(page, "security.php", mfa_code=otp(new))
    assert "recovery-code-list" in page.html
    site.secrets["admin"] = new
    client = site.client()
    assert "error_mfa_code" in client.submit(site.login(client, "admin"), "mfa.php", mfa_code=otp(old)).html
    site.admin()


def request_reset(site, client, name, answer=None):
    page = client.open("/auth/request_reset.php")
    return client.submit(page, "request_reset.php", email=f"{name}@example.test",
                         captcha_answer=answer or site.solve_captcha(client))


@scenario
def answers_do_not_reveal_which_accounts_exist(site):
    """SEC-38: sign-in hashed twice for unknown accounts; recovery waited for the mail server."""
    def seconds(name):
        client = site.client()
        page = client.open("/auth/login.php")
        start = time.monotonic()
        client.submit(page, "login.php", email=f"{name}@example.test", password="wrong")
        return time.monotonic() - start
    known, unknown = (min(seconds(name) for _ in range(5)) for name in ("reader", "nobody"))
    assert unknown < known * 1.5, f"known {known:.3f} s, unknown {unknown:.3f} s"

    Mailbox.delay = 2
    try:
        client, sent = site.client(), len(Mailbox.messages)
        page = client.open("/auth/request_reset.php")
        answer = site.solve_captcha(client)
        start = time.monotonic()
        page = client.submit(page, "request_reset.php", follow=False, email="reader@example.test", captcha_answer=answer)
        elapsed = time.monotonic() - start
        assert page.status == 303 and elapsed < 1, f"{page.status} after {elapsed:.3f} s"
        Mailbox.wait(sent + 1)
    finally:
        Mailbox.delay = 0


@scenario
def nobody_can_block_the_recovery_of_another_account(site):
    """SEC-39: wrong CAPTCHAs spent the hourly budget of the account."""
    sent = len(Mailbox.messages)
    for host in range(6):
        request_reset(site, site.client(f"198.51.100.{host}"), "reader", "WRONG")
    request_reset(site, site.client("203.0.113.9"), "reader")
    assert Mailbox.wait(sent + 1)[-1]["To"] == "reader@example.test"


@scenario
def usernames_are_unique_and_not_misleading(site):
    """ROB-32/SEC-48: a taken name gave a generic failure; "Guest" and "admin" were free to take."""
    def register(name, address):
        client = site.client(address)
        page = client.open("/auth/register.php")
        return client.submit(page, "register.php", username=name, email=f"{secrets.token_hex(6)}@example.test",
                             password="a-long-enough-password", captcha_answer=site.solve_captcha(client))
    count = site.sql("SELECT COUNT(*) FROM users")
    for index, name in enumerate(["writer", "WRITER", "Guest", "invité", "INVITE", "Ａｄｍｉｎ", "访客", "Anonymous"]):
        page = register(name, f"203.0.113.{index}")
        assert page.status == 409 and "error_username_unavailable" in page.html, (name, page.status)
        assert re.search(r'<input[^>]*name="username"[^>]*aria-invalid="true"', page.html), name
    assert site.sql("SELECT COUNT(*) FROM users") == count
    assert register("Guestbook", "203.0.113.99").status == 200
    assert site.sql("SELECT COUNT(*) FROM users WHERE username='Guestbook'") == "1"


@scenario
def a_new_password_can_cut_off_the_api_tokens(site):
    """SEC-46: tokens survived the reset of a stolen account."""
    active = "SELECT COUNT(*) FROM api_tokens t JOIN users u ON u.id=t.user_id WHERE username='reader' AND revoked_at IS NULL"
    def add_token():
        site.sql("INSERT INTO api_tokens(user_id,name,token_hash,scopes) SELECT id,'fixture',"
                 f"'{secrets.token_hex(32)}','read' FROM users WHERE username='reader'")
    def change(client, old, new, **choice):
        page = client.submit(client.open("/auth/change_password.php"), "change_password.php",
                             current_password=old, new_password=new, confirm_password=new, **choice)
        assert "password_changed" in page.html
    client = site.user("reader")
    assert "revoke_tokens" not in client.open("/auth/change_password.php").html
    add_token()
    change(client, PASSWORD, "a-second-password")
    assert site.sql(active) == "1"
    change(client, "a-second-password", "a-third-password", revoke_tokens=True)
    assert site.sql(active) == "0"

    add_token()
    sent = len(Mailbox.messages)
    visitor = site.client()
    request_reset(site, visitor, "reader")
    body = Mailbox.wait(sent + 1)[-1].get_payload(0).get_payload(decode=True).decode()
    link = re.search(r"https?://[^/]+(/\S+token=\w+)", body)[1]
    page = visitor.submit(visitor.open(link), "reset_password.php", password="a-fourth-password")
    assert "reset_success" in page.html or page.status == 200
    assert site.sql(active) == "0"
    assert site.login(site.client(), "reader", "a-fourth-password").url.endswith("/index.php")
    site.sql("UPDATE users r JOIN users w ON w.username='writer' SET r.password_hash=w.password_hash WHERE r.username='reader'")


@scenario
def every_title_finds_itself(site):
    """UX-16: words that the database does not index made the search find nothing."""
    token = "opng_" + secrets.token_hex(32)
    site.sql("INSERT INTO api_tokens(user_id,name,token_hash,scopes) SELECT id,'search',"
             f"SHA2('{token}',256),'read' FROM users WHERE username='writer'")
    writer, visitor, admin = site.user("writer"), site.client(), site.admin()
    visitor.http.addheaders.append(("Authorization", f"Bearer {token}"))
    titles = {"Notas de la reunion": ("search_ignored", "de, la"), "The best of Vim": ("search_ignored", "The, of"),
              "Go": ("search_prefix", "Go"), "例": ("search_prefix", "例"), "C++": ("search_prefix", "C++"),
              "50% & more_": ("search_ignored", "50"), "50%": ("search_prefix", "50%"), "Release notes": None}
    for title in titles:
        site.paste(writer, input_topic=title)
    for title, notice in titles.items():
        query = urllib.parse.quote(title)
        for page in (visitor.open(f"/index.php?q={query}"),
                     admin.open(f"/admin/admin.php?search_entries=1&entry_topic={query}")):
            assert title in links(page), (title, page.url)
            shown = re.search(r'role="status"><span data-i18n="(\w+)">[^<]+</span> ([^<]+)<', page.html)
            assert (shown and (shown[1], html.unescape(shown[2]))) == notice, (title, shown and shown.groups())
        for version in ("v1", "v2"):
            answer = json.loads(visitor.open(f"/api/{version}/entries?topic={query}").html)
            assert title in [entry["topic"] for entry in answer["data"]], (version, title)
    # The characters of LIKE are not wildcards.
    for query in ("%25", "R_"):
        assert not links(visitor.open(f"/index.php?q={query}")) & set(titles), query


@scenario
def only_public_entries_can_be_indexed(site):
    """SEC-51: search engines could list unlisted entries and account pages."""
    author, visitor = site.user("writer"), site.client()
    pages = {f"/view.php?id={site.paste(author)}": None, "/index.php": None, "/pastebin.php": None,
             f"/view.php?id={site.paste(author, visibility='unlisted')}": "noindex",
             f"/view.php?id={site.paste(author, protection_password='secret')}": "noindex",
             "/auth/login.php": "noindex", "/auth/register.php": "noindex"}
    for path, expected in pages.items():
        page = visitor.open(path)
        assert (page.status, page.headers["X-Robots-Tag"]) == (200, expected), (path, page.headers["X-Robots-Tag"])
    private = f"/view.php?id={site.paste(author, visibility='private')}"
    assert author.open(private).headers["X-Robots-Tag"] == "noindex"


@scenario
def head_answers_like_get(site):
    """ROB-37: availability monitors and link checkers got a 405."""
    client = site.client()
    entry = site.paste(site.user("writer"))
    for path in ("/index.php", "/pastebin.php", f"/view.php?id={entry}", "/view.php?id=missing", "/auth/login.php",
                 "/admin/admin.php", "/healthz.php", "/api/v2/entries", "/submit.php"):
        get, head = (client.open(path, method=method, follow=False) for method in ("GET", "HEAD"))
        assert get.status == head.status, (path, get.status, head.status)
        changing = ("Date", "X-Request-ID", "Set-Cookie")
        assert [h for h in get.headers.items() if h[0] not in changing] == \
               [h for h in head.headers.items() if h[0] not in changing], path
    address = urllib.parse.urlsplit(site.base)
    with socket.create_connection((address.hostname, address.port)) as raw:
        raw.sendall(b"HEAD /index.php HTTP/1.0\r\n\r\n")
        answer = raw.makefile("rb").read()
    assert b" 200 " in answer.split(b"\r\n")[0] and answer.endswith(b"\r\n\r\n"), answer[-200:]


@scenario
def the_trash_shows_every_thread(site):
    """UX-22: the list stopped at 100 threads, so the older ones could not be restored."""
    owner, admin = site.user("reader"), site.admin()
    # Every third thread was removed in the same second as the previous ones.
    site.sql("INSERT INTO entries(id,user_id,topic,language,text,date,root_id,depth,deleted_at,deleted_by) "
             "WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM n WHERE i<101) "
             "SELECT CONCAT('trash',LPAD(i,4,'0')),u.id,CONCAT('trashed ',i),'Plaintext','x',UTC_TIMESTAMP(),"
             "CONCAT('trash',LPAD(i,4,'0')),0,UTC_TIMESTAMP() - INTERVAL i DIV 3 MINUTE,u.id "
             "FROM n JOIN users u ON u.username='reader'")
    for client, directory in ((admin, "admin"), (owner, "auth")):
        seen, page = [], client.open(f"/{directory}/trash.php")
        while True:
            seen += dict.fromkeys(re.findall(r'name="input_ID" value="(trash\d+)"', page.html))
            older = re.search(r'href="(trash\.php\?cursor=[^"]+)" data-i18n="next"', page.html)
            if not older:
                break
            page = client.open(f"/{directory}/{html.unescape(older[1])}")
        assert len(seen) == len(set(seen)) == 101, (directory, len(seen), len(set(seen)))
        assert client.open(f"/{directory}/trash.php?cursor=nonsense").status == 400
    owner.submit(page, "trash_action.php", {"input_ID": seen[-1]})
    assert site.sql("SELECT id FROM entries WHERE id LIKE 'trash0%' AND deleted_at IS NULL") == seen[-1]
    site.sql("DELETE FROM entries WHERE id LIKE 'trash0%'")


@scenario
def the_audit_log_can_be_read_and_filtered(site):
    """UX-19: it showed internal codes, and could not find a username made of digits."""
    admin = site.admin()
    site.sql("INSERT INTO users(username,email,password_hash) VALUES ('20260','digits@example.test','x')")
    site.sql("INSERT INTO audit_log(actor_id,action,target,ip_hash) SELECT id,'user.role','by digits',REPEAT('0',64) "
             "FROM users WHERE username='20260'")
    number = site.sql("SELECT id FROM users WHERE username='20260'")
    def targets(**filters):
        page = admin.open("/admin/audit.php?" + urllib.parse.urlencode(filters))
        rows = re.findall(r"<tr>\s*<td>\d+</td>(.*?)</tr>", page.html, re.S)
        for row in rows:
            assert "<time datetime=" in row and re.search(r'data-i18n="audit_[a-z]+_', row), row
        return "".join(rows)
    for actor in ("20260", number, "2026"):
        assert "by digits" in targets(actor=actor), actor
    assert "by digits" not in targets(actor="%") and "by digits" not in targets(actor="admin")
    assert "by digits" in targets(action="user.role") and "by digits" not in targets(action="user.delete")
    # Both pages show the same text for the same event.
    assert ">User role changed</span>" in targets(action="user.role")
    assert ">User role changed</span>" in admin.open("/admin/admin.php").html
    site.sql("DELETE FROM users WHERE username='20260'")


@scenario
def tokens_show_their_real_state(site):
    """UX-21: an expired token was shown as active, with a permission that does not exist."""
    user, admin = site.user("reader"), site.admin()
    site.sql("DELETE FROM api_tokens")
    page = user.open("/auth/tokens.php")
    assert offered(page, "tokens_action.php")["scopes[]"] == "read" and 'value="write"' not in page.html
    user.submit(page, "tokens_action.php", {"action": "create"}, name="active one", current_password=PASSWORD)
    for name, column in (("expired one", "expires_at"), ("revoked one", "revoked_at")):
        site.sql(f"INSERT INTO api_tokens(user_id,name,token_hash,scopes,{column}) SELECT id,'{name}',"
                 f"'{secrets.token_hex(32)}','read',UTC_TIMESTAMP() - INTERVAL 1 HOUR FROM users WHERE username='reader'")
    assert site.sql("SELECT GROUP_CONCAT(DISTINCT scopes) FROM api_tokens") == "read"
    for client, path in ((user, "/auth/tokens.php"), (admin, "/admin/tokens.php")):
        rows = [row for row in client.open(path).html.split("<tr>") if " one</td>" in row]
        assert len(rows) == 3
        for row in rows:
            name, state = re.search(r"<td>(\w+) one</td>", row)[1], re.search(r"api_token_status_(\w+)", row)[1]
            assert name == state and ("<form" in row) == (state == "active"), (path, name, state)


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
            mailbox = socketserver.ThreadingTCPServer(("127.0.0.1", 0), Mailbox)
            mailbox.daemon_threads = True
            threading.Thread(target=mailbox.serve_forever, daemon=True).start()
            env = dict(os.environ, OPNG_DB_HOST=f"{host}:{port}", OPNG_DB_NAME=database, OPNG_DB_USER=user,
                       OPNG_DB_PASS=password, OPNG_TRUSTED_PROXIES="127.0.0.1", OPNG_MAIL_TRANSPORT="smtp",
                       OPNG_MAIL_FROM="opng@example.test", OPNG_MAIL_SMTP_HOST="127.0.0.1",
                       OPNG_MAIL_SMTP_PORT=str(mailbox.server_address[1]), OPNG_MAIL_SMTP_ENCRYPTION="none")
            keyed = dict(env, OPNG_MFA_KEY=base64.b64encode(os.urandom(32)).decode())
            env["OPNG_EXPIRED_RETENTION_DAYS"] = "30"
            with server(directory, keyed) as base, server(directory, env) as keyless:
                site = Site(base, keyless, sql, directory)
                for check in SCENARIOS:
                    # Scenarios share the server but not the rate-limit budgets.
                    sql("DELETE FROM rate_limits")
                    label = check.__name__.replace("_", " ")
                    try:
                        check(site)
                        print(f"PASS: {label}")
                    except Exception as error:  # A missing form or text must not hide the scenarios after it.
                        failed.append(label)
                        lines = [frame.lineno for frame in traceback.extract_tb(error.__traceback__)[1:]]
                        kind = "" if isinstance(error, AssertionError) else type(error).__name__ + " "
                        print(f"FAIL: {label}: {kind}{error} (lines {lines})")
    finally:
        sql(f"DROP DATABASE `{database}`", False)
    if failed:
        raise SystemExit(1)
    print("HTTP behavior passed: every scenario used the rendered forms.")


if __name__ == "__main__":
    main()
