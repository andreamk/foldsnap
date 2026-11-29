<?php

/**
 * Load the shared media interface in Brizy's editor document.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\TpSupport\Brizy;

use FoldSnap\Controllers\EntryPoints\MediaLibraryController;
use FoldSnap\Core\TpSupport\AbstractTpSupport;

final class BrizySupport extends AbstractTpSupport
{
    /**
     * Check whether Brizy is loaded.
     *
     * @return bool
     */
    public function isAvailable(): bool
    {
        return defined('BRIZY_VERSION');
    }

    /**
     * Attach FoldSnap media support to the Brizy editor.
     *
     * @return void
     */
    protected function registerHooks(): void
    {
        add_action('brizy_editor_enqueue_scripts', [$this, 'enqueueAssets']);
    }

    /**
     * Load FoldSnap assets for the Brizy media picker.
     *
     * @return void
     */
    public function enqueueAssets(): void
    {
        if ($this->isAvailable() && doing_action('brizy_editor_enqueue_scripts')) {
            MediaLibraryController::getInstance()->enqueueModalAssets();
        }
    }
}
