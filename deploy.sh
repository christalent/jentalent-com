#!/usr/bin/env bash
# Deploy the jentalent.com site to NFSHost.
#
# The origin sits behind an edge cache (via: e7s) that serves static assets
# by URL. Asset filenames are content-hashed (style.<hash>.css), so a
# changed file gets a changed URL and the edge cache cannot serve stale
# bytes. build-assets.sh does the hashing and rewrites the HTML; this
# script runs it, checks syntax, and syncs.
#
# The NFSHost account does not allow .htaccess (mod_headers is absent),
# so a Header set directive produces a 500 on every CSS and JS request.
#
# Usage: ./deploy.sh
set -euo pipefail

cd "$(dirname "$0")"

REMOTE="${REMOTE:-nfs-jentalent}"
DOCROOT="${DOCROOT:-/home/public/}"

echo "==> building content-hashed assets"
./build-assets.sh

echo "==> checking syntax"
node --check log.js
node --check main.js
php -l api.php > /dev/null

echo "==> pruning stale hashed assets locally"
# Keep only the current hash for each asset; the previous hash's copy is
# dead weight and would otherwise accumulate in the docroot forever.
find . -maxdepth 1 -type f \( -name 'style.*.css' -o -name 'main.*.js' -o -name 'log.*.js' \) \
    -not -name 'style.css' -not -name 'main.js' -not -name 'log.js' \
    -print -delete

echo "==> syncing to ${REMOTE}:${DOCROOT}"
rsync -avz \
    --exclude='.git' \
    --exclude='tests/' \
    --exclude='.htaccess' \
    --exclude='deploy.sh' \
    --exclude='build-assets.sh' \
    ./ "${REMOTE}:${DOCROOT}"

echo "==> pruning stale hashed assets on the remote"
ssh -o BatchMode=yes "${REMOTE}" \
    "cd '${DOCROOT}' && find . -maxdepth 1 -type f \( -name 'style.*.css' -o -name 'main.*.js' -o -name 'log.*.js' \) -not -name 'style.css' -not -name 'main.js' -not -name 'log.js' -print -delete"

echo "==> done. Verify with:"
echo "    curl -sI https://www.jentalent.com/log.html | grep -i cache"
echo "    grep -oE '[a-z]+\\.[0-9a-f]{8}\\.(css|js)' ${REMOTE}:${DOCROOT}/index.html"
