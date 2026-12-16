# FoldSnap

[![PHP 8.1 & 8.5](https://img.shields.io/github/actions/workflow/status/andreamk/foldsnap/ci.yml?branch=main&event=push&label=PHP%208.1%20%26%208.5)](https://github.com/andreamk/foldsnap/actions/workflows/ci.yml?query=branch%3Amain+event%3Apush)
[![PHPStan & PHPCS](https://img.shields.io/github/actions/workflow/status/andreamk/foldsnap/ci.yml?branch=main&event=push&label=PHPStan%20%26%20PHPCS)](https://github.com/andreamk/foldsnap/actions/workflows/ci.yml?query=branch%3Amain+event%3Apush)
[![JavaScript](https://img.shields.io/github/actions/workflow/status/andreamk/foldsnap/ci.yml?branch=main&event=push&label=JavaScript)](https://github.com/andreamk/foldsnap/actions/workflows/ci.yml?query=branch%3Amain+event%3Apush)
[![Formatting](https://img.shields.io/github/actions/workflow/status/andreamk/foldsnap/formatting.yml?branch=main&event=push&label=Formatting)](https://github.com/andreamk/foldsnap/actions/workflows/formatting.yml?query=branch%3Amain+event%3Apush)

FoldSnap adds folders to the WordPress Media Library while keeping attachments in their normal WordPress storage. Folder management operates within each site, including sites in a multisite network.

[FoldSnap on WordPress.org](https://wordpress.org/plugins/foldsnap/) · [Try the live demo](https://playground.wordpress.net/?storage=temp&blueprint-url=https%3A%2F%2Fwordpress.org%2Fplugins%2Fwp-json%2Fplugins%2Fv1%2Fplugin%2Ffoldsnap%2Fblueprint.json)

![Folder sizes and Quick Access shortcuts in the WordPress Media Library](wordpress-org/screenshot-1.png)

## Working with media

- **Quick Access** — Choose **Pin to Quick Access** from a folder’s menu. Open a pinned folder or drag files onto its shortcut below the tree. Each user has their own shortcuts.
- **Media actions** — Right-click a thumbnail, use the three dots or press Shift+F10 in the Media Library grid or a WordPress media picker. The menu offers view, edit, download, replace and delete actions according to your permissions.
- **Replace media file** — Upload a file of the same format while keeping its attachment ID, main URL, folder and alt text. FoldSnap also preserves the filenames of local image sizes tracked by WordPress. Replacing an image removes its previous edits.

In the Playground demo, open **Gardens** from Quick Access to jump straight to **Landscapes → Gardens**. To try filing a photo, drag **Daffodils** from **Root** onto the **Gardens** shortcut.

WordPress Abilities and WP-CLI expose folder and media management, uploads, file replacement, downloads, scheduling and maintenance to integrations.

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
