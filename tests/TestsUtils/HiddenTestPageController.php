<?php

/**
 * Controller fixture for a page without an administration menu entry.
 *
 * @package FoldSnap\Tests\TestsUtils
 */

declare(strict_types=1);

namespace FoldSnap\Tests\TestsUtils;

use FoldSnap\Core\Controllers\AbstractSinglePageController;

final class HiddenTestPageController extends AbstractSinglePageController
{
    /**
     * Configure a hidden page restricted to administrators.
     */
    protected function __construct()
    {
        $this->pageSlug     = 'foldsnap-test-hidden';
        $this->pageTitle    = 'Hidden test page';
        $this->capatibility = 'manage_options';
    }

    /**
     * Leave the hidden test page without additional hooks.
     *
     * @return void
     */
    protected function registerHooks(): void
    {
    }
}
