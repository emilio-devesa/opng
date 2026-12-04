// Dark mode.
// Wrapped in an IIFE: classic scripts share the global scope, and this file
// and language.js used to declare `const basePath` twice, which raised
// "Identifier 'basePath' has already been declared" and left the second
// script (the language one) unexecuted.
(function () {
    "use strict";

    document.addEventListener("DOMContentLoaded", function () {
        const themeToggle = document.getElementById("theme-toggle");
        if (!themeToggle) return; // Avoid errors when the button is absent

        const currentTheme = localStorage.getItem("theme") || "light";
        applyTheme(currentTheme);

        // Toggle between modes
        themeToggle.addEventListener("click", function () {
            const newTheme = document.body.classList.contains("dark-mode") ? "light" : "dark";
            applyTheme(newTheme);
            localStorage.setItem("theme", newTheme);
        });

        function applyTheme(theme) {
            document.body.classList.toggle("dark-mode", theme === "dark");
            updateThemeButtonText();
        }

        // Reuse the catalog language.js has already fetched. The server renders
        // the initial label and the CSS swaps the moon/sun SVG, so no extra
        // request is needed here (PERF-16, UX-08).
        function updateThemeButtonText(catalog) {
            const shared = window.opngLanguageCatalog;
            const data = catalog || (shared && shared.data);
            if (!data) return;

            const isDark = document.body.classList.contains("dark-mode");
            const label = isDark ? data.light_mode : data.dark_mode;
            if (label) {
                themeToggle.setAttribute("aria-label", label);
                themeToggle.setAttribute("title", label);
            }
        }

        // language.js dispatches the loaded catalog with the change event, so
        // the button is refreshed without a second fetch.
        document.addEventListener("languageChanged", function (event) {
            const catalog = event && event.detail ? event.detail.catalog : null;
            updateThemeButtonText(catalog);
        });
    });
})();
