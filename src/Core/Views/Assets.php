<?php

/**
 * Shared utilities for compiled view assets.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Core\Views;

use RuntimeException;

final class Assets
{
    /**
     * Register the shared FoldSnap tooltip surface and WordPress popover styles.
     *
     * @return void
     */
    public static function registerTooltipStyles(): void
    {
        wp_register_style(
            'foldsnap-tooltip',
            FOLDSNAP_PLUGIN_URL . '/assets/css/foldsnap-tooltip.css',
            ['wp-components'],
            (string) filemtime(FOLDSNAP_PATH . '/assets/css/foldsnap-tooltip.css')
        );
    }

    /**
     * Load and validate the build manifest for a script.
     *
     * @param string $handle Script handle, without the .asset.php suffix.
     *
     * @return array{dependencies:list<non-empty-string>,version:non-empty-string}
     *
     * @throws RuntimeException If the manifest is missing, unreadable, or invalid.
     */
    public static function getScriptData(string $handle): array
    {
        $assetFile = FOLDSNAP_PATH . '/assets/js/' . $handle . '.asset.php';
        if (!is_file($assetFile) || !is_readable($assetFile)) {
            throw new RuntimeException(
                esc_html(sprintf('Script asset manifest "%s" is missing or unreadable.', $handle))
            );
        }

        $asset = require $assetFile;
        if (
            !is_array($asset)
            || !isset($asset['dependencies'], $asset['version'])
            || !is_array($asset['dependencies'])
            || !is_string($asset['version'])
            || '' === $asset['version']
        ) {
            throw new RuntimeException(
                esc_html(sprintf('Script asset manifest "%s" has invalid dependencies or version.', $handle))
            );
        }

        $dependencies = [];
        foreach ($asset['dependencies'] as $dependency) {
            if (!is_string($dependency) || '' === $dependency) {
                throw new RuntimeException(
                    esc_html(sprintf('Script asset manifest "%s" contains an invalid dependency.', $handle))
                );
            }
            $dependencies[] = $dependency;
        }

        return [
            'dependencies' => $dependencies,
            'version'      => $asset['version'],
        ];
    }
}
