#!/bin/sh
# SPDX-FileCopyrightText: 2026 Razluhk
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Ad hoc verification of code review findings against the running instance.
# Run inside the Nextcloud container.

NAME=hv-verify.html
printf '<!DOCTYPE html><html><head><title>V</title></head><body><p>hallo</p><script>var x=1</script></body></html>' > /tmp/$NAME
curl -sf -u admin:admin -T /tmp/$NAME "http://localhost/remote.php/dav/files/admin/$NAME" > /dev/null

ID=$(curl -s -u admin:admin -X PROPFIND -H 'Depth: 0' -H 'Content-Type: application/xml' \
    --data '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:fileid/></d:prop></d:propfind>' \
    "http://localhost/remote.php/dav/files/admin/$NAME" \
    | sed -n 's/.*<oc:fileid>\([0-9]*\)<\/oc:fileid>.*/\1/p')
echo "fileid=$ID"

echo "--- A: mode as array (expect 400, not 500) ---"
curl -s -o /dev/null -w 'status=%{http_code}\n' -u admin:admin "http://localhost/apps/filestead_reader/document/$ID?mode[]=x"

echo "--- B: empty mode ---"
curl -s -o /dev/null -w 'status=%{http_code}\n' -u admin:admin "http://localhost/apps/filestead_reader/document/$ID?mode="

echo "--- C: raw csp header ---"
curl -s -i -u admin:admin "http://localhost/apps/filestead_reader/document/$ID?mode=original" | grep -i '^content-security-policy'

echo "--- D: anonymous status ---"
curl -s -o /dev/null -w 'status=%{http_code}\n' "http://localhost/apps/filestead_reader/document/$ID?mode=original"

echo "--- E: registered viewer mimes (server side sanity) ---"
curl -sf -u admin:admin -X DELETE "http://localhost/remote.php/dav/files/admin/$NAME" > /dev/null
rm -f /tmp/$NAME
