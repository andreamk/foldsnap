<?php

/**
 * Immutable DTO representing a folder (taxonomy term).
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Models;

use FoldSnap\Utils\Sanitize;
use WP_Term;

/**
 * @phpstan-type FolderArray array{
 *     id: int,
 *     name: string,
 *     slug: string,
 *     parent_id: int,
 *     media_count: int,
 *     size: int,
 *     disk_file_count: int,
 *     disk_size: int,
 *     total_media_count: int,
 *     total_size: int,
 *     total_disk_file_count: int,
 *     total_disk_size: int,
 *     color: string,
 *     position: int,
 *     has_children: bool,
 *     is_root: bool
 * }
 */
final class FolderModel
{
    public const META_COLOR           = 'foldsnap_folder_color';
    public const META_POSITION        = 'foldsnap_folder_position';
    public const META_SIZE            = 'foldsnap_folder_size';
    public const META_COUNT           = 'foldsnap_folder_count';
    public const META_DISK_FILE_COUNT = 'foldsnap_folder_disk_file_count';
    public const META_DISK_SIZE       = 'foldsnap_folder_disk_size';

    public const ROOT_ID   = 0;
    public const NO_PARENT = -1;

    /**
     * Create a folder snapshot from its identity, hierarchy and counters.
     *
     * @param int    $id                 Term ID (0 for Root)
     * @param string $name               Folder name
     * @param string $slug               Folder slug
     * @param int    $parentId           -1 = Root, 0 = child of Root, >0 = nested
     * @param int    $mediaCount         Direct media count (term_taxonomy.count)
     * @param int    $totalMediaCount    Recursive media count
     * @param int    $totalSize          Recursive size in bytes
     * @param string $color              Hex color code
     * @param int    $position           Sort position
     * @param bool   $hasChildren        Whether the folder has direct children
     * @param bool   $isRoot             Virtual root flag
     * @param int    $totalDiskFileCount Recursive physical file count.
     * @param int    $totalDiskSize      Recursive physical disk usage.
     * @param int    $size               Direct original bytes.
     * @param int    $diskFileCount      Direct physical file count.
     * @param int    $diskSize           Direct physical bytes.
     */
    public function __construct(
        private readonly int $id,
        private readonly string $name,
        private readonly string $slug,
        private readonly int $parentId,
        private readonly int $mediaCount,
        private readonly int $totalMediaCount,
        private readonly int $totalSize,
        private readonly string $color,
        private readonly int $position,
        private readonly bool $hasChildren = false,
        private readonly bool $isRoot = false,
        private readonly int $totalDiskFileCount = 0,
        private readonly int $totalDiskSize = 0,
        private readonly int $size = 0,
        private readonly int $diskFileCount = 0,
        private readonly int $diskSize = 0
    ) {
    }

    /**
     * Get term ID
     *
     * @return int
     */
    public function getId(): int
    {
        return $this->id;
    }

    /**
     * Get folder name
     *
     * @return string
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Get folder slug
     *
     * @return string
     */
    public function getSlug(): string
    {
        return $this->slug;
    }

    /**
     * Get parent term ID (-1 = Root, 0 = child of Root, >0 = nested)
     *
     * @return int
     */
    public function getParentId(): int
    {
        return $this->parentId;
    }

    /**
     * Get number of media directly assigned (not recursive)
     *
     * @return int
     */
    public function getMediaCount(): int
    {
        return $this->mediaCount;
    }

    /**
     * Get hex color code
     *
     * @return string
     */
    public function getColor(): string
    {
        return $this->color;
    }

    /**
     * Get sort position
     *
     * @return int
     */
    public function getPosition(): int
    {
        return $this->position;
    }

    /**
     * Get recursive media count (direct + every descendant's direct)
     *
     * @return int
     */
    public function getTotalMediaCount(): int
    {
        return $this->totalMediaCount;
    }

    /**
     * Get recursive size in bytes (direct + every descendant's direct)
     *
     * @return int
     */
    public function getTotalSize(): int
    {
        return $this->totalSize;
    }

    /**
     * Get recursive physical file count.
     *
     * @return int
     */
    public function getTotalDiskFileCount(): int
    {
        return $this->totalDiskFileCount;
    }

    /**
     * Get recursive physical disk usage.
     *
     * @return int Bytes.
     */
    public function getTotalDiskSize(): int
    {
        return $this->totalDiskSize;
    }

    /**
     * Whether this folder has at least one direct child folder
     *
     * @return bool
     */
    public function hasChildren(): bool
    {
        return $this->hasChildren;
    }

    /**
     * Returns true if this model represents the virtual Root folder (id 0).
     *
     * @return bool
     */
    public function isRoot(): bool
    {
        return $this->isRoot;
    }

