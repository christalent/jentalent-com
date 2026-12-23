#!/usr/bin/env bash
# Rewrite asset references in the HTML to content-hashed filenames.
#
# NFSHost sits behind an edge cache that keys on the asset URL. With a fixed
# filename (style.css) the cache keeps serving the old bytes after a deploy;
# the old workaround was a ?v=<timestamp> query, bumped by deploy.sh.
#
# Content hashing makes the URL itself unique per content: style.abc123.css.
# When the bytes change, the hash changes, so the cache key changes. When
# the bytes do not change, the filename does not change, so the cache entry
# stays valid and warm.
#
# Idempotent: running it twice on unchanged sources produces no diff.
#
# Usage: ./build-assets.sh          (writes hashed files + rewrites HTML)
#        ./build-assets.sh --check  (verify the HTML references current hashes)
set -euo pipefail

cd "$(dirname "$0")"

ASSETS=(style.css main.js log.js)
HTML_PAGES=(index.html log.html resume.html services.html 404.html)

# 8 hex chars of SHA-256. Short enough to read, wide enough that a collision
# is not a practical concern for three assets.
content_hash() {
    sha256sum "$1" | cut -c1-8
}

if [[ "${1:-}" == "--check" ]]; then
    fail=0
    for a in "${ASSETS[@]}"; do
        base="${a%.*}"
        ext="${a##*.}"
        want="$(content_hash "$a")"
        for f in "${HTML_PAGES[@]}"; do
            if grep -qE "(href|src)=\"[^\"]*/?${base}\.[0-9a-f]{8}\.${ext}\"" "$f"; then
                got="$(grep -oE "${base}\.[0-9a-f]{8}\.${ext}" "$f" | head -1)"
                [[ "$got" == "${base}.${want}.${ext}" ]] || {
                    echo "STALE: $f references $got, current is ${base}.${want}.${ext}"
                    fail=1
                }
            fi
        done
    done
    exit $fail
fi

echo "==> hashing assets"
for a in "${ASSETS[@]}"; do
    base="${a%.*}"
    ext="${a##*.}"
    h="$(content_hash "$a")"
    out="${base}.${h}.${ext}"
    if [[ ! -f "$out" || "$a" -nt "$out" ]]; then
        cp "$a" "$out"
    fi
    echo "    $a -> $out"
done

echo "==> rewriting asset references"
for f in "${HTML_PAGES[@]}"; do
    for a in "${ASSETS[@]}"; do
        base="${a%.*}"
        ext="${a##*.}"
        h="$(content_hash "$a")"
        # Replace the plain filename and any legacy ?v= query with the
        # content-hashed filename, preserving the surrounding quotes and
        # any directory prefix.
        # Two forms to rewrite: the plain name (style.css) and an
        # already content-hashed name (style.81ea77d3.css). Without the
        # second, changing an asset would publish a new file while the
        # HTML kept pointing at the old one.
        sed -i -E \
            -e "s#${base}\.[0-9a-f]{8}\.${ext}#${base}.${h}.${ext}#g" \
            -e "s#${base}\.${ext}(\?v=[0-9A-Za-z._-]+)?#${base}.${h}.${ext}#g" \
            "$f"
    done
done

echo "==> current references"
grep -nE "(href|src)=\"[^\"]*\.(css|js)\"" "${HTML_PAGES[@]}" || true

echo "==> checking syntax"
node --check log.js
node --check main.js
php -l api.php > /dev/null
php -l appointment.php > /dev/null

echo "==> done"
