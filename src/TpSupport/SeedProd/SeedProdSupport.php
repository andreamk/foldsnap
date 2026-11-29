<?php

/**
 * Restore the shared media interface after SeedProd Lite's asset cleanup.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\TpSupport\SeedProd;

use FoldSnap\Controllers\EntryPoints\MediaLibraryController;
use FoldSnap\Core\TpSupport\AbstractTpSupport;

final class SeedProdSupport extends AbstractTpSupport
{
    /**
     * Check whether SeedProd Lite is loaded.
     *
     * @return bool
     */
    public function isAvailable(): bool
    {
        return defined('SEEDPROD_BUILD') && 'lite' === SEEDPROD_BUILD;
    }

    /**
     * Attach FoldSnap media support to the SeedProd Lite editor.
     *
     * @return void
     */
    protected function registerHooks(): void
    {
        // SeedProd removes other assets at admin_enqueue_scripts/PHP_INT_MAX.
        add_action('admin_print_styles', [$this, 'enqueueAssets'], 5);
    }

    /**
     * Load FoldSnap assets for the SeedProd Lite media picker.
     *
     * @return void
     */
    public function enqueueAssets(): void
    {
        $screen = get_current_screen();
        if (!$this->isAvailable() || !is_admin() || null === $screen || 'admin_page_seedprod_lite_builder' !== $screen->id) {
            return;
        }
        if (!current_user_can('upload_files')) {
            return;
        }
        // Its normal-mode cleanup deregisters the Core components stylesheet.
        if (!wp_style_is('wp-components', 'registered')) {
            wp_default_styles(wp_styles());
        }
        MediaLibraryController::getInstance()->enqueueModalAssets();
    }
}
