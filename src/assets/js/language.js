// Language selector.
// Wrapped in an IIFE: classic scripts share the global scope, and this file
// and dark-mode.js used to declare `const basePath` twice, which raised
// "Identifier 'basePath' has already been declared" and stopped this script
// from running (the selector did not change the language).
(function () {
    "use strict";

    // Path prefix (captured at load time; in subdirectories such as admin/ or auth/)
    const basePath = (document.currentScript && document.currentScript.dataset.base) || "";
    const languageVersion = (document.currentScript && document.currentScript.dataset.languageVersion) || "";
    const validLanguages = ["en", "es", "de", "fr", "pt", "zh"];
    const translationCache = new Map();

    function readLanguageCookie() {
        const match = document.cookie.match(/(?:^|;\s*)opng_lang=([^;]*)/);
        if (!match) return "";
        try {
            return decodeURIComponent(match[1]);
        } catch (error) {
            return "";
        }
    }

    function writeLanguageCookie(language) {
        const secure = window.location.protocol === "https:" ? "; Secure" : "";
        document.cookie = `opng_lang=${encodeURIComponent(language)}; Path=/; Max-Age=31536000; SameSite=Lax${secure}`;
    }

    // The server sets <html lang> from the opng_lang cookie (then
    // Accept-Language). Prefer that value so the first paint and the
    // JavaScript state cannot disagree; fall back to localStorage for
    // visitors upgrading from versions that only stored the language there.
    let savedLang = readLanguageCookie();
    if (!validLanguages.includes(savedLang)) {
        savedLang = document.documentElement.lang || "";
    }
    if (!validLanguages.includes(savedLang)) {
        savedLang = localStorage.getItem("lang") || "en";
    }
    if (!validLanguages.includes(savedLang)) savedLang = "en";
    writeLanguageCookie(savedLang);
    localStorage.setItem("lang", savedLang);
    document.documentElement.lang = savedLang;

    // Dates arrive in UTC. Show them in the visitor's time zone with the
    // formats of opng_datetime_html(); without JavaScript they stay in UTC.
    function localizeTimes(lang) {
        document.querySelectorAll("time[datetime$='Z']").forEach(el => {
            const date = new Date(el.dateTime);
            const [year, month, day, hour, minute] = [
                date.getFullYear(), date.getMonth() + 1, date.getDate(), date.getHours(), date.getMinutes()
            ].map(part => String(part).padStart(2, "0"));
            const calendar = {
                de: `${day}.${month}.${year}`,
                en: date.toLocaleDateString("en-US", { year: "numeric", month: "short", day: "numeric" }),
                zh: `${year}-${month}-${day}`
            }[lang] || `${day}/${month}/${year}`;
            el.textContent = `${calendar} ${hour}:${minute}`;
        });
    }

    document.addEventListener("DOMContentLoaded", function () {
        localizeTimes(savedLang);

        const languageSelector = document.getElementById("language-selector");
        if (!languageSelector) return; // Avoid errors when the selector is absent

        // Apply the saved language to the selector and the document
        languageSelector.value = savedLang;

        // Load translations and apply them
        function loadTranslations(lang) {
            const cachedTranslations = translationCache.get(lang);
            if (cachedTranslations) {
                applyTranslations(cachedTranslations, lang);
                return;
            }

            fetch(`${basePath}assets/lang/${lang}.json?v=${encodeURIComponent(languageVersion)}`, { cache: "force-cache" })
                .then(response => {
                    if (!response.ok) throw new Error(`HTTP ${response.status}`);
                    return response.json();
                })
                .then(data => {
                    translationCache.set(lang, data);
                    applyTranslations(data, lang);
                })
                .catch(error => console.error("Failed to load translations:", error));
        }

        function applyTranslations(data, lang) {
            // Replace page text using the JSON data.
            // textContent (not innerHTML): translations are plain text.
            document.querySelectorAll("[data-i18n]").forEach(el => {
                const key = el.getAttribute("data-i18n");
                if (!Object.prototype.hasOwnProperty.call(data, key)) return;
                // Do not destroy nested markup (for example an emoji plus a
                // visually-hidden label inside the same control).
                if (el.querySelector("*")) return;
                // Optional brand prefix for the translated <title>.
                const prefix = el.getAttribute("data-i18n-prefix") || "";
                el.textContent = prefix + data[key];
            });
            ["aria-label", "placeholder", "title", "alt"].forEach(attribute => {
                document.querySelectorAll(`[data-i18n-${attribute}]`).forEach(el => {
                    const key = el.getAttribute(`data-i18n-${attribute}`);
                    if (Object.prototype.hasOwnProperty.call(data, key)) {
                        el.setAttribute(attribute, data[key]);
                    }
                });
            });
            // Share the catalog with dark-mode.js and any other listener so
            // they do not fetch the same file again.
            window.opngLanguageCatalog = { lang: lang, data: data };
            document.dispatchEvent(new CustomEvent("languageChanged", {
                detail: { lang: lang, catalog: data }
            }));
        }

        // Apply translations when the page loads
        loadTranslations(savedLang);

        // Handle language changes without reloading the page
        languageSelector.addEventListener("change", function () {
            const selectedLang = this.value;
            if (!validLanguages.includes(selectedLang)) return;

            // Save to localStorage and to the cookie the server uses to
            // render the language before the first paint (UX-04).
            localStorage.setItem("lang", selectedLang);
            writeLanguageCookie(selectedLang);
            savedLang = selectedLang;

            // Change the HTML lang attribute
            document.documentElement.lang = selectedLang;

            // Load and apply the new translations
            loadTranslations(selectedLang);
            localizeTimes(selectedLang);
        });
    });
})();
