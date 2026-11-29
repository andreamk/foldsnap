<?php

/**
 * Load the shared media interface after Elementor resets its editor assets.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\TpSupport\Elementor;

use FoldSnap\Controllers\EntryPoints\MediaLibraryController;
use FoldSnap\Core\TpSupport\AbstractTpSupport;

final class ElementorSupport extends AbstractTpSupport
{
    /**
     * Check whether Elementor is loaded.
     *
     * @return bool
     */
    public function isAvailable(): bool
    {
        return defined('ELEMENTOR_VERSION');
    }

    /**
     * Attach FoldSnap media support to the Elementor editor.
     *
     * @return void
     */
    protected function registerHooks(): void
    {
        add_action('elementor/editor/after_enqueue_scripts', [$this, 'enqueueAssets']);
    }

    /**
     * Load FoldSnap assets for the Elementor media picker.
     *
     * @return void
     */
    public function enqueueAssets(): void
    {
        if ($this->isAvailable() && doing_action('elementor/editor/after_enqueue_scripts')) {
            MediaLibraryController::getInstance()->enqueueModalAssets();
        }
    }
}
