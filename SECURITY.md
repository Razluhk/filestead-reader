# Security

This app shows files that may come from someone else, so I am glad about every report on how it handles hostile files.

## Reporting a vulnerability

Please do not open a public issue. Use GitHub's private reporting instead: on the repository page, "Security", then "Report a vulnerability". Add the smallest file that shows the problem, without private content.

Nextcloud's own bug bounty programme covers Nextcloud and its official apps, not this app. A problem in Nextcloud itself belongs there.

## Supported versions

I fix problems in the latest version on the `main` branch.

## What the app should guarantee

- A document never runs a script, and it cannot reach the page around it, the cookies or the session.
- Opening a file loads nothing from other servers.
- A user only sees files from their own folder in Nextcloud, shares included.
- The source of a diagram cannot make Graphviz read files on the server.

A way around any of these is a vulnerability. How the app does it is in the [README](README.md#how-it-treats-untrusted-files).
