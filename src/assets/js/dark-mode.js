// SPDX-License-Identifier: GPL-2.0-or-later
// Dark mode.
// Runs right after the header, before the rest of the page is painted. Wrapped
// in an IIFE because classic scripts share the global scope.
(function () {
    "use strict";

    // Without this class, main.css shows the dialogs as part of the page, so
    // their forms also work when scripts do not run (UX-17).
    document.documentElement.classList.add("has-scripts");

    const themeToggle = document.getElementById("theme-toggle");
    if (!themeToggle) return; // Avoid errors when the button is absent

    // Browsers that block storage throw when it is used. The button must still
    // work there, even if the choice only lasts for this page (UX-20).
    function storedTheme() {
        try {
            return localStorage.getItem("theme");
        } catch (error) {
            return null;
        }
    }

    function storeTheme(theme) {
        try {
            localStorage.setItem("theme", theme);
        } catch (error) {
            // Nothing else to do: the theme is already applied.
        }
    }

    function applyTheme(theme) {
        const isDark = theme === "dark";
        document.body.classList.toggle("dark-mode", isDark);
        // The browser draws scroll bars and form controls to match.
        document.documentElement.classList.toggle("dark-scheme", isDark);
        updateThemeButtonText();
    }

    // Reuse the catalog language.js has already fetched. The server renders
    // the initial label and the CSS swaps the moon/sun SVG, so no extra
    // request is needed here (PERF-16, UX-08).
    function updateThemeButtonText(catalog) {
        const shared = window.opngLanguageCatalog;
        const data = catalog || (shared && shared.data);
        if (!data) return;

        const label = document.body.classList.contains("dark-mode") ? data.light_mode : data.dark_mode;
        if (label) {
            themeToggle.setAttribute("aria-label", label);
            themeToggle.setAttribute("title", label);
        }
    }

    const systemTheme = window.matchMedia("(prefers-color-scheme: dark)").matches ? "dark" : "light";
    applyTheme(storedTheme() || systemTheme);

    themeToggle.addEventListener("click", function () {
        const theme = document.body.classList.contains("dark-mode") ? "light" : "dark";
        applyTheme(theme);
        storeTheme(theme);
    });

    // language.js dispatches the loaded catalog with the change event, so
    // the button is refreshed without a second fetch.
    document.addEventListener("languageChanged", function (event) {
        updateThemeButtonText(event.detail ? event.detail.catalog : null);
    });
})();
