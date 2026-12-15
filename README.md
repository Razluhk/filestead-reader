# Filestead Reader for Nextcloud (Markdown and HTML)

A reading view for Markdown and HTML files in Nextcloud. Files are typeset on the
server and shown without running any script from the document.

![Markdown reading view](docs/screenshots/leseansicht-hell.png)

## Why

Nextcloud deliberately offers HTML files as a download only. If a `.html` file were
rendered inline under the Nextcloud origin, its JavaScript would run with the session
cookie, the request token and the WebDAV access of the signed-in user. A shared file
would be a one-click account takeover.

This app makes such files readable without opening that door. Markdown takes the same
path: it is rendered on the server and passed through the same filter as a foreign
HTML file.

## What you get

- **Opens like a PDF.** The app has no menu entry and no page of its own. It registers
  with the Nextcloud Viewer, so a click on a `.html`, `.xhtml` or `.md` file opens it
  wherever the Viewer is used: Files, Favorites, Shared with me, Talk.
- **HTML in two modes.** *Original* shows the document unchanged inside a sandbox:
  layout and CSS stay, scripts do not run. *Cleaned* rebuilds the document on the server
  from an allow list of elements and attributes.
- **Markdown as a reading view.** CommonMark with tables, strikethrough, autolinks and
  task lists, footnotes, definition lists, a header block from YAML front matter and a
  table of contents from three headings up. Code blocks are highlighted on the server.
  A second mode, *Source*, shows the file unchanged with line numbers.
- **Images from your own files.** A relative image path is resolved next to the
  document and embedded. This also covers images added while editing in the Text app.
- **Diagrams from text.** A code block marked `dot` or `graphviz` is drawn on the
  server and embedded as an image (needs Graphviz on the server, optional).
- **Light and dark.** The view follows the theme chosen in Nextcloud.
- **Edit hands over to Text.** For Markdown files you may edit, a button passes the
  open file to the Nextcloud Text app.

![The same document in the dark theme](docs/screenshots/leseansicht-dunkel.png)

![An HTML file in Original mode](docs/screenshots/html-original.png)

## How it treats untrusted files

A file from someone else is treated as hostile input. Two independent layers protect
the reader, and neither is assumed to be complete on its own.

- **Sandbox.** The document is shown in an `<iframe>` with a `sandbox` attribute, and
  the response itself carries a `sandbox` content security policy. The document ends
  up in an opaque origin: no script execution, no cookie, no `localStorage`, no access
  to the surrounding page. `allow-scripts` and `allow-same-origin` are never combined.
- **Allow list.** In Cleaned mode and for all Markdown output, the server rebuilds the
  page from allowed elements and attributes. Links may only use http, https or mailto.
  Images may only be embedded raster images; SVG is refused because it can carry
  script. Styles with `url()`, `@import` or `expression` are dropped.
- **No external requests.** Remote images, fonts and style sheets are not loaded, so
  opening a file never tells a third party the reader's IP address.
- **Own files only.** A file is resolved only inside the folder of the signed-in user.
  Someone else's file id answers with 404.
- **Diagrams.** The diagram source goes to Graphviz without a shell, with an empty
  environment, a time limit of 8 seconds and size limits. A diagram that asks Graphviz
  to read files from disk is refused, not cleaned.

## Limits by design

- No JavaScript, in either mode. Documents that build their content with scripts do
  not work here.
- External images, fonts and style sheets are not loaded, so a page can look different
  from the same file in a normal browser tab.
- Mermaid diagrams are not supported, because Mermaid is a JavaScript library.
- Files larger than 5 MB are refused. Embedded images are limited to 2 MB each and
  12 MB per document (PNG, JPEG, GIF, WebP).
- There is no button back from the Text app to the reading view: close the file and
  open it again.

## Requirements

- Nextcloud 33 to 35 with the Viewer app enabled (it is part of Nextcloud and on by
  default)
- PHP 8.2 or newer
- Optional: Graphviz (`dot`) for diagrams. Without it a diagram block stays a
  highlighted code block and everything else works.

The PHP libraries the app needs (`league/commonmark`, `scrivo/highlight.php`,
`symfony/yaml`) are shipped in the `composer` folder. Nothing is downloaded at runtime.

## Installation

The app is not listed in the Nextcloud App Store yet, and there is no packaged release
yet. Install it from this repository: copy the `filestead_reader` folder (it holds the
complete app, including the built script and the PHP libraries) into the `custom_apps`
directory of your Nextcloud and enable it:

```
occ app:enable filestead_reader
```

## Configuration

By default a click on a Markdown or HTML file opens the reading view. To leave the
click with the Text app and keep the reading view as a menu entry only:

```
occ config:app:set filestead_reader default_action --value=no
```

Back to the default with `--value=yes` or
`occ config:app:delete filestead_reader default_action`.

## Development and tests

```
cd filestead_reader
npm install
npm run build   # writes js/main.js
npm test
```

The PHP tests are plain scripts and run without a test framework:

```
php tests/php/HtmlSanitizerTest.php
php tests/php/MarkdownRendererTest.php
php tests/php/InlineImageResolverTest.php
```

`scripts/smoke_teststation.sh` checks a running Nextcloud end to end (headers, all
modes, image embedding, size limits, anonymous access).

The design decisions, the integration details with the Viewer and the Text app, and
the notes from testing are in [docs/ENTWICKLUNG.md](docs/ENTWICKLUNG.md) (German).

## Licence

AGPL-3.0-or-later, see [COPYING](COPYING). The licences of the shipped libraries are
in their folders under `filestead_reader/composer`.