    /**
     * Factory for the virtual Root FolderModel.
     *
     * All counter fields are passed in explicitly; Root has no backing
     * term meta to read from.
     *
     * @param int  $mediaCount         Direct media count (unassigned attachments).
     * @param int  $totalMediaCount    Recursive media count.
     * @param int  $totalSize          Recursive total size in bytes.
     * @param bool $hasChildren        Whether top-level folders exist.
     * @param int  $totalDiskFileCount Global physical file count.
     * @param int  $totalDiskSize      Global physical disk usage.
     * @param int  $size               Unassigned original bytes.
     * @param int  $diskFileCount      Unassigned physical file count.
     * @param int  $diskSize           Unassigned physical bytes.
     *
     * @return self
     */
    public static function root(
        int $mediaCount = 0,
        int $totalMediaCount = 0,
        int $totalSize = 0,
        bool $hasChildren = false,
        int $totalDiskFileCount = 0,
        int $totalDiskSize = 0,
        int $size = 0,
        int $diskFileCount = 0,
        int $diskSize = 0
    ): self {
        return new self(
            self::ROOT_ID,
            __('Root', 'foldsnap'),
            'root',
            self::NO_PARENT,
            $mediaCount,
            $totalMediaCount,
            $totalSize,
            '',
            0,
            $hasChildren,
            true,
            $totalDiskFileCount,
            $totalDiskSize,
            $size,
            $diskFileCount,
            $diskSize
        );
    }

    /**
     * Build models from a list of WP_Term objects.
     *
     * Pure factory: the caller must supply a `term_id => has_children` map
     * for every term it cares about (terms missing from the map default
     * to `has_children = false`). Pre-warming the term-meta cache is also
     * the caller's responsibility — the model layer never queries.
     *
     * Production callers funnel through FolderRepository, which handles
     * both lookups in one batched query each.
     *
     * @param WP_Term[]                                                              $terms              WordPress term objects.
     * @param array<int,bool>                                                        $hasChildrenById    Map of term ID => has_children.
     * @param array<int,array{count:int,size:int,disk_file_count:int,disk_size:int}> $childrenTotalsById Recursive totals of direct child folders.
     *
     * @return self[]
     */
    public static function fromTerms(array $terms, array $hasChildrenById = [], array $childrenTotalsById = []): array
    {
        if (empty($terms)) {
            return [];
        }

        $models = [];
        foreach ($terms as $term) {
            $hasChildren = $hasChildrenById[$term->term_id] ?? false;
            $models[]    = self::buildFromTerm($term, $hasChildren, $childrenTotalsById[$term->term_id] ?? []);
        }
        return $models;
    }

    /**
     * Build a model from a single WP_Term.
     *
     * @param WP_Term $term        WordPress term object.
     * @param bool    $hasChildren Whether the term has at least one direct child.
     *
     * @return self
     */
    public static function fromTerm(WP_Term $term, bool $hasChildren = false): self
    {
        return self::buildFromTerm($term, $hasChildren);
    }

    /**
     * Internal: build a single model assuming meta is already cached
     *
     * @param WP_Term                                                         $term           WordPress term object
     * @param bool                                                            $hasChildren    Whether the term has at least one direct child
     * @param array{count?:int,size?:int,disk_file_count?:int,disk_size?:int} $childrenTotals Recursive totals of direct child folders.
     *
     * @return self
     */
    private static function buildFromTerm(WP_Term $term, bool $hasChildren, array $childrenTotals = []): self
    {
        $color = get_term_meta($term->term_id, self::META_COLOR, true);
        if (! is_string($color)) {
            $color = '';
        }

        $position           = Sanitize::toInt(get_term_meta($term->term_id, self::META_POSITION, true));
        $totalCount         = Sanitize::toInt(get_term_meta($term->term_id, self::META_COUNT, true));
        $totalSize          = Sanitize::toInt(get_term_meta($term->term_id, self::META_SIZE, true));
        $totalDiskFileCount = Sanitize::toInt(get_term_meta($term->term_id, self::META_DISK_FILE_COUNT, true));
        $totalDiskSize      = Sanitize::toInt(get_term_meta($term->term_id, self::META_DISK_SIZE, true));

        return new self(
            $term->term_id,
            wp_specialchars_decode($term->name, ENT_QUOTES),
            $term->slug,
            $term->parent,
            $term->count,
            $totalCount,
            $totalSize,
            $color,
            $position,
            $hasChildren,
            false,
            $totalDiskFileCount,
            $totalDiskSize,
            max(0, $totalSize - ($childrenTotals['size'] ?? 0)),
            max(0, $totalDiskFileCount - ($childrenTotals['disk_file_count'] ?? 0)),
            max(0, $totalDiskSize - ($childrenTotals['disk_size'] ?? 0))
        );
    }

    /**
     * Serialize the model to its full set of properties
     *
     * @return FolderArray
     */
    public function toArray(): array
    {
        return [
            'id'                    => $this->id,
            'name'                  => $this->name,
            'slug'                  => $this->slug,
            'parent_id'             => $this->parentId,
            'media_count'           => $this->mediaCount,
            'size'                  => $this->size,
            'disk_file_count'       => $this->diskFileCount,
            'disk_size'             => $this->diskSize,
            'total_media_count'     => $this->totalMediaCount,
            'total_size'            => $this->totalSize,
            'total_disk_file_count' => $this->totalDiskFileCount,
            'total_disk_size'       => $this->totalDiskSize,
            'color'                 => $this->color,
            'position'              => $this->position,
            'has_children'          => $this->hasChildren,
            'is_root'               => $this->isRoot,
        ];
    }
}
