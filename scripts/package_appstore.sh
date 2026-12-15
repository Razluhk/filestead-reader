#!/usr/bin/env bash
#
# SPDX-FileCopyrightText: 2026 Razluhk
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Builds the App Store tarball for the filestead_reader app.
#
# Packs by include list on purpose: an exclude list would one day forget a new
# development directory, an include list can only ever ship what is named here.
# Runtime needs exactly: app metadata, PHP code, translations, the built
# bundle, styles, icons and the vendored composer/ dependencies.
#
# Usage: scripts/package_appstore.sh
# Output: dist/filestead_reader-<version>.tar.gz

set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
APP=filestead_reader

VERSION=$(sed -n 's/.*<version>\([^<]*\)<\/version>.*/\1/p' "$ROOT/$APP/appinfo/info.xml" | head -n 1)
if [ -z "$VERSION" ]; then
    echo "ERROR: could not read <version> from $APP/appinfo/info.xml" >&2
    exit 1
fi

# A bundle older than the sources would ship yesterday's frontend.
NEWEST_SRC=$(find "$ROOT/$APP/src" -type f -newer "$ROOT/$APP/js/main.js" | head -n 1 || true)
if [ -n "$NEWEST_SRC" ]; then
    echo "ERROR: js/main.js is older than $NEWEST_SRC - run 'npm run build' in $APP/ first" >&2
    exit 1
fi

# The store refuses a listing without these. Comments are stripped before
# looking: the placeholders in info.xml are commented out, and a plain search
# would find those and report a URL that is not actually declared.
# The placeholder comment spans several lines, so comments are removed as a
# whole, not line by line (the earlier line-wise filter missed the inner
# lines of a multi-line comment and reported URLs that were commented out).
ACTIVE_INFO=$(py -3.11 -c "import re,sys; print(re.sub(r'<!--.*?-->', '', open(sys.argv[1], encoding='utf-8').read(), flags=re.S))" "$ROOT/$APP/appinfo/info.xml")
MISSING=""
for TAG in bugs repository screenshot; do
    printf '%s' "$ACTIVE_INFO" | grep -q "<$TAG" || MISSING="$MISSING $TAG"
done
if [ -n "$MISSING" ]; then
    echo "WARNING: info.xml declares no$MISSING - the App Store listing needs them" >&2
    echo "         (packing anyway: this build is not a store upload)" >&2
fi

mkdir -p "$ROOT/dist"
OUT="$ROOT/dist/$APP-$VERSION.tar.gz"

tar -czf "$OUT" -C "$ROOT" \
    "$APP/appinfo" \
    "$APP/lib" \
    "$APP/l10n" \
    "$APP/js" \
    "$APP/css" \
    "$APP/img" \
    "$APP/composer" \
    "$APP/composer.json" \
    "$APP/composer.lock"

SIZE=$(du -h "$OUT" | cut -f1)
echo "packed $OUT ($SIZE)"
echo
echo "Next steps (manual, once the certificate exists):"
echo "  openssl dgst -sha512 -sign ~/.nextcloud/certificates/$APP.key $OUT | openssl base64 -A"
echo "  -> paste tarball URL + signature into https://apps.nextcloud.com/developer/apps/releases/new"
