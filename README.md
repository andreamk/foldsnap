# FoldSnap

[![PHP 8.1 & 8.5](https://img.shields.io/github/actions/workflow/status/andreamk/foldsnap/ci.yml?branch=main&event=push&label=PHP%208.1%20%26%208.5)](https://github.com/andreamk/foldsnap/actions/workflows/ci.yml?query=branch%3Amain+event%3Apush)
[![PHPStan & PHPCS](https://img.shields.io/github/actions/workflow/status/andreamk/foldsnap/ci.yml?branch=main&event=push&label=PHPStan%20%26%20PHPCS)](https://github.com/andreamk/foldsnap/actions/workflows/ci.yml?query=branch%3Amain+event%3Apush)
[![JavaScript](https://img.shields.io/github/actions/workflow/status/andreamk/foldsnap/ci.yml?branch=main&event=push&label=JavaScript)](https://github.com/andreamk/foldsnap/actions/workflows/ci.yml?query=branch%3Amain+event%3Apush)
[![Formatting](https://img.shields.io/github/actions/workflow/status/andreamk/foldsnap/formatting.yml?branch=main&event=push&label=Formatting)](https://github.com/andreamk/foldsnap/actions/workflows/formatting.yml?query=branch%3Amain+event%3Apush)

FoldSnap adds folders to the WordPress Media Library while keeping attachments in their normal WordPress storage. Folder management operates within each site, including sites in a multisite network.

[FoldSnap on WordPress.org](https://wordpress.org/plugins/foldsnap/)

![Photography Archive folders in the WordPress Media Library](wordpress-org/screenshot-1.png)

This is an actively maintained WordPress plugin with a PHP backend and a React interface.

WordPress Abilities and WP-CLI expose folder and media management, uploads, downloads, scheduling and maintenance to integrations.

## Development

Use the PHP and Node runtimes declared in `composer.json`, the isolated tool manifests and `.nvmrc`. Install dependencies from the committed lockfiles:

```sh
composer install
composer install --working-dir=tools/extra-composer/code-analysis
composer install --working-dir=tools/extra-composer/phpunit
npm ci
npm run build
```

Prepare the dedicated test environments. Run `composer fullcheck` for the complete check.

## Source and license

Maintain backend source in `src/`, frontend source in `views/js/`, and authored styles in `assets/css/`. Compiled JavaScript in `assets/js/` is generated. Distribution staging and archives belong in `tools/tmp/`.

FoldSnap is licensed under [GPL-2.0-or-later](LICENSE.txt).
