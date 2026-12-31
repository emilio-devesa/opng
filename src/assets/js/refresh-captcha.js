// SPDX-License-Identifier: GPL-2.0-or-later
// Controls of the shared CAPTCHA field (includes/captcha.php).
(function () {
    "use strict";

    // The text challenge can be spoken with the browser's own speech
    // synthesis, so no external audio service is required. Its voice reads the
    // sum, plus sign included, in the language of the page (UX-23).
    function showListenButton() {
        const button = document.querySelector(".captcha-listen");
        if (!button || !window.speechSynthesis || typeof window.SpeechSynthesisUtterance !== "function") return;

        button.hidden = false;
        button.addEventListener("click", function () {
            const question = document.querySelector("[data-captcha-question]").textContent;
            const speech = new SpeechSynthesisUtterance(question.replace("= ?", "").trim());
            speech.lang = document.documentElement.lang;
            window.speechSynthesis.cancel();
            window.speechSynthesis.speak(speech);
        });
    }

    // Announce the new challenge to screen readers; the hidden source node is
    // translated by language.js.
    function announce() {
        const status = document.querySelector("[data-captcha-status]");
        const text = document.getElementById("captcha-refreshed-text");
        if (status && text) {
            status.textContent = text.textContent;
        }
    }

    document.addEventListener("DOMContentLoaded", showListenButton);

    document.addEventListener("click", function (event) {
        const control = event.target.closest(".captcha-field .refresh-captcha, .captcha-field .captcha-mode-link");
        if (!control) return;
        const field = control.closest(".captcha-field");

        if (control.tagName === "BUTTON") {
            // refresh=1 forces a new code; without it the endpoint reuses the
            // current challenge so the per-challenge attempt budget applies.
            const image = field.querySelector(".captcha-image");
            image.addEventListener("load", announce, { once: true });
            image.src = image.getAttribute("src").split("?")[0] + "?refresh=1&t=" + Date.now();
            return;
        }

        // The links leave the page and come back, which would lose the form.
        // Bring only the new challenge instead (UX-15).
        event.preventDefault();
        fetch(control.href)
            .then(response => response.ok ? response.text() : Promise.reject(new Error("HTTP " + response.status)))
            .then(html => {
                const next = new DOMParser().parseFromString(html, "text/html").querySelector(".captcha-field");
                field.replaceWith(next);
                showListenButton();
                announce();
                next.querySelector("input").focus();
            })
            .catch(() => window.location.assign(control.href));
    });
})();
