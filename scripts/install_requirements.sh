#!/bin/sh
# SPDX-FileCopyrightText: 2026 Razluhk
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Installs the system packages listed in filestead_reader/requirements.txt.
#
# Run it INSIDE the container that serves Nextcloud, as root:
#   docker cp scripts/install_requirements.sh nextcloud-test-app:/tmp/
#   docker exec -u root nextcloud-test-app sh /tmp/install_requirements.sh
#
# Without arguments it installs; with --check it only reports what is missing
# and exits non zero if something is, which makes it usable in a deploy script.
#
# This is a stopgap: a package installed into a running container is gone after
# the container is rebuilt. The lasting place for these is the image or the
# compose file. The file is the single list both can read from.

set -e

MODE="install"
if [ "$1" = "--check" ]; then
    MODE="check"
fi

# The requirements file lives next to the app, whether this script runs from
# the repository or was copied into a container on its own.
for candidate in \
    "$(dirname "$0")/../filestead_reader/requirements.txt" \
    "$(dirname "$0")/requirements.txt" \
    "/var/www/html/custom_apps/filestead_reader/requirements.txt" \
    "/var/www/html/apps/filestead_reader/requirements.txt"
do
    if [ -f "$candidate" ]; then
        REQUIREMENTS="$candidate"
        break
    fi
done

if [ -z "$REQUIREMENTS" ]; then
    echo "requirements.txt not found" >&2
    exit 1
fi
echo "reading $REQUIREMENTS"

PACKAGES=$(sed 's/#.*//' "$REQUIREMENTS" | tr -d '\r' | awk 'NF')
if [ -z "$PACKAGES" ]; then
    echo "nothing to install"
    exit 0
fi

# "dpkg -s" still succeeds for a package that was removed but left its config
# files behind, so the status line itself has to be read.
is_installed() {
    dpkg-query -W -f='${Status}' "$1" 2>/dev/null | grep -q '^install ok installed$'
}

MISSING=""
for package in $PACKAGES; do
    if is_installed "$package"; then
        echo "ok      - $package"
    else
        echo "missing - $package"
        MISSING="$MISSING $package"
    fi
done

if [ -z "$MISSING" ]; then
    echo ""
    echo "all system requirements present"
    exit 0
fi

if [ "$MODE" = "check" ]; then
    echo ""
    echo "missing:$MISSING"
    exit 1
fi

if ! command -v apt-get >/dev/null 2>&1; then
    echo "" >&2
    echo "apt-get not available; install by hand:$MISSING" >&2
    exit 1
fi

echo ""
echo "installing:$MISSING"
apt-get update -qq
# shellcheck disable=SC2086
DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends $MISSING

echo ""
for package in $PACKAGES; do
    is_installed "$package" \
        && echo "ok      - $package" \
        || { echo "FAILED  - $package" >&2; exit 1; }
done
echo "done"
