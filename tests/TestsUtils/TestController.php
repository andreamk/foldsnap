<?php

/**
 * Concrete controller for testing abstract controller classes
 *
 * @package FoldSnap\Tests\TestsUtils
 */

declare(strict_types=1);

namespace FoldSnap\Tests\TestsUtils;

use FoldSnap\Core\Controllers\AbstractMenuPageController;

class TestController extends AbstractMenuPageController
{
    /**
     * Configuration is supplied by the test-only create() factory.
     */
    protected function __construct()
    {
    }

    /**
     * This fixture uses only the menu framework's built-in hooks.
     *
     * @return void
     */
    protected function registerHooks(): void
    {
    }

    /**
     * Create a new TestController instance, bypassing singleton cache
     *
     * @param string $slug       page slug
     * @param string $pageTitle  page title
     * @param string $menuLabel  menu label
     * @param string $capability required capability
     * @param string $parentSlug parent slug (empty = top-level menu)
     * @param int    $menuPos    menu position
     * @param string $iconUrl    icon URL
     *
     * @return static
     */
    public static function create(
        string $slug = 'test-page',
        string $pageTitle = 'Test Page',
        string $menuLabel = 'Test Menu',
        string $capability = 'manage_options',
        string $parentSlug = '',
        int $menuPos = 50,
        string $iconUrl = ''
    ): self {
        $controller               = new self();
        $controller->pageSlug     = $slug;
        $controller->pageTitle    = $pageTitle;
        $controller->menuLabel    = $menuLabel;
        $controller->capatibility = $capability;
        $controller->parentSlug   = $parentSlug;
        $controller->menuPos      = $menuPos;
        $controller->iconUrl      = $iconUrl;
        return $controller;
    }

    /**
     * Reset menuHookSuffix for testing
     *
     * @return void
     */
    public function resetMenuHookSuffix(): void
    {
        $this->menuHookSuffix = false;
    }
}
