#!/bin/sh
# SPDX-FileCopyrightText: 2026 Razluhk
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Smoke test for the filestead_reader app, run INSIDE the Nextcloud container:
#   docker cp scripts/smoke_teststation.sh nextcloud-test-app:/tmp/
#   docker exec nextcloud-test-app sh /tmp/smoke_teststation.sh
#
# Uploads a hostile HTML file, requests both viewer modes and checks the
# response headers and bodies. Cleans the test file up afterwards.

set -e

BASE="${SMOKE_BASE:-http://localhost}"
USER="${SMOKE_USER:-admin}"
PASS="${SMOKE_PASS:-admin}"
NAME="filestead-reader-smoke.html"
FAILURES=0

# Every file this run uploads. The run deletes each one where it is used, but
# an abort in between would leave it in the account, and the next run would
# then measure leftovers, so the list is swept again on the way out.
SMOKE_FILES="filestead-reader-smoke.html filestead-reader-smoke.md filestead-reader-smoke.png
filestead-reader-smoke-big.md filestead-reader-smoke-diagrams.md filestead-reader-smoke-lines.md
filestead-reader-smoke-htmllabel.md"

sweep() {
    for LEFTOVER in $SMOKE_FILES; do
        curl -s -u "$USER:$PASS" -X DELETE \
            "$BASE/remote.php/dav/files/$USER/$LEFTOVER" > /dev/null 2>&1 || true
        rm -f "/tmp/$LEFTOVER"
    done
}
trap sweep EXIT

check() {
    if [ "$1" = "0" ]; then
        echo "ok   - $2"
    else
        echo "FAIL - $2"
        FAILURES=$((FAILURES + 1))
    fi
}

contains() {
    printf '%s' "$1" | grep -qiF "$2" && echo 0 || echo 1
}

missing() {
    printf '%s' "$1" | grep -qiF "$2" && echo 1 || echo 0
}

