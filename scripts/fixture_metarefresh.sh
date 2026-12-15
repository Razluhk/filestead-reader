#!/bin/sh
# SPDX-FileCopyrightText: 2026 Razluhk
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Uploads a fixture that tries to leave the sandbox by declarative refresh.
# Run inside the Nextcloud container. Remove the file again when done:
#   curl -u admin:admin -X DELETE http://localhost/remote.php/dav/files/admin/hv-sandbox-test.html

NAME=hv-sandbox-test.html

cat > /tmp/$NAME <<'HTML'
<!DOCTYPE html>
<html><head><title>Sandbox-Test</title>
<meta http-equiv="refresh" content="0;url=http://localhost:8082/status.php">
</head>
<body style="font:24px system-ui;padding:40px">
<p id="marker">START - wenn hier JSON steht, hat der Refresh die Sandbox unterlaufen</p>
</body></html>
HTML

curl -sf -u admin:admin -T /tmp/$NAME "http://localhost/remote.php/dav/files/admin/$NAME" > /dev/null \
    && echo "uploaded $NAME"
rm -f /tmp/$NAME
