#!/bin/sh
# SPDX-License-Identifier: GPL-2.0-or-later
# Open Pastebin NG - collect the source code of the GPL programs of an image (OPS-10).
#
# Usage:
#   ./deploy/apple-container/sources.sh [--engine docker|container] IMAGE OUTPUT.tar
#
# The release pipeline attaches the result to every version. The archive has the
# Alpine recipe and patches of each package under the GPL, LGPL or MPL, at the
# commit that built it, and the original source files that the recipe names.
# abuild, the build tool of Alpine, downloads them and verifies their checksums.
set -eu

usage() {
    cat <<'EOT'
Usage: sources.sh [--engine docker|container] IMAGE OUTPUT.tar

  --engine NAME  Container engine (default: docker)
  IMAGE          Application image, with linux/amd64 and linux/arm64 variants
  OUTPUT.tar     Archive to create; it must not exist

It needs several hundred megabytes of disk and of download.
EOT
}

engine=docker
while [ "$#" -gt 0 ]; do
    case "$1" in
        --engine)
            [ "$#" -ge 2 ] || { echo "ERROR: --engine needs a value." >&2; exit 2; }
            engine="$2"
            shift 2
            ;;
        -h|--help) usage; exit 0 ;;
        -*) echo "ERROR: unknown argument: $1" >&2; usage >&2; exit 2 ;;
        *) break ;;
    esac
done
[ "$#" -eq 2 ] || { usage >&2; exit 2; }
case "$engine" in docker|container) ;; *) echo "ERROR: unknown engine: $engine" >&2; exit 2 ;; esac
image="$1"
output="$2"
[ ! -e "$output" ] || { echo "ERROR: ${output} already exists." >&2; exit 1; }
output_dir="$(CDPATH= cd -- "$(dirname -- "$output")" && pwd)"

work="$(mktemp -d "${TMPDIR:-/tmp}/opng-sources.XXXXXX")"
trap 'rm -rf "$work"' EXIT
trap 'exit 1' HUP INT TERM

# One line per binary package: source package, version, recipe commit, name, license.
for arch in amd64 arm64; do
    "$engine" run --rm --platform "linux/$arch" --entrypoint cat "$image" \
        /lib/apk/db/installed > "$work/$arch.db"
    [ -s "$work/$arch.db" ] || { echo "ERROR: ${image} has no package list for ${arch}." >&2; exit 1; }
    awk -v arch="$arch" '
        /^[PVLoc]:/ { v[substr($0, 1, 1)] = substr($0, 3) }
        /^$/ { if (v["P"] != "") printf "%s\t%s\t%s\t%s\t%s\t%s\n", v["o"], v["V"], v["c"], v["P"], arch, v["L"]; split("", v) }
    ' "$work/$arch.db"
done | sort > "$work/PACKAGES.tsv"
awk -F '\t' '$6 ~ /GPL|MPL/ { print $1, $2, $3 }' "$work/PACKAGES.tsv" | sort -u > "$work/wanted"
[ -s "$work/wanted" ] || { echo "ERROR: no GPL package was found; the package list has changed." >&2; exit 1; }
if grep -Evq '^[a-z0-9._+-]+ [A-Za-z0-9._+-]+ [0-9a-f]{40}$' "$work/wanted"; then
    echo "ERROR: a package does not name the commit of its recipe:" >&2
    cat "$work/wanted" >&2
    exit 1
fi

# The recipes are shell scripts, so they only run inside a disposable container.
cat > "$work/collect.sh" <<'EOT'
set -eu
apk add --no-cache abuild git >/dev/null
git config --global advice.detachedHead false
git init -q /aports
git -C /aports remote add origin https://github.com/alpinelinux/aports.git
git -C /aports config remote.origin.promisor true
git -C /aports config remote.origin.partialclonefilter blob:none
mkdir -p /sources
retry() {
    for attempt in 1 2 3; do
        "$@" && return 0
        echo "Attempt $attempt failed: $*" >&2
        sleep $((attempt * 5))
    done
    return 1
}
# abuild tries the mirror and then the original address. Alpine creates the
# folder of a release late, so the one of the previous release is tried too.
release="$(cut -d. -f1,2 /etc/alpine-release)"
previous="${release%.*}.$((${release#*.} - 1))"
download() {
    for mirror in "$release" "$previous" "$release"; do
        DISTFILES_MIRROR="https://distfiles.alpinelinux.org/distfiles/v$mirror" abuild -F fetch && return 0
        sleep 5
    done
    return 1
}
while read -r package version commit <&3; do
    echo "== $package $version"
    retry git -C /aports fetch -q --depth 1 --filter=blob:none origin "$commit"
    recipe=""
    for section in main community; do
        if git -C /aports cat-file -e "$commit:$section/$package/APKBUILD" 2>/dev/null; then
            recipe="$section/$package"
        fi
    done
    [ -n "$recipe" ] || { echo "ERROR: $commit has no recipe for $package." >&2; exit 1; }
    target="/sources/$package-$version"
    mkdir -p "$target/recipe" "$target/original"
    git -C /aports archive "$commit" "$recipe" | tar -xf - -C "$target/recipe" --strip-components=2
    # A recipe uses variables that only abuild sets.
    built="$(set +eu; . "$target/recipe/APKBUILD" >/dev/null 2>&1; echo "$pkgver-r$pkgrel")"
    [ "$built" = "$version" ] || { echo "ERROR: the recipe of $package is for $built, not $version." >&2; exit 1; }
    cp -R "$target/recipe" /build
    export SRCDEST="$target/original"
    (cd /build && download && abuild -F verify)
    rm -rf /build
done 3< /in/wanted
EOT

cat > "$work/README.txt" <<EOT
Source code of the GPL, LGPL and MPL programs of the container image
$image

Each directory is one Alpine Linux source package:
  recipe/    the APKBUILD and the patches, from https://github.com/alpinelinux/aports
  original/  the source files that the APKBUILD names

PACKAGES.tsv lists every package of the image: source package, version, commit
of the recipe, package, architecture and license. To build one of them, run
\`abuild\` in its recipe/ directory with SRCDEST pointing to original/.

OPNG itself is in the image as source code, in /var/www/opng, and so is the
source code of PHP, in /usr/src/php.tar.xz.
EOT

# The image itself is the Alpine release that its packages come from.
cat >> "$work/collect.sh" <<'EOT'
cp /in/README.txt /in/PACKAGES.tsv /sources/
tar --sort=name --owner=0 --group=0 --numeric-owner --mtime=@0 -cf /out/sources.partial -C / sources
EOT
mkdir "$work/in" "$work/out"
mv "$work/wanted" "$work/PACKAGES.tsv" "$work/README.txt" "$work/collect.sh" "$work/in/"
"$engine" run --rm --user root --entrypoint sh \
    --volume "$work/in:/in:ro" --volume "$work/out:/out" "$image" /in/collect.sh

# Every package must have at least its recipe in the archive.
tar -tf "$work/out/sources.partial" > "$work/list"
while read -r package version _; do
    grep -Fxq "sources/$package-$version/recipe/APKBUILD" "$work/list" \
        || { echo "ERROR: the archive lacks $package-$version." >&2; exit 1; }
done < "$work/in/wanted"
mv "$work/out/sources.partial" "$output_dir/$(basename -- "$output")"
echo "Source code of $(wc -l < "$work/in/wanted" | tr -d ' ') packages written to ${output}"
