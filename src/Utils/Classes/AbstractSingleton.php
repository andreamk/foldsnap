<?php

/**
 * Shared request-local singleton lifecycle.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Utils\Classes;

abstract class AbstractSingleton
{
    /** @var static[] */
    private static array $instances = [];

    /**
     * Return the request-local instance of the concrete class.
     *
     * @return static
     */
    final public static function getInstance(): static
    {
        $class                     = static::class;
        self::$instances[$class] ??= new static();

        return self::$instances[$class];
    }

    /**
     * Initialize the concrete singleton without exposing public construction.
     */
    abstract protected function __construct();

    /**
     * Prevent cloning outside the singleton.
     *
     * @return void
     */
    final protected function __clone(): void
    {
    }
}
