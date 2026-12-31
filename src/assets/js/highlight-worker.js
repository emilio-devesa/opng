// SPDX-License-Identifier: GPL-2.0-or-later
// Syntax-highlighting worker (10.8).
//
// Pastes are highlighted off the main thread. The worker loads highlight.js with
// its own ?v= version and returns the escaped HTML fragment.
"use strict";

importScripts("../vendor/highlight.min.js" + self.location.search);

self.onmessage = function (event) {
    const payload = event.data || {};
    const code = typeof payload.code === "string" ? payload.code : "";
    const language = typeof payload.language === "string" ? payload.language : "";

    try {
        let result;
        if (language !== "" && self.hljs.getLanguage(language)) {
            result = self.hljs.highlight(code, { language: language, ignoreIllegals: true });
        } else {
            result = self.hljs.highlightAuto(code);
        }
        self.postMessage({
            ok: true,
            html: result.value,
            language: result.language || language
        });
    } catch (error) {
        self.postMessage({ ok: false });
    }
};
