<?php

/**
 * Optional, request-local runtime support for an active third-party product.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Core\TpSupport;

abstract class AbstractTpSupport
{
    private bool $registered = false;

    /**
     * Check availability after plugins have loaded, independently of import data.
     *
     * @return bool
     */
    abstract public function isAvailable(): bool;

    /**
     * Register the product's hooks at most once when the product is available.
     *
     * @return void
     */
    final public function register(): void
    {
        if ($this->registered || !$this->isAvailable()) {
            return;
        }
        $this->registered = true;
        $this->registerHooks();
    }

    /**
     * Register product-specific hooks; callbacks must enforce editor eligibility.
     *
     * @return void
     */
    abstract protected function registerHooks(): void;
}
