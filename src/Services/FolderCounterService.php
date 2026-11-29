<?php

/**
 * Folder counter math and Root global counters.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Services;

use FoldSnap\Models\FolderModel;
use FoldSnap\Models\RootCountersModel;

class FolderCounterService
{
    private const CACHE_ROOT_MEDIA_COUNT = 'root_media_count';
    private const CACHE_GROUP            = 'foldsnap';


    /**
     * Apply a storage metric delta to every term in an ancestor chain.
     *
     * @param int[] $termIds            Term IDs.
     * @param int   $sizeDelta          Signed original-byte delta.
     * @param int   $countDelta         Signed attachment-count delta.
     * @param int   $diskFileCountDelta Signed physical-file delta.
     * @param int   $diskSizeDelta      Signed physical-byte delta.
     *
     * @return void
     */
    public function applyChainDelta(
        array $termIds,
        int $sizeDelta,
        int $countDelta,
        int $diskFileCountDelta = 0,
        int $diskSizeDelta = 0
    ): void {
        if (empty($termIds)) {
            return;
        }

        $deltas = [
            FolderModel::META_SIZE            => $sizeDelta,
            FolderModel::META_COUNT           => $countDelta,
            FolderModel::META_DISK_FILE_COUNT => $diskFileCountDelta,
            FolderModel::META_DISK_SIZE       => $diskSizeDelta,
        ];
        foreach ($deltas as $metaKey => $delta) {
            if (0 !== $delta) {
                Database::bulkAdjustTermMeta($termIds, $metaKey, $delta);
            }
        }
    }

    /**
     * Atomically adjust every global Root metric in one option row.
     *
     * @param int $sizeDelta          Signed original-byte delta.
     * @param int $countDelta         Signed attachment-count delta.
     * @param int $diskFileCountDelta Signed physical-file delta.
     * @param int $diskSizeDelta      Signed physical-byte delta.
     *
     * @return void
     */
    public function adjustRoot(
        int $sizeDelta,
        int $countDelta,
        int $diskFileCountDelta = 0,
        int $diskSizeDelta = 0
    ): void {
        RootCountersModel::getInstance()->adjust(
            $countDelta,
            $sizeDelta,
            $diskFileCountDelta,
            $diskSizeDelta
        );
        $this->invalidateUnassignedCache();
    }

    /**
     * Replace every global Root metric with an absolute value.
     *
     * @param int $totalSize          Original bytes.
     * @param int $totalCount         Attachment count.
     * @param int $totalDiskFileCount Physical file count.
     * @param int $totalDiskSize      Physical bytes.
     *
     * @return void
     */
    public function setRoot(
        int $totalSize,
        int $totalCount,
        int $totalDiskFileCount = 0,
        int $totalDiskSize = 0
    ): void {
        RootCountersModel::getInstance()->setTotals(
            $totalCount,
            $totalSize,
            $totalDiskFileCount,
            $totalDiskSize
        );
        $this->invalidateUnassignedCache();
    }

    /**
     * Invalidate cached direct Root metrics.
     *
     * @return void
     */
    public function invalidateUnassignedCache(): void
    {
        wp_cache_delete(self::CACHE_ROOT_MEDIA_COUNT, self::CACHE_GROUP);
    }

    /**
     * Read or populate the cached count of unassigned attachments.
     *
     * @return int Number of unassigned attachments.
     */
    public function getUnassignedCount(): int
    {
        $cached = wp_cache_get(self::CACHE_ROOT_MEDIA_COUNT, self::CACHE_GROUP);
        if (is_int($cached)) {
            return $cached;
        }
        $count = Database::countUnassignedMedia(TaxonomyService::TAXONOMY_NAME, TaxonomyService::POST_TYPE);
        wp_cache_set(self::CACHE_ROOT_MEDIA_COUNT, $count, self::CACHE_GROUP);
        return $count;
    }

    /**
     * Read the total size of original attachment files for this site.
     *
     * @return int Global original bytes.
     */
    public function getGlobalSize(): int
    {
        return $this->getRootCounters()->getOriginalSize();
    }

    /**
     * Read the site's total attachment count.
     *
     * @return int Global attachment count.
     */
    public function getGlobalCount(): int
    {
        return $this->getRootCounters()->getMediaCount();
    }

    /**
     * Read the number of physical attachment files on disk.
     *
     * @return int Global physical file count.
     */
    public function getGlobalDiskFileCount(): int
    {
        return $this->getRootCounters()->getDiskFileCount();
    }

    /**
     * Read the total disk usage of the site's attachment files.
     *
     * @return int Global physical disk usage.
     */
    public function getGlobalDiskSize(): int
    {
        return $this->getRootCounters()->getDiskSize();
    }

    /**
     * Read the single grouped Root option.
     *
     * @return RootCountersModel
     */
    private function getRootCounters(): RootCountersModel
    {
        return RootCountersModel::getInstance();
    }
}
