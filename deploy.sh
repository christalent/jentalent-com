#!/usr/bin/env bash
# Deploy the jentalent.com site to NFSHost.
#
# The origin sits behind an edge cache (via: e7s) that serves static assets
# by URL. Asset filenames are content-hashed (style.<hash>.css), so a
# changed file gets a changed URL and the edge cache cannot serve stale
# bytes. build-assets.sh does the hashing and rewrites the HTML; this
# script runs it, checks syntax, and syncs.
#
# .htaccess ships with the site. Every directive in it is wrapped in an
# <IfModule> block, so a module this account lacks (mod_headers) is
# skipped instead of turning into a 500 on every CSS and JS request.
#
# Usage: ./deploy.sh
set -euo pipefail

cd "$(dirname "$0")"

REMOTE="${REMOTE:-nfs-jentalent}"
ASSETS=(style.css main.js log.js)
DOCROOT="${DOCROOT:-/home/public/}"

content_hash() {
    sha256sum "$1" | cut -c1-8
}

echo "==> building content-hashed assets"
./build-assets.sh

echo "==> checking syntax"
node --check log.js
node --check main.js
php -l api.php > /dev/null

echo "==> syncing to ${REMOTE}:${DOCROOT}"

rsync -avz --chmod=D755,F644 \
    --exclude='.git' \
    --exclude='*.md' \
    --exclude='.gitignore' \
    --exclude='tests/' \
    --exclude='tools/' \
    --exclude='deploy.sh' \
    --exclude='build-assets.sh' \
    ./ "${REMOTE}:${DOCROOT}"

# Prune AFTER the sync, and only delete hashed copies whose hash is not the
# current one for that asset. Pruning before the sync would delete the very
# files the sync is about to publish.
prune_stale() {
    local dir="$1"
    for a in "${ASSETS[@]}"; do
        base="${a%.*}"
        ext="${a##*.}"
        current="${base}.$(content_hash "$a").${ext}"
        local f
        for f in "$dir"/${base}.*.${ext}; do
            [[ -e "$f" ]] || continue
            [[ "$(basename "$f")" == "$current" ]] && continue
            echo "    prune $(basename "$f")"
            rm -f "$f"
        done
    done
}

echo "==> pruning stale hashed assets (local)"
prune_stale .

echo "==> pruning stale hashed assets (remote)"
ssh -o BatchMode=yes "${REMOTE}" \
    "cd '${DOCROOT}' && for a in style.css main.js log.js; do base=\${a%.*}; ext=\${a##*.}; current=\${base}.\$(sha256sum \$a | cut -c1-8).\${ext}; for f in \${base}.*.\${ext}; do [ -e \"\$f\" ] || continue; [ \"\$(basename \"\$f\")\" = \"\$current\" ] && continue; rm -f \"\$f\"; done; done"

echo "==> done. Verify with:"
echo "    curl -sI https://www.jentalent.com/log.html | grep -i cache"
echo "    grep -oE '[a-z]+\\.[0-9a-f]{8}\\.(css|js)' ${REMOTE}:${DOCROOT}/index.html"
echo "    curl -sI https://www.jentalent.com/no-such-page | head -1"
