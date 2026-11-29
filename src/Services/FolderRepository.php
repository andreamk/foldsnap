<?php

/**
 * Repository for folder CRUD operations
 *
 * Owns folder lookup, creation, update, and deletion against the
 * `foldsnap_folder` taxonomy. Counter math and media-folder assignment
 * live in dedicated services; folder naming rules stay with persistence.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Services;

use Exception;
use FoldSnap\Models\FolderModel;
use FoldSnap\Utils\Sanitize;
use InvalidArgumentException;
use wpdb;
use WP_Term;

class FolderRepository
{
    private ?FolderTreeNavigator $navigator = null;

    /**
     * Connect folder mutations to their counter updates.
     *
     * @param FolderCounterService $counters Counter writer + Root accessor.
     */
    public function __construct(
        private readonly FolderCounterService $counters
    ) {
    }

    /**
     * Lazy-initialised navigator. Reused across calls in the same request
     * (e.g. one path resolution per row in a paginated search).
     *
     * @return FolderTreeNavigator
     */
    private function navigator(): FolderTreeNavigator
    {
        $this->navigator ??= new FolderTreeNavigator($this);
        return $this->navigator;
    }

    /**
     * Hydrate FolderModel instances from WP_Term objects.
     *
     * Pre-warms the term-meta cache and fetches the children-count map
     * in a single query each, then hands both off to the pure model
     * factory. The model layer never queries the DB itself.
     *
     * @param WP_Term[] $terms WordPress term objects to hydrate.
     *
     * @return FolderModel[]
     */
    private function materializeModels(array $terms): array
    {
        if (empty($terms)) {
            return [];
        }

        $termIds = array_map(static fn (WP_Term $t): int => $t->term_id, $terms);

        update_termmeta_cache($termIds);
        $counts = Database::getChildrenCounts($termIds, TaxonomyService::TAXONOMY_NAME);

        $hasChildrenById = [];
        foreach ($counts as $termId => $count) {
            $hasChildrenById[$termId] = $count > 0;
        }

        $childrenTotals = Database::getChildrenTotalsForFolders($termIds, TaxonomyService::TAXONOMY_NAME);
        return FolderModel::fromTerms($terms, $hasChildrenById, $childrenTotals);
    }

    /**
     * Retrieve a single folder by term ID
     *
     * Term ID 0 yields the synthetic Root folder (no database row backs it);
     * its direct media count is the number of unassigned attachments.
     *
     * @param int $termId Term ID (0 = virtual Root)
     *
     * @return FolderModel|null
     */
    public function getById(int $termId): ?FolderModel
    {
        if (FolderModel::ROOT_ID === $termId) {
            return $this->buildRootModel();
        }

        $term = get_term($termId, TaxonomyService::TAXONOMY_NAME);

        if (! $term instanceof WP_Term) {
            return null;
        }

        return $this->materializeModels([$term])[0];
    }

    /**
     * Find an existing sibling using the same normalization as folder creation.
     *
     * @param string $name     Requested plain-text name.
     * @param int    $parentId Destination parent, or zero for the top level.
     *
     * @return FolderModel|null
     */
    public function findByName(string $name, int $parentId): ?FolderModel
    {
        $name  = self::prepareName($name);
        $query = Sanitize::str(wp_unslash(sanitize_term_field('name', wp_slash($name), 0, TaxonomyService::TAXONOMY_NAME, 'db')));
        $terms = get_terms([
            'taxonomy'   => TaxonomyService::TAXONOMY_NAME,
            'hide_empty' => false,
            'parent'     => $parentId,
            'name'       => $query,
        ]);
        if (is_wp_error($terms)) {
            throw new Exception(esc_html__('Existing folders could not be read.', 'foldsnap'));
        }
        // Match the sibling naming policy even on accent-insensitive DB collations.
        foreach (is_array($terms) ? $terms : [] as $term) {
            if ($term instanceof WP_Term && mb_strtolower(wp_specialchars_decode($term->name, ENT_QUOTES)) === mb_strtolower($name)) {
                return $this->materializeModels([$term])[0];
            }
        }
        return null;
    }

    /**
     * Build the virtual Root model with current global counters and has_children
     *
     * @return FolderModel
     */
    private function buildRootModel(): FolderModel
    {
        $topLevelCounts = Database::getChildrenCounts([0], TaxonomyService::TAXONOMY_NAME);
        $hasChildren    = ($topLevelCounts[0] ?? 0) > 0;

        $childrenTotals = Database::getChildrenTotalsForFolders([0], TaxonomyService::TAXONOMY_NAME);
        $assigned       = $childrenTotals[0] ?? [];

        return FolderModel::root(
            $this->counters->getUnassignedCount(),
            $this->counters->getGlobalCount(),
            $this->counters->getGlobalSize(),
            $hasChildren,
            $this->counters->getGlobalDiskFileCount(),
            $this->counters->getGlobalDiskSize(),
            max(0, $this->counters->getGlobalSize() - ($assigned['size'] ?? 0)),
            max(0, $this->counters->getGlobalDiskFileCount() - ($assigned['disk_file_count'] ?? 0)),
            max(0, $this->counters->getGlobalDiskSize() - ($assigned['disk_size'] ?? 0))
        );
    }

    /**
     * Retrieve multiple folders by term IDs
     *
     * @param int[] $termIds Term IDs to fetch
     *
     * @return FolderModel[] Models indexed numerically (not keyed by ID)
     */
    public function getByIds(array $termIds): array
    {
        $termIds = array_map(intval(...), $termIds);

        if (empty($termIds)) {
            return [];
        }

        $models = [];

        // Inject the virtual Root if requested; get_terms() can't return it.
        if (in_array(FolderModel::ROOT_ID, $termIds, true)) {
            $models[] = $this->buildRootModel();
        }

        $realIds = array_values(array_filter(
            $termIds,
            static fn (int $id): bool => $id > 0
        ));

        if (empty($realIds)) {
            return $models;
        }

        $terms = get_terms(
            [
                'taxonomy'   => TaxonomyService::TAXONOMY_NAME,
                'hide_empty' => false,
                'include'    => $realIds,
            ]
        );

        if (is_wp_error($terms) || ! is_array($terms)) {
            return $models;
        }

        return array_merge($models, $this->materializeModels($terms));
    }

    /**
     * Identify missing real folders without loading folder models or counters.
     *
     * @param list<int> $ids Folder IDs to check.
     *
     * @return list<int> Confirmed missing IDs. An unsuccessful lookup confirms none.
     */
    public function getMissingIds(array $ids): array
    {
        $realIds = array_values(array_filter($ids, static fn (int $id): bool => $id > FolderModel::ROOT_ID));
        if (empty($realIds)) {
            return [];
        }

        /** @var wpdb $wpdb */
        global $wpdb;
        $existingIds = get_terms([
            'taxonomy'      => TaxonomyService::TAXONOMY_NAME,
            'hide_empty'    => false,
            'include'       => $realIds,
            'fields'        => 'ids',
            'cache_results' => false,
        ]);
        if (!is_array($existingIds) || '' !== $wpdb->last_error) {
            return [];
        }

        return array_values(array_diff($realIds, array_filter($existingIds, 'is_numeric')));
    }

    /**
     * Retrieve every descendant below a real folder.
     *
     * @param int $parentId Parent term ID.
     *
     * @return FolderModel[] Descendants in no guaranteed hierarchy order.
     */
    public function getDescendants(int $parentId): array
    {
        if ($parentId <= FolderModel::ROOT_ID) {
            return [];
        }

        $terms = get_terms(
            [
                'taxonomy'   => TaxonomyService::TAXONOMY_NAME,
                'hide_empty' => false,
                'child_of'   => $parentId,
            ]
        );

        if (is_wp_error($terms) || ! is_array($terms)) {
            throw new InvalidArgumentException(esc_html__('The folder hierarchy could not be loaded.', 'foldsnap'));
        }

        return $this->materializeModels($terms);
    }

    /**
     * Retrieve direct children for several parents in a single query
     *
     * Returns a map keyed by the requested parent IDs. Parents with no
     * children get an empty list. Children are sorted by position ASC,
     * then name ASC, for stable display order.
     *
     * @param int[] $parentIds Parent term IDs (0 for root)
     *
     * @return array<int, FolderModel[]>
     */
    public function getByParents(array $parentIds): array
    {
        $parentIds = array_values(array_unique(array_map(intval(...), $parentIds)));
        $parentIds = array_values(array_filter($parentIds, static fn (int $id): bool => $id >= 0));

        /** @var array<int, FolderModel[]> $result */
        $result = [];
        foreach ($parentIds as $parentId) {
            $result[$parentId] = [];
        }

        if (empty($parentIds)) {
            return $result;
        }

        // WP_Term_Query's parent__in is unreliable when combined with the
        // 'parent' arg (or its absence). Issue one targeted query per parent.
        foreach ($parentIds as $parentId) {
            $terms = get_terms(
                [
                    'taxonomy'   => TaxonomyService::TAXONOMY_NAME,
                    'hide_empty' => false,
                    'parent'     => $parentId,
                ]
            );

            if (is_wp_error($terms) || ! is_array($terms)) {
                continue;
            }

            $result[$parentId] = $this->materializeModels($terms);
        }

        foreach ($result as $parentId => $children) {
            usort(
                $children,
                static function (FolderModel $a, FolderModel $b): int {
                    $cmp = $a->getPosition() <=> $b->getPosition();
                    if (0 !== $cmp) {
                        return $cmp;
                    }
                    return strcasecmp($a->getName(), $b->getName());
                }
            );
            $result[$parentId] = $children;
        }

        return $result;
    }

    /**
     * Search folders by name (paginated, flat list).
     *
     * Uses get_terms() with `name__like` for substring matching.
     *
     * @param string $query        Search string (empty returns no results)
     * @param int    $page         1-indexed page number
     * @param int    $perPage      Items per page (clamped 1..100)
     * @param bool   $shallowFirst Order by depth before pagination.
     *
     * @return array{folders:FolderModel[], total:int, total_pages:int}
     */
    public function search(string $query, int $page = 1, int $perPage = 50, bool $shallowFirst = false): array
    {
        $trimmed = trim($query);

        $page    = max(1, $page);
        $perPage = max(1, min(100, $perPage));

        if ('' === $trimmed) {
            return [
                'folders'     => [],
                'total'       => 0,
                'total_pages' => 0,
            ];
        }

        // WordPress stores term names with HTML special characters encoded.
        $trimmed = Sanitize::str(wp_unslash(sanitize_term_field('name', wp_slash($trimmed), 0, TaxonomyService::TAXONOMY_NAME, 'db')));

        $countResult = get_terms(
            [
                'taxonomy'   => TaxonomyService::TAXONOMY_NAME,
                'hide_empty' => false,
                'name__like' => $trimmed,
                'fields'     => 'count',
            ]
        );

        $total = Sanitize::toInt($countResult);

        $terms = get_terms(
            [
                'taxonomy'   => TaxonomyService::TAXONOMY_NAME,
                'hide_empty' => false,
                'name__like' => $trimmed,
                'orderby'    => 'name',
                'order'      => 'ASC',
                'number'     => $shallowFirst ? 0 : $perPage,
                'offset'     => $shallowFirst ? 0 : ($page - 1) * $perPage,
            ]
        );

        if ($shallowFirst && is_array($terms)) {
            $terms = FolderTreeNavigator::sortByDepth($terms);
            $terms = array_slice($terms, ($page - 1) * $perPage, $perPage);
        }
        $folders = is_array($terms) ? $this->materializeModels($terms) : [];

        $totalPages = $total > 0 ? (int) ceil($total / $perPage) : 0;

        return [
            'folders'     => $folders,
            'total'       => $total,
            'total_pages' => $totalPages,
        ];
    }

    /**
     * Resolve the ancestor path (root → target) for a folder
     *
     * @param int              $folderId Target folder term ID.
     * @param FolderModel|null $root     Root snapshot shared by a read-only batch.
     *
     * @return FolderModel[]
     */
    public function getPath(int $folderId, ?FolderModel $root = null): array
    {
        return $this->navigator()->resolvePath($folderId, $root);
    }

    /**
     * Create a new folder
     *
     * @param string $name     Folder name
     * @param int    $parentId Parent term ID (0 for root)
     * @param string $color    Hex color code
     * @param int    $position Sort position
     *
     * @return FolderModel
     *
     * @throws InvalidArgumentException If name or color is invalid, or parent does not exist.
     * @throws Exception If WordPress fails to insert the term.
     */
    public function create(string $name, int $parentId = 0, string $color = '', int $position = 0): FolderModel
    {
        $color = '' !== $color ? self::validateColor($color) : '';
        $name  = self::prepareName($name);
        $name  = $this->ensureUniqueName($name, $parentId);

        return $this->insert($name, $parentId, $color, $position, false)['folder'];
    }

    /**
     * Resolve an imported path segment without adding a suffix on a conflict.
     *
     * @param string $name     Folder name.
     * @param int    $parentId Destination parent.
     *
     * @return array{folder:FolderModel,created:bool}
     */
    public function findOrCreateByName(string $name, int $parentId): array
    {
        $folder = $this->findByName($name, $parentId);
        if (null !== $folder) {
            return [
                'folder'  => $folder,
                'created' => false,
            ];
        }

        return $this->insert(self::prepareName($name), $parentId, '', 0, true);
    }

    /**
     * Insert a normalized folder name and initialize its metadata.
     *
     * @param string $name          Normalized folder name.
     * @param int    $parentId      Destination parent.
     * @param string $color         Hex color or empty.
     * @param int    $position      Sort position.
     * @param bool   $reuseExisting Whether to reuse a matching term returned by WordPress.
     *
     * @return array{folder:FolderModel,created:bool}
     */
    private function insert(string $name, int $parentId, string $color, int $position, bool $reuseExisting): array
    {

        $args = [];
        if (0 < $parentId) {
            $this->getByIdOrFail($parentId);
            $args['parent'] = $parentId;
        }

        $result = wp_insert_term($name, TaxonomyService::TAXONOMY_NAME, $args);

        if (is_wp_error($result)) {
            if ($reuseExisting && 'term_exists' === $result->get_error_code()) {
                $existingId = $result->get_error_data();
                $folder     = is_int($existingId) ? $this->getById($existingId) : null;
                if (null !== $folder && $folder->getParentId() === $parentId) {
                    return [
                        'folder'  => $folder,
                        'created' => false,
                    ];
                }
            }
            throw new Exception(esc_html($result->get_error_message()));
        }

        $termId = (int) $result['term_id'];

        // Initialize all four meta keys explicitly. The counter keys MUST exist
        // before the first bulk UPDATE on this folder; the color/position keys
        // are kept consistent for the same reason (uniform shape per term).
        add_term_meta($termId, FolderModel::META_COLOR, $color, true);
        $positionMeta = add_term_meta($termId, FolderModel::META_POSITION, (string) $position, true);
        add_term_meta($termId, FolderModel::META_SIZE, '0', true);
        add_term_meta($termId, FolderModel::META_COUNT, '0', true);
        add_term_meta($termId, FolderModel::META_DISK_FILE_COUNT, '0', true);
        add_term_meta($termId, FolderModel::META_DISK_SIZE, '0', true);

        return [
            'folder'  => $this->getByIdOrFail($termId),
            'created' => is_int($positionMeta),
        ];
    }

    /**
     * Update an existing folder. Pass null for any field to leave it unchanged.
     *
     * @param int         $termId   Term ID
     * @param string|null $name     New name, or null to keep
     * @param int|null    $parentId New parent ID, or null to keep
     * @param string|null $color    New color, or null to keep
     * @param int|null    $position New position, or null to keep
     *
     * @return FolderModel
     *
     * @throws InvalidArgumentException If term or parent does not exist, or name or color is invalid.
     * @throws Exception If WordPress fails to update the term.
     */
    public function update(
        int $termId,
        ?string $name = null,
        ?int $parentId = null,
        ?string $color = null,
        ?int $position = null
    ): FolderModel {
        $this->guardNotRoot($termId);

        $folder = $this->getByIdOrFail($termId);

        if (null !== $color) {
            $color = self::validateColor($color);
        }

        $args = [];
        if (null !== $name) {
            $name              = self::prepareName($name);
            $effectiveParentId = $parentId ?? $folder->getParentId();
            $name              = $this->ensureUniqueName($name, $effectiveParentId, $termId);
            $args['name']      = $name;
        }

        $oldParentId = $folder->getParentId();
        $isReparent  = null !== $parentId && $parentId !== $oldParentId;

        if (null !== $parentId) {
            if (0 > $parentId) {
                throw new InvalidArgumentException(
                    esc_html__('Parent folder ID must not be negative.', 'foldsnap')
                );
            }
            if (0 < $parentId) {
                $this->getByIdOrFail($parentId);
                if ($parentId === $termId || in_array($termId, FolderTreeNavigator::ancestorIds($parentId), true)) {
                    throw new InvalidArgumentException(esc_html__('A folder cannot be moved into itself or one of its descendants.', 'foldsnap'));
                }
            }
            $args['parent'] = $parentId;
        }

        $subtreeSize          = $isReparent ? $folder->getTotalSize() : 0;
        $subtreeCount         = $isReparent ? $folder->getTotalMediaCount() : 0;
        $subtreeDiskFileCount = $isReparent ? $folder->getTotalDiskFileCount() : 0;
        $subtreeDiskSize      = $isReparent ? $folder->getTotalDiskSize() : 0;

        if (count($args) > 0) {
            $result = wp_update_term($termId, TaxonomyService::TAXONOMY_NAME, $args);

            if (is_wp_error($result)) {
                throw new Exception(esc_html($result->get_error_message()));
            }
        }

        if (null !== $color) {
            update_term_meta($termId, FolderModel::META_COLOR, $color);
        }

        if (null !== $position) {
            update_term_meta($termId, FolderModel::META_POSITION, (string) $position);
        }

        if (
            $isReparent && (
            $subtreeSize > 0
            || $subtreeCount > 0
            || $subtreeDiskFileCount > 0
            || $subtreeDiskSize > 0
            )
        ) {
            $oldChain = $oldParentId > 0 ? FolderTreeNavigator::ancestorIds($oldParentId) : [];
            $this->counters->applyChainDelta(
                $oldChain,
                -$subtreeSize,
                -$subtreeCount,
                -$subtreeDiskFileCount,
                -$subtreeDiskSize
            );

            $newChain = ($parentId ?? 0) > 0 ? FolderTreeNavigator::ancestorIds((int) $parentId) : [];
            $this->counters->applyChainDelta(
                $newChain,
                $subtreeSize,
                $subtreeCount,
                $subtreeDiskFileCount,
                $subtreeDiskSize
            );
        }

        return $this->getByIdOrFail($termId);
    }

    /**
     * Reject invalid folder colors before any mutation is persisted.
     *
     * @param string $color Requested color.
     *
     * @return string
     *
     * @throws InvalidArgumentException If the color is invalid.
     */
    private static function validateColor(string $color): string
    {
        $sanitized = Sanitize::hexColor($color);
        if ('' === $sanitized) {
            throw new InvalidArgumentException(esc_html(sprintf('Invalid hex color: %s', $color)));
        }

        return $sanitized;
    }

    /**
     * Move one folder to another sibling's display position.
     *
     * Every sibling receives a normalized sequential position so ordering
     * remains deterministic after repeated drag operations.
     *
     * @param int    $termId       Folder to move.
     * @param int    $targetTermId Sibling used as the insertion reference.
     * @param string $position     Insert before or after the target sibling.
     *
     * @return FolderModel Updated folder.
     *
     * @throws InvalidArgumentException If either folder is missing, Root, or not a sibling.
     */
    public function reorder(int $termId, int $targetTermId, string $position = 'before'): FolderModel
    {
        $this->guardNotRoot($termId);
        $this->guardNotRoot($targetTermId);

        $folder = $this->getByIdOrFail($termId);
        $target = $this->getByIdOrFail($targetTermId);
        if ($folder->getParentId() !== $target->getParentId()) {
            throw new InvalidArgumentException(
                esc_html__('Folders must share a parent to be reordered.', 'foldsnap')
            );
        }

        $parentId = $folder->getParentId();
        $siblings = $this->getByParents([$parentId])[$parentId] ?? [];
        $ids      = array_map(static fn (FolderModel $sibling): int => $sibling->getId(), $siblings);
        $from     = array_search($termId, $ids, true);
        $to       = array_search($targetTermId, $ids, true);
        if (false === $from || false === $to) {
            throw new InvalidArgumentException(
                esc_html__('Folder order could not be resolved.', 'foldsnap')
            );
        }

        if (! in_array($position, ['before', 'after'], true)) {
            throw new InvalidArgumentException(esc_html__('Invalid folder insertion position.', 'foldsnap'));
        }
        if ($termId === $targetTermId) {
            return $folder;
        }
        array_splice($ids, (int) $from, 1);
        $targetIndex = array_search($targetTermId, $ids, true);
        if (false === $targetIndex) {
            throw new InvalidArgumentException(esc_html__('Folder order could not be resolved.', 'foldsnap'));
        }
        $insertIndex = (int) $targetIndex + ('after' === $position ? 1 : 0);
        array_splice($ids, $insertIndex, 0, [$termId]);

        foreach ($ids as $position => $id) {
            update_term_meta($id, FolderModel::META_POSITION, (string) $position);
        }

        return $this->getByIdOrFail($termId);
    }

    /**
     * Delete a folder
     *
     * Media items assigned to this folder will automatically lose
     * the term relationship and return to root.
     *
     * @param int $termId Term ID to delete
     *
     * @return bool True if deleted successfully
     *
     * @throws InvalidArgumentException If term does not exist.
     */
    public function delete(int $termId): bool
    {
        $this->guardNotRoot($termId);

        $folder = $this->getByIdOrFail($termId);

        // Snapshot the data needed for delta math before the term is gone.
        // - direct counters of $termId (its direct media will end up in Root,
        //   so the ancestor chain loses these)
        // - parent ancestor chain EXCLUDING $termId (its sub-folders get
        //   promoted to grandparent; their subtrees were already aggregated
        //   into the ancestors, so no delta is needed for sub-folder moves)
        $directCount         = $folder->getMediaCount();
        $directSize          = 0;
        $directDiskFileCount = 0;
        $directDiskSize      = 0;
        if ($directCount > 0) {
            $directMetrics       = Database::getDirectStorageMetricsForFolders([$termId], TaxonomyService::TAXONOMY_NAME);
            $directSize          = $directMetrics[$termId]['original_size'] ?? 0;
            $directDiskFileCount = $directMetrics[$termId]['disk_file_count'] ?? 0;
            $directDiskSize      = $directMetrics[$termId]['disk_size'] ?? 0;
        }

        $parentId       = $folder->getParentId();
        $ancestorsAbove = $parentId > 0 ? FolderTreeNavigator::ancestorIds($parentId) : [];

        $result = wp_delete_term($termId, TaxonomyService::TAXONOMY_NAME);

        if (true === $result) {
            $this->counters->applyChainDelta(
                $ancestorsAbove,
                -$directSize,
                -$directCount,
                -$directDiskFileCount,
                -$directDiskSize
            );
            $this->counters->invalidateUnassignedCache();
        }

        return true === $result;
    }

    /**
     * Get a folder by ID or throw if not found
     *
     * @param int $termId Term ID
     *
     * @return FolderModel
     *
     * @throws InvalidArgumentException If term does not exist.
     */
    private function getByIdOrFail(int $termId): FolderModel
    {
        $model = $this->getById($termId);

        if (null === $model) {
            throw new InvalidArgumentException(
                esc_html(sprintf('Folder with ID %d does not exist.', $termId))
            );
        }

        return $model;
    }

    /**
     * Throws if $termId is the virtual Root sentinel (0).
     *
     * @param int $termId Term ID being mutated.
     *
     * @return void
     *
     * @throws InvalidArgumentException If $termId is the Root sentinel.
     */
    private function guardNotRoot(int $termId): void
    {
        if (FolderModel::ROOT_ID === $termId) {
            throw new InvalidArgumentException(
                esc_html__('Root folder cannot be modified.', 'foldsnap')
            );
        }
    }

    /**
     * Apply folder-specific name limits after standard text cleanup.
     *
     * @param string $name Requested folder name.
     *
     * @return string
     */
    private static function prepareName(string $name): string
    {
        $name = sanitize_text_field($name);
        $name = Sanitize::str(ltrim($name, '=+@|'), Sanitize::STRIP_TRIM);
        $name = mb_substr($name, 0, 200);
        if ('' === $name) {
            throw new InvalidArgumentException(esc_html__('Folder name cannot be empty.', 'foldsnap'));
        }
        return $name;
    }

    /**
     * Ensure a folder name is unique among siblings
     *
     * Queries only for the exact name and "name (N)" variants via LIKE,
     * then finds the highest existing suffix and returns the next number.
     * For example, if "Photos" and "Photos (3)" exist, returns "Photos (4)".
     *
     * @param string $name      Sanitized folder name
     * @param int    $parentId  Parent term ID (0 for root)
     * @param int    $excludeId Term ID to exclude from check (for updates)
     *
     * @return string Unique name
     */
    private function ensureUniqueName(string $name, int $parentId, int $excludeId = 0): string
    {
        $matches = Database::getSiblingNameMatches(
            TaxonomyService::TAXONOMY_NAME,
            Sanitize::str(wp_unslash(sanitize_term_field('name', wp_slash($name), 0, TaxonomyService::TAXONOMY_NAME, 'db'))),
            $parentId,
            $excludeId
        );

        if (empty($matches)) {
            return $name;
        }

        $matches = array_map(static fn (string $match): string => wp_specialchars_decode($match, ENT_QUOTES), $matches);

        $nameLower     = mb_strtolower($name);
        $exactConflict = false;

        foreach ($matches as $match) {
            if (mb_strtolower($match) === $nameLower) {
                $exactConflict = true;
                break;
            }
        }

        if (! $exactConflict) {
            return $name;
        }

        $maxSuffix = 1;
        $pattern   = '/^' . preg_quote($name, '/') . ' \((\d+)\)$/i';

        foreach ($matches as $match) {
            if (1 === preg_match($pattern, $match, $m)) {
                $maxSuffix = max($maxSuffix, (int) $m[1]);
            }
        }

        return sprintf('%s (%d)', $name, $maxSuffix + 1);
    }
}
