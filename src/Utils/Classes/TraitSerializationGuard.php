<?php

/**
 * Optional serialization guard for classes that must remain runtime-only.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Utils\Classes;

use LogicException;

trait TraitSerializationGuard
{
    /**
     * Reject serialization for classes that opt into this guard.
     *
     * @return array<string,mixed>
     */
    final public function __serialize(): array
    {
        throw new LogicException('Serialization is not allowed for this class.');
    }

    /**
     * Reject restoring instances for classes that opt into this guard.
     *
     * @param array<string,mixed> $data Serialized state.
     *
     * @return void
     */
    final public function __unserialize(array $data): void
    {
        throw new LogicException('Unserialization is not allowed for this class.');
    }
}
