<?php

/**
 * Bottom-up chunked recalculate of folder counters
 *
 * Safety net + first-boot initialisation for the incremental counter
 * system. Builds a persistent LIFO stack of folder IDs in BFS top-down
 * order: popping it yields a leaves-first post-order walk, so by the time
 * we update a folder its children's totals are already fresh.
 *
 * State for in-progress recalculations is stored in a single option
 * (`foldsnap_opt_recalc_stack`). When the stack drains, the global Root
 * counters are written and the option is cleared.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Services;

use FoldSnap\Models\FolderModel;
use FoldSnap\Models\RootCountersModel;
use FoldSnap\Utils\Sanitize;

class CountersRecalculator
{
    /** @var string Option key holding the pending LIFO stack of folder IDs */
    public const OPT_STACK = 'foldsnap_opt_recalc_stack';

    /** @var string Option key set once the first-boot recalculate has completed */
    public const OPT_INITIALIZED = 'foldsnap_opt_counters_initialized';

    /** @var string Completion time of the most recent full recalculation. */
    public const OPT_LAST_SYNC = 'foldsnap_opt_last_sync';

    /** @var string Cursor used by attachment storage snapshot backfill */
    public const OPT_STORAGE_CURSOR = 'foldsnap_opt_storage_cursor';

    /** @var string Flag set once attachment storage snapshots are populated */
    public const OPT_STORAGE_INITIALIZED = 'foldsnap_opt_storage_initialized';

    /** @var string Cron action name used by the chunk scheduler */
    public const CRON_ACTION = 'foldsnap_recalc_chunk';

    /** @var string Configurable resync action; retains its legacy hook name. */
    public const RECURRING_CRON_ACTION = 'foldsnap_recalc_weekly';

    /** @var int Default record limit per phase of a chunk */
    public const DEFAULT_LIMIT = 100;

    /**
     * Connect the counter rebuild to its folder and storage services.
     *
     * @param FolderCounterService $counters Root counter writer (handles cache invalidation).
     */
    public function __construct(
        private readonly FolderCounterService $counters
    ) {
    }

    /**
     * Present the last completed rebuild in the site's timezone and number format.
     *
     * @return array{mediaCount:string,lastSync:string}
     */
    public static function getStatusForDisplay(): array
    {
        $timestamp = Sanitize::toInt(get_option(self::OPT_LAST_SYNC));
        $format    = Sanitize::str(get_option('date_format')) . ' ' . Sanitize::str(get_option('time_format'));
        $lastSync  = $timestamp > 0 ? wp_date($format, $timestamp) : false;
        return [
            'mediaCount' => number_format_i18n(RootCountersModel::getInstance()->getMediaCount()),
            'lastSync'   => false === $lastSync ? __('Not recorded yet', 'foldsnap') : $lastSync,
        ];
    }

    /**
     * Backfill attachment storage snapshots before rebuilding folder counters.
     * The returned counts refer to the phase that reported progress.
     *
     * @param int $limit Maximum records to process per phase (clamped 1..1000).
     *
     * @return array{processed:int,remaining:int,done:bool}
     */
    public function processChunk(int $limit = self::DEFAULT_LIMIT): array
    {
        $limit = max(1, min(1000, $limit));

        $storage = $this->backfillStorageMetrics($limit);
        if (! $storage['done']) {
            return $storage;
        }

        $stack = $this->loadStack();

        if (empty($stack)) {
            $this->finalizeRoot();
            delete_option(self::OPT_STACK);
            update_option(self::OPT_INITIALIZED, '1', false);
            update_option(self::OPT_LAST_SYNC, time(), false);

            return [
                'processed' => 0,
                'remaining' => 0,
                'done'      => true,
            ];
        }

        $batch = [];
        for ($i = 0; $i < $limit && ! empty($stack); $i++) {
            $batch[] = (int) array_pop($stack);
        }

        if (empty($batch)) {
            update_option(self::OPT_STACK, $stack, false);
            return [
                'processed' => 0,
                'remaining' => count($stack),
                'done'      => false,
            ];
        }

        // Repair missing-post relations regardless of how deletion happened.
        // Counter rebuilding stays in this existing resync, not live mutations.
        Database::repairFolderRelationships($batch, TaxonomyService::TAXONOMY_NAME);
        Database::deduplicateCounterMetrics($batch, 'term');

        // Direct counts/sizes can be read once for the whole batch — they
        // don't depend on previous iterations.
        $directMetrics = Database::getDirectStorageMetricsForFolders($batch, TaxonomyService::TAXONOMY_NAME);
        $directCounts  = Database::getDirectCountsForFolders($batch, TaxonomyService::TAXONOMY_NAME);

        // Children totals MUST be read per-folder right before its update:
        // a chunk can contain a parent and one of its descendants, and the
        // descendant must be written first (LIFO order takes care of that)
        // so the parent reads fresh values.
        foreach ($batch as $folderId) {
            $childrenTotals = Database::getChildrenTotalsForFolders([$folderId], TaxonomyService::TAXONOMY_NAME);

            $totalSize          = ($directMetrics[$folderId]['original_size'] ?? 0) + ($childrenTotals[$folderId]['size'] ?? 0);
            $totalCount         = ($directCounts[$folderId] ?? 0) + ($childrenTotals[$folderId]['count'] ?? 0);
            $totalDiskFileCount = ($directMetrics[$folderId]['disk_file_count'] ?? 0) + ($childrenTotals[$folderId]['disk_file_count'] ?? 0);
            $totalDiskSize      = ($directMetrics[$folderId]['disk_size'] ?? 0) + ($childrenTotals[$folderId]['disk_size'] ?? 0);

            update_term_meta($folderId, FolderModel::META_SIZE, (string) $totalSize);
            update_term_meta($folderId, FolderModel::META_COUNT, (string) $totalCount);
            update_term_meta($folderId, FolderModel::META_DISK_FILE_COUNT, (string) $totalDiskFileCount);
            update_term_meta($folderId, FolderModel::META_DISK_SIZE, (string) $totalDiskSize);
        }

        $remaining = count($stack);
        if ($remaining > 0) {
            update_option(self::OPT_STACK, $stack, false);
        } else {
            // Drain pass: the next call will compute Root and finalize.
            update_option(self::OPT_STACK, [], false);
        }

        return [
            'processed' => count($batch),
            'remaining' => $remaining,
            'done'      => false,
        ];
    }

    /**
     * Refresh all persisted attachment storage metrics before aggregation.
     *
     * @param int $limit Attachment rows per chunk.
     *
     * @return array{processed:int,remaining:int,done:bool}
     */
    private function backfillStorageMetrics(int $limit): array
    {
        if (Sanitize::toBool(get_option(self::OPT_STORAGE_INITIALIZED))) {
            return [
                'processed' => 0,
                'remaining' => 0,
                'done'      => true,
            ];
        }

        $cursor = Sanitize::toInt(get_option(self::OPT_STORAGE_CURSOR, 0));
        $result = Database::backfillAttachmentStorageMetrics(
            $cursor,
            $limit,
            TaxonomyService::POST_TYPE
        );

        if ($result['done']) {
            delete_option(self::OPT_STORAGE_CURSOR);
            update_option(self::OPT_STORAGE_INITIALIZED, '1', false);
        } else {
            update_option(self::OPT_STORAGE_CURSOR, $result['last_id'], false);
        }

        return [
            'processed' => $result['processed'],
            'remaining' => $result['remaining'],
            'done'      => $result['done'],
        ];
    }

    /**
     * Reset and rebuild the folder stack (forces a fresh recalculate).
     *
     * Used by manual and recurring rebuilds to recover from drift in both
     * attachment snapshots and folder aggregates.
     *
     * @return void
     */
    public function reset(): void
    {
        delete_option(self::OPT_STACK);
        delete_option(self::OPT_INITIALIZED);
        delete_option(self::OPT_STORAGE_CURSOR);
        delete_option(self::OPT_STORAGE_INITIALIZED);
    }

    /**
     * Read the pending stack, building it on first run
     *
     * @return int[] Stack of folder IDs (top of stack = end of array).
     */
    private function loadStack(): array
    {
        $raw = get_option(self::OPT_STACK, null);

        if (is_array($raw)) {
            $ints = [];
            foreach ($raw as $val) {
                $id = Sanitize::toInt($val);
                if ($id > 0) {
                    $ints[] = $id;
                }
            }
            return $ints;
        }

        $stack = $this->buildStack();

        // Initialize meta keys for every folder we just discovered so the
        // first bulk UPDATE that the live system fires has rows to update.
        Database::ensureFolderCountersInitialized($stack, TaxonomyService::TAXONOMY_NAME);

        update_option(self::OPT_STACK, $stack, false);

        return $stack;
    }

    /**
     * Build the stack via BFS top-down from parent=0
     *
     * Produces an array ordered by depth (top-level first, leaves last).
     * Used as a LIFO stack: array_pop yields leaves first, which is the
     * post-order traversal required for bottom-up aggregation.
     *
     * @return int[]
     */
    private function buildStack(): array
    {
        $stack        = [];
        $currentLevel = [0];

        for ($depth = 0; $depth < 64; $depth++) {
            $children = Database::getChildTermIdsForParents($currentLevel, TaxonomyService::TAXONOMY_NAME);

            if (empty($children)) {
                break;
            }

            foreach ($children as $tid) {
                $stack[] = $tid;
            }

            $currentLevel = $children;
        }

        return $stack;
    }

    /**
     * Compute and persist the global Root counters
     *
     * Root = direct_unassigned + Σ total(top-level folders). The site-wide
     * sums already include every attachment (assigned or not), so they ARE
     * the Root totals — no per-top-level read needed.
     *
     * @return void
     */
    private function finalizeRoot(): void
    {
        $totalSize          = Database::getGlobalTotalSize(TaxonomyService::POST_TYPE);
        $totalCount         = Database::getGlobalMediaCount(TaxonomyService::POST_TYPE);
        $totalDiskFileCount = Database::getGlobalDiskFileCount(TaxonomyService::POST_TYPE);
        $totalDiskSize      = Database::getGlobalDiskSize(TaxonomyService::POST_TYPE);

        $this->counters->setRoot($totalSize, $totalCount, $totalDiskFileCount, $totalDiskSize);
    }
}
