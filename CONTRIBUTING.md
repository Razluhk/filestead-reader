# Contributing

Thanks for helping. I am glad about bug reports with a small example file and about focused pull requests.

- Security problems go to a private report, see [SECURITY.md](SECURITY.md).
- For anything bigger than a fix, open an issue first. Some things are left out on purpose, see "Limits by design" in the [README](README.md#limits-by-design).

## Pull requests

Keep one change per pull request and run the tests before you push:

```sh
cd filestead_reader
npm ci
npm test
npm run build
php tests/php/HtmlSanitizerTest.php
php tests/php/MarkdownRendererTest.php
php tests/php/InlineImageResolverTest.php
```

- Commit the rebuilt `js/main.js` together with changes in `src/`.
- A change to the sanitizer needs a test that fails without it.

By contributing you agree that your work is published under the AGPL-3.0-or-later, like the rest of the app.
