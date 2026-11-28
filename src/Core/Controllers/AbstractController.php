<?php

/**
 * Shared registration lifecycle for all controllers.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Core\Controllers;

use FoldSnap\Utils\Classes\AbstractSingleton;
use FoldSnap\Utils\Classes\TraitSerializationGuard;

abstract class AbstractController extends AbstractSingleton
{
    use TraitSerializationGuard;

    private bool $registered = false;

    /**
     * Register this controller's hooks once per instance.
     *
     * @return void
     */
    final public function register(): void
    {
        if ($this->registered) {
            return;
        }

        $this->registerHooks();
        $this->registered = true;
    }

    /**
     * Connect the controller to its WordPress entry points.
     *
     * @return void
     */
    abstract protected function registerHooks(): void;
}
