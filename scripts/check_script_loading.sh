#!/bin/sh
# SPDX-FileCopyrightText: 2026 Razluhk
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Checks that the viewer handler script is loaded on the pages that can open
# the Viewer. Run inside the Nextcloud container.

FAILURES=0

for p in apps/files apps/spreed apps/dashboard apps/files/favorites settings/user; do
    hit=$(curl -s -u admin:admin "http://localhost/$p/" | grep -o "filestead_reader/js/main[^\"]*" | head -1)
    if [ -n "$hit" ]; then
        echo "ok   - $p loads $hit"
    else
        echo "FAIL - $p does not load the script"
        FAILURES=$((FAILURES + 1))
    fi
done

if [ "$FAILURES" = "0" ]; then
    echo ""
    echo "all checks passed"
    exit 0
fi
echo ""
echo "$FAILURES check(s) failed"
exit 1
