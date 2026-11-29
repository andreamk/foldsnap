<?php

/**
 * Immutable folder read from a third-party source.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Services\TpImport;

use InvalidArgumentException;

final class SourceFolder
{
    /**
     * Create a source folder from its ID, parent and name.
     *
     * @param int    $id       Positive source identity.
     * @param int    $parentId Source parent identity; zero denotes the top level.
     * @param string $name     Plain-text folder name.
     * @param int    $position Source sibling order.
     */
    public function __construct(
        public readonly int $id,
        public readonly int $parentId,
        public readonly string $name,
        public readonly int $position = 0
    ) {
        if ($id <= 0 || $parentId < 0 || $id === $parentId || '' === trim($name)) {
            throw new InvalidArgumentException(esc_html__('The source contains an invalid folder.', 'foldsnap'));
        }
    }
}
