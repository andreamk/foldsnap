<?php

/**
 * Singleton fixture without an optional serialization guard.
 *
 * @package FoldSnap\Tests\TestsUtils
 */

declare(strict_types=1);

namespace FoldSnap\Tests\TestsUtils;

use FoldSnap\Utils\Classes\AbstractSingleton;

final class SerializableTestSingleton extends AbstractSingleton
{
    public string $value = 'initial';

    /**
     * Initialize the fixture through the shared singleton lifecycle.
     */
    protected function __construct()
    {
    }
}
