<?php

/**
 * Load folders in Beaver Builder's top-level media UI, not its public canvas.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\TpSupport\BeaverBuilder;

use FoldSnap\Controllers\EntryPoints\MediaLibraryController;
use FoldSnap\Core\TpSupport\AbstractTpSupport;

final class BeaverBuilderSupport extends AbstractTpSupport
{
    /** @return bool */
    public function isAvailable(): bool
    {
        return defined('FL_BUILDER_VERSION');
    }

    /** @return void */
    protected function registerHooks(): void
    {
        add_action('fl_builder_ui_enqueue_scripts', [$this, 'enqueueAssets'], 20);
    }

    /** @return void */
    public function enqueueAssets(): void
    {
        // This product hook runs after its top-level UI clears the script queue.
        if ($this->isAvailable() && doing_action('fl_builder_ui_enqueue_scripts')) {
            MediaLibraryController::getInstance()->enqueueModalAssets();
        }
    }
}
