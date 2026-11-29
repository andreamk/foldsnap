<?php

/**
 * Load the shared media interface after Zion Builder resets its asset registries.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\TpSupport\ZionBuilder;

use FoldSnap\Controllers\EntryPoints\MediaLibraryController;
use FoldSnap\Core\TpSupport\AbstractTpSupport;

final class ZionBuilderSupport extends AbstractTpSupport
{
    /**
     * Check whether Zion Builder is loaded.
     *
     * @return bool
     */
    public function isAvailable(): bool
    {
        return class_exists('ZionBuilder\\Plugin');
    }

    /**
     * Attach FoldSnap media support to the Zion Builder editor.
     *
     * @return void
     */
    protected function registerHooks(): void
    {
        add_action('zionbuilder/editor/after_scripts', [$this, 'enqueueAssets']);
    }

    /**
     * Load FoldSnap assets for the Zion Builder media picker.
     *
     * @return void
     */
    public function enqueueAssets(): void
    {
        if ($this->isAvailable() && doing_action('zionbuilder/editor/after_scripts')) {
            MediaLibraryController::getInstance()->enqueueModalAssets();
        }
    }
}
