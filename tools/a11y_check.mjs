#!/usr/bin/env node
// SPDX-License-Identifier: GPL-2.0-or-later
// Rendered HTML validation and axe accessibility checks (HYG-02).
//
// CI starts a PHP server against a seeded MySQL/MariaDB database, then runs
// this script. It checks the main pages, on a desktop and on a phone, with:
//   - html-validate over the rendered document;
//   - axe-core with the WCAG 2.x rule sets;
//   - a single visible <h1> per page;
//   - no page wider than the screen;
//   - on the phone, no field that makes an iPhone enlarge the page.
// It also checks that the administration forms do not need JavaScript.
//
// Serious and critical axe violations fail the job. HTML validation errors
// fail as well. Set OPNG_A11Y_BASE if the server is not on the default port.

import AxeBuilder from "@axe-core/playwright";
import { HtmlValidate } from "html-validate";
import { chromium } from "playwright";

const base = (process.env.OPNG_A11Y_BASE || "http://127.0.0.1:8080").replace(/\/$/, "");
// The first administrator (lowest id) is forced to enroll MFA on the next
// login, so the seeded second administrator is used for the admin page.
const email = process.env.OPNG_A11Y_EMAIL || "maria@example.test";
const password = process.env.OPNG_A11Y_PASSWORD || process.env.OPNG_SEED_PASSWORD;

const pages = [
    { name: "index", path: "/index.php" },
    { name: "view", path: "/view.php?id=seed0002" },
    { name: "login", path: "/auth/login.php" },
    { name: "register", path: "/auth/register.php" },
    { name: "new paste", path: "/pastebin.php" },
    { name: "admin", path: "/admin/admin.php", requiresLogin: true },
    { name: "entry search", path: "/admin/admin.php?search_entries=1&entry_author=a", requiresLogin: true },
    { name: "user search", path: "/admin/admin.php?search_users=1&user_query=a", requiresLogin: true },
    { name: "audit log", path: "/admin/audit.php", requiresLogin: true },
];

// Validate the server-rendered English document and one translated catalog.
// The SSR transform rebuilds the DOM, so a broken locale must fail too.
const locales = ["en", "es"];

// The phone has the narrowest screen of WCAG 1.4.10 and uses the dark theme.
const devices = [
    { name: "desktop", options: {} },
    { name: "phone", options: { viewport: { width: 320, height: 640 }, hasTouch: true, colorScheme: "dark" } },
];
const runs = locales.flatMap((locale) => devices.map((device) => [locale, device]));

const htmlvalidate = new HtmlValidate({
    extends: ["html-validate:recommended"],
    rules: {
        "no-inline-style": "error",
        "no-trailing-whitespace": "off",
        "wcag/h30": "error",
        "wcag/h32": "error",
        "wcag/h36": "error",
        "wcag/h37": "error",
        "wcag/h63": "error",
        "wcag/h67": "error",
        "wcag/h71": "error",
    },
});

const failures = [];

function fail(message) {
    failures.push(message);
    console.error("FAIL: " + message);
}

async function checkWidth(page, name) {
    const [content, screen] = await page.evaluate(() => {
        const root = document.documentElement;
        return [root.scrollWidth, root.clientWidth];
    });
    if (content > screen) {
        fail(`${name}: the page is ${content}px wide on a ${screen}px screen`);
    }
}

// Safari enlarges the page when a field below 16px takes the focus (UX-28).
async function checkFieldText(page, name) {
    const small = await page.$$eval("input:not([type=hidden], [type=checkbox], [type=radio]), select, textarea", (fields) =>
        fields.filter((field) => parseFloat(getComputedStyle(field).fontSize) < 16).map((field) => field.id || field.name)
    );
    if (small.length > 0) {
        fail(`${name}: fields with text below 16px: ${small.join(", ")}`);
    }
}

async function signIn(page) {
    await page.goto(base + "/auth/login.php", { waitUntil: "domcontentloaded" });
    await page.fill("#email", email);
    await page.fill("#password", password);
    await Promise.all([
        page.waitForURL(base + "/index.php", { timeout: 15000 }),
        page.click("button[type=submit]"),
    ]);
}

const browser = await chromium.launch();
try {
    for (const [locale, device] of runs) {
        const context = await browser.newContext(device.options);
        await context.addCookies([
            { name: "opng_lang", value: locale, url: base, sameSite: "Lax" },
        ]);
        const page = await context.newPage();
        const label = (target) => `${target.name} [${locale}, ${device.name}]`;

        let signedIn = false;
        for (const target of pages) {
            if (target.requiresLogin && !signedIn) {
                try {
                    await signIn(page);
                    signedIn = true;
                } catch (error) {
                    fail(`${label(target)}: administrator sign-in failed (${error.message})`);
                    continue;
                }
            }

            let response;
            try {
                response = await page.goto(base + target.path, { waitUntil: "networkidle" });
            } catch (error) {
                fail(`${label(target)}: navigation failed (${error.message})`);
                continue;
            }
            if (!response || response.status() >= 400) {
                fail(`${label(target)}: unexpected HTTP status ${response ? response.status() : "none"}`);
                continue;
            }
            if (new URL(response.url()).pathname !== new URL(base + target.path).pathname) {
                fail(`${label(target)}: redirected to ${response.url()}`);
                continue;
            }

            const headingCount = await page.locator("h1").count();
            if (headingCount !== 1) {
                fail(`${label(target)}: expected exactly one <h1>, found ${headingCount}`);
            }

            await checkWidth(page, label(target));
            if (device.options.hasTouch) {
                await checkFieldText(page, label(target));
            }

            const axeResults = await new AxeBuilder({ page })
                .withTags(["wcag2a", "wcag2aa", "wcag21a", "wcag21aa", "wcag22aa"])
                .analyze();
            for (const violation of axeResults.violations) {
                const summary = `${label(target)}: axe ${violation.id} (${violation.impact}) — ${violation.help}`;
                if (violation.impact === "serious" || violation.impact === "critical") {
                    fail(summary);
                    for (const node of violation.nodes.slice(0, 5)) {
                        console.error("  " + node.target.join(" "));
                    }
                } else {
                    console.warn("WARN: " + summary);
                }
            }

            const html = await response.text();
            const report = await htmlvalidate.validateString(html, target.path);
            if (!report.valid) {
                for (const result of report.results) {
                    for (const message of result.messages) {
                        fail(
                            `${label(target)}: html-validate line ${message.line} — ${message.ruleId}: ${message.message}`
                        );
                    }
                }
            }

            console.log(`PASS: ${label(target)} (${axeResults.violations.length} axe violations)`);
        }

        await context.close();
    }

    // Without scripts the dialogs must be part of the page (UX-17).
    const context = await browser.newContext({ ...devices[1].options, javaScriptEnabled: false });
    const page = await context.newPage();
    await signIn(page);
    for (const path of ["/admin/admin.php", "/view.php?id=seed0002"]) {
        await page.goto(base + path);
        const name = `${path} without JavaScript`;
        const dialogs = await page.locator("dialog").all();
        const visible = await Promise.all(dialogs.map((dialog) => dialog.isVisible()));
        if (dialogs.length === 0 || visible.includes(false)) {
            fail(`${name}: ${visible.filter(Boolean).length} of ${dialogs.length} dialogs are visible`);
        }
        await checkWidth(page, name);
        console.log(`PASS: ${name}`);
    }
    await context.close();
} finally {
    await browser.close();
}

if (failures.length > 0) {
    console.error(`\n${failures.length} accessibility or HTML validation failure(s).`);
    process.exit(1);
}

console.log("\nAccessibility and HTML validation checks passed.");
