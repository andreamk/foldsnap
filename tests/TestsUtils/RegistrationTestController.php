<?php

/**
 * Controller fixture with observable hook registration effects.
 *
 * @package FoldSnap\Tests\TestsUtils
 */

declare(strict_types=1);

namespace FoldSnap\Tests\TestsUtils;

use FoldSnap\Core\Controllers\AbstractController;

final class RegistrationTestController extends AbstractController
{
    /**
     * This fixture has no dependencies.
     */
    protected function __construct()
    {
    }

    /**
     * Install a filter that makes controller registration observable.
     *
     * @return void
     */
    protected function registerHooks(): void
    {
        add_filter('foldsnap_test_controller_value', static fn(int $value): int => $value + 1);
    }
}
