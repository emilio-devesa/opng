#!/usr/bin/env bash
# SPDX-License-Identifier: GPL-2.0-or-later
# Rebuild the bundled browser libraries from their npm packages (HYG-21).
#
# Usage (from any directory):
#   bash tools/build_vendor.sh [OUTPUT_DIRECTORY]
#
# Development only: it needs Node and npm. The packages go to a temporary
# directory and none of their install scripts runs. With the versions below the
# output is identical to the files in src/assets/vendor/. After a version change,
# update their checksums in tests/frontend_contract_test.php.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
output="$(cd "${1:-$root/src/assets/vendor}" && pwd)"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
cd "$work"

echo '{"private": true}' > package.json
npm install --silent --no-audit --no-fund --ignore-scripts \
    highlight.js@11.12.0 esbuild@0.28.0 qrcode-generator@2.0.4 terser@5.51.4

# Only the languages of src/rules.xml. The Pascal grammar is called delphi.
{
    echo "const hljs = require('highlight.js/lib/core');"
    for language in bash c cpp java pascal php python ruby; do
        echo "hljs.registerLanguage('$language', require('highlight.js/lib/languages/${language/pascal/delphi}'));"
    done
    echo 'module.exports = hljs;'
} > highlight.js
./node_modules/.bin/esbuild highlight.js --bundle --minify --format=iife \
    --global-name=hljs --log-level=error --outfile="$output/highlight.min.js"

./node_modules/.bin/terser node_modules/qrcode-generator/dist/qrcode.js -c -m -o qrcode.js
{
    cat <<'EOT'
/*!
 * qrcode-generator v2.0.4
 * Copyright (c) 2009 Kazuhiko Arase
 * https://github.com/kazuhikoarase/qrcode-generator
 * Licensed under the MIT License. See qrcode-generator.LICENSE.
 */
EOT
    cat qrcode.js
} > "$output/qrcode-generator.min.js"

echo "Built highlight.min.js and qrcode-generator.min.js in $output"