cat > /tmp/$NAME <<'HTML'
<!DOCTYPE html>
<html><head><title>Smoke</title><style>p{color:#333}</style></head>
<body>
<h1>Ueberschrift</h1>
<p onclick="steal()">Absatz mit Umlaut: Gruesse</p>
<script>document.title = document.cookie</script>
<iframe src="https://example.org/"></iframe>
<img src="https://tracker.example/pixel.gif" alt="remote">
<a href="javascript:alert(1)">boeser Link</a>
<a href="https://example.org/ok">guter Link</a>
</body></html>
HTML

curl -sf -u "$USER:$PASS" -T /tmp/$NAME "$BASE/remote.php/dav/files/$USER/$NAME" > /dev/null
echo "uploaded $NAME"

PROPFIND=$(curl -s -u "$USER:$PASS" -X PROPFIND -H 'Depth: 0' \
    -H 'Content-Type: application/xml' \
    --data '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:fileid/></d:prop></d:propfind>' \
    "$BASE/remote.php/dav/files/$USER/$NAME")
FILEID=$(printf '%s' "$PROPFIND" | sed -n 's/.*<oc:fileid>\([0-9]*\)<\/oc:fileid>.*/\1/p')
check "$([ -n "$FILEID" ] && echo 0 || echo 1)" "file id resolved ($FILEID)"

fetch() {
    curl -s -i -u "$USER:$PASS" "$BASE/apps/filestead_reader/document/$1?mode=$2"
}

ORIGINAL=$(fetch "$FILEID" original)
check "$(contains "$ORIGINAL" 'HTTP/1.1 200')" "original mode answers 200"
check "$(contains "$ORIGINAL" 'content-security-policy: sandbox allow-popups allow-popups-to-escape-sandbox;')" "original mode sends the sandbox policy"
check "$(contains "$ORIGINAL" "default-src 'none'")" "original mode forbids every source by default"
check "$(missing "$ORIGINAL" 'allow-scripts')" "sandbox never allows scripts"
check "$(missing "$ORIGINAL" 'allow-same-origin')" "sandbox never allows same origin"
check "$(contains "$ORIGINAL" 'x-content-type-options: nosniff')" "original mode sends nosniff"
check "$(contains "$ORIGINAL" 'content-type: text/html')" "original mode is served as html"
check "$(contains "$ORIGINAL" '<script>document.title')" "original mode keeps the document byte for byte"

CLEAN=$(fetch "$FILEID" clean)
check "$(contains "$CLEAN" 'HTTP/1.1 200')" "clean mode answers 200"
check "$(contains "$CLEAN" 'content-security-policy: sandbox allow-popups')" "clean mode sends the sandbox policy too"
check "$(missing "$CLEAN" '<script')" "clean mode has no script element"
check "$(missing "$CLEAN" 'onclick')" "clean mode has no event handler"
check "$(missing "$CLEAN" '<iframe')" "clean mode has no iframe"
check "$(missing "$CLEAN" 'tracker.example')" "clean mode has no remote image"
check "$(missing "$CLEAN" 'javascript:')" "clean mode has no javascript link"
check "$(contains "$CLEAN" 'https://example.org/ok')" "clean mode keeps the https link"
check "$(contains "$CLEAN" 'Ueberschrift')" "clean mode keeps the heading"

# --- markdown -------------------------------------------------------------

MDNAME="filestead-reader-smoke.md"
IMGNAME="filestead-reader-smoke.png"

# A 1x1 png, so the image embedding has something real to find.
printf '\211PNG\r\n\032\n\0\0\0\015IHDR\0\0\0\001\0\0\0\001\010\006\0\0\0\037\025\304\211\0\0\0\012IDATx\234c\370\017\0\001\001\001\0\030\335\212\333\0\0\0\0IEND\256B`\202' > /tmp/$IMGNAME
curl -sf -u "$USER:$PASS" -T /tmp/$IMGNAME "$BASE/remote.php/dav/files/$USER/$IMGNAME" > /dev/null

cat > /tmp/$MDNAME <<'MARKDOWN'
---
titel: Rauchprobe
autor: Chris
---

# Ueberschrift

Ein Absatz mit **fett** und `Code`.

## Erstens

| Spalte | Wert |
| ------ | ---- |
| a      | 1    |

## Zweitens

- [x] erledigt
- [ ] offen

## Drittens

```php
<?php echo 'hallo';
```

```dot
digraph { rankdir=LR; Anfrage -> Pruefung -> Ausgabe }
```

```dot
digraph { boeser [image="/etc/passwd"] }
```

Eine Fussnote[^1] im Text.

[^1]: Die Erklaerung.

![lokal](filestead-reader-smoke.png)
![extern](https://tracker.example/pixel.gif)

<script>document.title = document.cookie</script>
<iframe src="https://example.org/"></iframe>
<p onclick="steal()">roher Absatz</p>

[boese](javascript:alert(1)) und [gut](https://example.org/ok)
MARKDOWN

curl -sf -u "$USER:$PASS" -T /tmp/$MDNAME "$BASE/remote.php/dav/files/$USER/$MDNAME" > /dev/null
echo "uploaded $MDNAME"

MDPROP=$(curl -s -u "$USER:$PASS" -X PROPFIND -H 'Depth: 0' \
    -H 'Content-Type: application/xml' \
    --data '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:fileid/></d:prop></d:propfind>' \
    "$BASE/remote.php/dav/files/$USER/$MDNAME")
MDID=$(printf '%s' "$MDPROP" | sed -n 's/.*<oc:fileid>\([0-9]*\)<\/oc:fileid>.*/\1/p')
check "$([ -n "$MDID" ] && echo 0 || echo 1)" "markdown file id resolved ($MDID)"

RENDERED=$(curl -s -i -u "$USER:$PASS" "$BASE/apps/filestead_reader/document/$MDID?mode=rendered&theme=light")
check "$(contains "$RENDERED" 'HTTP/1.1 200')" "rendered mode answers 200"
check "$(contains "$RENDERED" 'content-security-policy: sandbox allow-popups')" "rendered mode sends the sandbox policy"
check "$(missing "$RENDERED" 'allow-scripts')" "rendered mode never allows scripts"
check "$(contains "$RENDERED" '<h1>Ueberschrift</h1>')" "rendered mode renders the heading"
check "$(contains "$RENDERED" '<strong>fett</strong>')" "rendered mode renders bold text"
check "$(contains "$RENDERED" '<table>')" "rendered mode renders the table"
check "$(contains "$RENDERED" 'md-frontmatter')" "rendered mode shows the front matter"
check "$(contains "$RENDERED" '<nav class="md-toc"')" "rendered mode builds a table of contents"
check "$(contains "$RENDERED" 'hljs')" "rendered mode highlights the code block"
check "$(contains "$RENDERED" 'Die Erklaerung.')" "rendered mode renders the footnote"
check "$(contains "$RENDERED" 'data:image/png;base64,')" "rendered mode embeds the local image"
check "$(missing "$RENDERED" 'tracker.example')" "rendered mode does not reference the remote image"
check "$(missing "$RENDERED" '<script')" "rendered mode strips the raw script"
check "$(missing "$RENDERED" 'document.cookie')" "rendered mode strips the script content too"
check "$(missing "$RENDERED" '<iframe')" "rendered mode strips the raw iframe"
check "$(missing "$RENDERED" 'onclick')" "rendered mode strips the event handler"
check "$(missing "$RENDERED" 'javascript:')" "rendered mode drops the javascript link"
check "$(contains "$RENDERED" 'https://example.org/ok')" "rendered mode keeps the https link"
check "$(missing "$RENDERED" '<input')" "rendered mode emits no form element for task lists"
check "$(contains "$RENDERED" 'color-scheme:light')" "rendered mode honours the light theme"

# Diagrams need Graphviz on the server. Without it the block stays source, which
# is a valid state, so the check adapts instead of failing on a bare instance.
if [ -x /usr/bin/dot ]; then
    check "$(contains "$RENDERED" '<figure class="md-diagram">')" "a dot block is rendered as a diagram"
    check "$(missing "$RENDERED" 'Anfrage -&gt; Pruefung')" "the diagram source is replaced by the picture"
    check "$(contains "$RENDERED" 'md-diagram-failed')" "a diagram that reads server files is refused"
    check "$(missing "$RENDERED" 'root:x:')" "no content of a server file ends up in the page"
else
    echo "skip - graphviz not installed on this instance"
    check "$(contains "$RENDERED" 'digraph')" "without graphviz the diagram stays visible as source"
fi

DARK=$(curl -s -i -u "$USER:$PASS" "$BASE/apps/filestead_reader/document/$MDID?mode=rendered&theme=dark")
check "$(contains "$DARK" 'color-scheme:dark')" "rendered mode honours the dark theme"

SOURCE=$(curl -s -i -u "$USER:$PASS" "$BASE/apps/filestead_reader/document/$MDID?mode=source")
check "$(contains "$SOURCE" 'HTTP/1.1 200')" "source mode answers 200"
check "$(contains "$SOURCE" 'md-source-numbers')" "source mode renders numbers beside the text"
check "$(contains "$SOURCE" '&lt;script&gt;')" "source mode escapes the markup"
check "$(missing "$SOURCE" '<script>document.title')" "source mode emits no live script"

MDBADMODE=$(curl -s -i -u "$USER:$PASS" "$BASE/apps/filestead_reader/document/$MDID?mode=clean")
check "$(contains "$MDBADMODE" 'HTTP/1.1 400')" "an html mode is refused for a markdown file"

HTMLBADMODE=$(fetch "$FILEID" rendered)
check "$(contains "$HTMLBADMODE" 'HTTP/1.1 400')" "a markdown mode is refused for an html file"

MDANON=$(curl -s -i "$BASE/apps/filestead_reader/document/$MDID?mode=rendered")
check "$(missing "$MDANON" '<h1>Ueberschrift</h1>')" "anonymous request does not receive the markdown"

# An image the Text app stored as an attachment: the folder is named after the
# document's own file id and sits next to it. This is how images inserted while
# editing actually look, so it is the case that matters most in practice.
# Rewrites the test file, so it comes after every check on the original one.
curl -s -u "$USER:$PASS" -X MKCOL "$BASE/remote.php/dav/files/$USER/.attachments.$MDID" > /dev/null
curl -s -u "$USER:$PASS" -T /tmp/$IMGNAME \
    "$BASE/remote.php/dav/files/$USER/.attachments.$MDID/anhang.png" > /dev/null
printf '# Anhang\n\n![eingefuegt](.attachments.%s/anhang.png)\n\n![fehlt](docs/gibtsnicht.png)\n' \
    "$MDID" > /tmp/$MDNAME
curl -sf -u "$USER:$PASS" -T /tmp/$MDNAME "$BASE/remote.php/dav/files/$USER/$MDNAME" > /dev/null

ATTACHED=$(curl -s -u "$USER:$PASS" "$BASE/apps/filestead_reader/document/$MDID?mode=rendered&theme=light")
check "$(contains "$ATTACHED" 'data:image/png;base64,')" "an image from the Text app attachment folder is embedded"
check "$(contains "$ATTACHED" 'Bild nicht gefunden: docs/gibtsnicht.png')" "a missing image names the path that could not be found"

curl -s -u "$USER:$PASS" -X DELETE "$BASE/remote.php/dav/files/$USER/.attachments.$MDID" > /dev/null

curl -sf -u "$USER:$PASS" -X DELETE "$BASE/remote.php/dav/files/$USER/$MDNAME" > /dev/null
curl -sf -u "$USER:$PASS" -X DELETE "$BASE/remote.php/dav/files/$USER/$IMGNAME" > /dev/null
rm -f /tmp/$MDNAME /tmp/$IMGNAME
echo "cleaned up $MDNAME"

# --- limits ---------------------------------------------------------------

# A document above 5 MB must be refused with 413, not parsed.
BIGNAME="filestead-reader-smoke-big.md"
dd if=/dev/zero of=/tmp/big.raw bs=1048576 count=6 2> /dev/null
tr '\0' 'a' < /tmp/big.raw > /tmp/$BIGNAME
rm -f /tmp/big.raw
curl -sf -u "$USER:$PASS" -T /tmp/$BIGNAME "$BASE/remote.php/dav/files/$USER/$BIGNAME" > /dev/null
BIGPROP=$(curl -s -u "$USER:$PASS" -X PROPFIND -H 'Depth: 0' \
    -H 'Content-Type: application/xml' \
    --data '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:fileid/></d:prop></d:propfind>' \
    "$BASE/remote.php/dav/files/$USER/$BIGNAME")
BIGID=$(printf '%s' "$BIGPROP" | sed -n 's/.*<oc:fileid>\([0-9]*\)<\/oc:fileid>.*/\1/p')
BIG=$(curl -s -i -u "$USER:$PASS" "$BASE/apps/filestead_reader/document/$BIGID?mode=rendered")
check "$(contains "$BIG" 'HTTP/1.1 413')" "a document above 5 MB answers 413"
check "$(contains "$BIG" 'content-security-policy: sandbox')" "the too-large page is sandboxed as well"
curl -sf -u "$USER:$PASS" -X DELETE "$BASE/remote.php/dav/files/$USER/$BIGNAME" > /dev/null
rm -f /tmp/$BIGNAME

# A document stuffed with diagram blocks must not spawn one Graphviz pair per
# block without end: the renderer draws at most its per-document budget (20)
# and leaves the rest as code blocks with a note.
MANYNAME="filestead-reader-smoke-diagrams.md"
rm -f /tmp/$MANYNAME
i=0
while [ $i -lt 25 ]; do
    printf '```dot\ndigraph { a -> b }\n```\n\n' >> /tmp/$MANYNAME
    i=$((i+1))
done
curl -sf -u "$USER:$PASS" -T /tmp/$MANYNAME "$BASE/remote.php/dav/files/$USER/$MANYNAME" > /dev/null
MANYPROP=$(curl -s -u "$USER:$PASS" -X PROPFIND -H 'Depth: 0' \
    -H 'Content-Type: application/xml' \
    --data '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:fileid/></d:prop></d:propfind>' \
    "$BASE/remote.php/dav/files/$USER/$MANYNAME")
MANYID=$(printf '%s' "$MANYPROP" | sed -n 's/.*<oc:fileid>\([0-9]*\)<\/oc:fileid>.*/\1/p')
MANY=$(curl -s -u "$USER:$PASS" "$BASE/apps/filestead_reader/document/$MANYID?mode=rendered&theme=light")
DIAGRAMS=$(printf '%s' "$MANY" | grep -oF 'class="md-diagram"' | wc -l)
check "$([ "$DIAGRAMS" -le 20 ] && [ "$DIAGRAMS" -gt 0 ] && echo 0 || echo 1)" "the diagram budget caps rendering at 20 pictures ($DIAGRAMS drawn)"
check "$(contains "$MANY" 'md-diagram-failed')" "blocks beyond the budget say so instead of rendering"
curl -sf -u "$USER:$PASS" -X DELETE "$BASE/remote.php/dav/files/$USER/$MANYNAME" > /dev/null
rm -f /tmp/$MANYNAME

# A file that is mostly line breaks used to blow the memory limit in the
# source view: the markup was a table row per line. It has to answer now.
LINESNAME="filestead-reader-smoke-lines.md"
awk 'BEGIN{for(i=0;i<400000;i++)printf "\n"}' > /tmp/$LINESNAME
curl -sf -u "$USER:$PASS" -T /tmp/$LINESNAME "$BASE/remote.php/dav/files/$USER/$LINESNAME" > /dev/null
LINESPROP=$(curl -s -u "$USER:$PASS" -X PROPFIND -H 'Depth: 0' \
    -H 'Content-Type: application/xml' \
    --data '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:fileid/></d:prop></d:propfind>' \
    "$BASE/remote.php/dav/files/$USER/$LINESNAME")
LINESID=$(printf '%s' "$LINESPROP" | sed -n 's/.*<oc:fileid>\([0-9]*\)<\/oc:fileid>.*/\1/p')
LINES=$(curl -s -i -u "$USER:$PASS" --max-time 60 "$BASE/apps/filestead_reader/document/$LINESID?mode=source")
check "$(contains "$LINES" 'HTTP/1.1 200')" "a file of 400000 line breaks still answers in the source view"
check "$(contains "$LINES" 'md-source-numbers')" "and it is the real source view, not an error page"
curl -sf -u "$USER:$PASS" -X DELETE "$BASE/remote.php/dav/files/$USER/$LINESNAME" > /dev/null
rm -f /tmp/$LINESNAME

# A diagram must not reach the disk through an html label either: the table
# cell below points at a file of the instance, and Graphviz would draw it in.
HTMLLBLNAME="filestead-reader-smoke-htmllabel.md"
printf '```dot\ndigraph { a [label=<<TABLE><TR><TD><IMG SRC="/var/www/html/core/img/logo/logo.png"/></TD></TR></TABLE>>] }\n```\n' > /tmp/$HTMLLBLNAME
curl -sf -u "$USER:$PASS" -T /tmp/$HTMLLBLNAME "$BASE/remote.php/dav/files/$USER/$HTMLLBLNAME" > /dev/null
HLPROP=$(curl -s -u "$USER:$PASS" -X PROPFIND -H 'Depth: 0' \
    -H 'Content-Type: application/xml' \
    --data '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:fileid/></d:prop></d:propfind>' \
    "$BASE/remote.php/dav/files/$USER/$HTMLLBLNAME")
HLID=$(printf '%s' "$HLPROP" | sed -n 's/.*<oc:fileid>\([0-9]*\)<\/oc:fileid>.*/\1/p')
HL=$(curl -s -u "$USER:$PASS" "$BASE/apps/filestead_reader/document/$HLID?mode=rendered&theme=light")
check "$(missing "$HL" 'data:image/png')" "a diagram with an html label embeds no image"
check "$(contains "$HL" 'md-diagram-failed')" "the refused html label diagram says so"
curl -sf -u "$USER:$PASS" -X DELETE "$BASE/remote.php/dav/files/$USER/$HTMLLBLNAME" > /dev/null
rm -f /tmp/$HTMLLBLNAME

# Conditional requests: an unchanged file revalidates as 304 without a body,
# a stale etag gets the full document again.
WITHTAG=$(fetch "$FILEID" original)
ETAG=$(printf '%s' "$WITHTAG" | tr -d '\r' | grep -i '^etag:' | head -n 1 | sed 's/^[Ee][Tt][Aa][Gg]: //')
check "$([ -n "$ETAG" ] && echo 0 || echo 1)" "the document response carries an etag"
NOTMOD=$(curl -s -i -u "$USER:$PASS" -H "If-None-Match: $ETAG" "$BASE/apps/filestead_reader/document/$FILEID?mode=original")
check "$(contains "$NOTMOD" 'HTTP/1.1 304')" "an unchanged file revalidates as 304"
check "$(missing "$NOTMOD" 'Ueberschrift')" "the 304 carries no document body"
FRESH=$(curl -s -i -u "$USER:$PASS" -H 'If-None-Match: "0000000000000000000000000000000000000000"' "$BASE/apps/filestead_reader/document/$FILEID?mode=original")
check "$(contains "$FRESH" 'HTTP/1.1 200')" "a stale etag gets the full document again"
echo "checked limits"

# --- error handling -------------------------------------------------------

BAD=$(fetch 999999999 original)
check "$(contains "$BAD" 'HTTP/1.1 404')" "unknown file id answers 404"
check "$(contains "$BAD" 'content-security-policy: sandbox')" "error page is sandboxed as well"

BADMODE=$(fetch "$FILEID" raw)
check "$(contains "$BADMODE" 'HTTP/1.1 400')" "unknown mode answers 400"

ANON=$(curl -s -i "$BASE/apps/filestead_reader/document/$FILEID?mode=original")
check "$(missing "$ANON" '<script>document.title')" "anonymous request does not receive the document"

curl -sf -u "$USER:$PASS" -X DELETE "$BASE/remote.php/dav/files/$USER/$NAME" > /dev/null
rm -f /tmp/$NAME
echo "cleaned up $NAME"

if [ "$FAILURES" = "0" ]; then
    echo ""
    echo "all checks passed"
    exit 0
fi
echo ""
echo "$FAILURES check(s) failed"
exit 1
