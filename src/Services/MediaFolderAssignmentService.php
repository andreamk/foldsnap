<?php

/**
 * Media ↔ folder assignment.
 *
 * Owns every code path that changes which folder an attachment lives in:
 * assigning to a folder, removing from a folder, and the "assign to Root"
 * shortcut that strips every folder term from a media. Each operation
 * keeps the ancestor-chain counters and the cached unassigned counters
 * coherent through FolderCounterService.
 *
 * Extracted from FolderRepository so the repository can stay a focused
 * CRUD surface.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Services;

use FoldSnap\Models\FolderModel;
use FoldSnap\Utils\Sanitize;
use InvalidArgumentException;
use RuntimeException;
use WP_Term;

class MediaFolderAssignmentService
{
    /**
     * Connect attachment folder assignments to counter updates.
     *
     * @param FolderRepository     $repository Used to validate folder IDs.
     * @param FolderCounterService $counters   Chain-delta + Root cache writer.
     */
    public function __construct(
        private readonly FolderRepository $repository,
        private readonly FolderCounterService $counters
    ) {
    }

    /**
     * Assign media items to a folder.
     *
     * Replaces any existing folder assignment for each media item.
     * Assigning to Root is semantically "unassign from any folder" — Root
     * has no backing term, so the media surface as unassigned.
     *
     * @param int   $folderId Folder term ID
     * @param int[] $mediaIds Array of attachment post IDs
     *
     * @return int[] Folder IDs the media were previously assigned to,
     *               deduped, with $folderId itself removed.
     *
     * @throws InvalidArgumentException If folder does not exist.
     * @throws RuntimeException If an attachment's folder assignment could not be saved.
     */
    public function assign(int $folderId, array $mediaIds): array
    {
        if (FolderModel::ROOT_ID === $folderId) {
            return $this->unassign($mediaIds);
        }

        if (null === $this->repository->getById($folderId)) {
            throw new InvalidArgumentException(
                esc_html(sprintf('Folder with ID %d does not exist.', $folderId))
            );
        }

        $this->validateAttachmentIds($mediaIds);

        if (empty($mediaIds)) {
            return [];
        }

        $previous = $this->currentFolderByMedia($mediaIds);
        foreach (array_keys($previous) as $mediaId) {
            wp_set_object_terms($mediaId, $folderId, TaxonomyService::TAXONOMY_NAME, false);
        }
        // Core can return a term ID even when writing the relationship failed.
        $actual         = $this->currentFolderByMedia($mediaIds);
        $origins        = array_diff_assoc($previous, $actual);
        $destinations   = array_diff_assoc($actual, $previous);
        $metricsByMedia = Database::getMediaStorageMetrics(array_keys($origins));

        // Force an immediate count update — wp_set_object_terms only updates
        // counts via deferred recount. Without this, downstream reads of
        // term_taxonomy.count within the same request return stale values.
        $idsToRecount = array_values(array_unique(array_filter(
            array_merge([$folderId], $previous, $actual),
            static fn (int $id): bool => $id > 0
        )));
        if (! empty($idsToRecount)) {
            wp_update_term_count_now($idsToRecount, TaxonomyService::TAXONOMY_NAME);
            clean_term_cache($idsToRecount, TaxonomyService::TAXONOMY_NAME);
        }

        foreach ([[$origins, -1], [$destinations, 1]] as [$folders, $sign]) {
            foreach ($this->aggregateFolderDeltas($folders, $metricsByMedia) as $id => $delta) {
                $this->counters->applyChainDelta(
                    FolderTreeNavigator::ancestorIds($id),
                    $sign * $delta['original_size'],
                    $sign * $delta['count'],
                    $sign * $delta['disk_file_count'],
                    $sign * $delta['disk_size']
                );
            }
        }

        $this->counters->invalidateUnassignedCache();
        if ([] !== array_diff($actual, [$folderId])) {
            throw new RuntimeException(esc_html__('Some media could not be assigned to the folder.', 'foldsnap'));
        }

        return array_values(array_unique(array_filter(
            $origins,
            static fn (int $id): bool => $id > 0 && $id !== $folderId
        )));
    }

    /**
     * Strip every folder term from the given media items.
     *
     * @param int[] $mediaIds Attachment IDs.
     *
     * @return int[] Folder IDs the media were previously assigned to.
     *
     * @throws InvalidArgumentException If any ID is not a valid attachment.
     */
    public function unassign(array $mediaIds): array
    {
        $this->validateAttachmentIds($mediaIds);

        if (empty($mediaIds)) {
            return [];
        }

        // Read current folder per media for delta math.
        $currentFolderByMedia = $this->currentFolderByMedia($mediaIds);

        $metricsByMedia = Database::getMediaStorageMetrics(array_keys($currentFolderByMedia));

        $deltaByOrigin = $this->aggregateFolderDeltas($currentFolderByMedia, $metricsByMedia);

        $previousFolderIds = [];
        foreach ($mediaIds as $mediaId) {
            $previousFolderIds[] = $currentFolderByMedia[(int) $mediaId];
            // Clearing all terms by passing an empty array.
            wp_set_object_terms($mediaId, [], TaxonomyService::TAXONOMY_NAME, false);
        }

        $previousFolderIds = array_values(array_unique(array_filter(
            $previousFolderIds,
            static fn (int $id): bool => $id > 0
        )));

        if (! empty($previousFolderIds)) {
            wp_update_term_count_now($previousFolderIds, TaxonomyService::TAXONOMY_NAME);
            clean_term_cache($previousFolderIds, TaxonomyService::TAXONOMY_NAME);
        }

        // Subtract from each origin's ancestor chain. Root global counters are
        // invariant — the media is still on the site, just unassigned.
        foreach ($deltaByOrigin as $originId => $delta) {
            $chain = FolderTreeNavigator::ancestorIds($originId);
            $this->counters->applyChainDelta(
                $chain,
                -$delta['original_size'],
                -$delta['count'],
                -$delta['disk_file_count'],
                -$delta['disk_size']
            );
        }

        $this->counters->invalidateUnassignedCache();

        return $previousFolderIds;
    }

    /**
     * Remove media items from a folder
     *
     * @param int   $folderId Folder term ID
     * @param int[] $mediaIds Array of attachment post IDs
     *
     * @return void
     *
     * @throws InvalidArgumentException If folder does not exist.
     */
    public function remove(int $folderId, array $mediaIds): void
    {
        if (FolderModel::ROOT_ID === $folderId) {
            throw new InvalidArgumentException(
                esc_html__('Root folder cannot be modified.', 'foldsnap')
            );
        }

        if (null === $this->repository->getById($folderId)) {
            throw new InvalidArgumentException(
                esc_html(sprintf('Folder with ID %d does not exist.', $folderId))
            );
        }

        // Only media currently assigned to $folderId contribute to the delta;
        // wp_remove_object_terms is a no-op for the rest, but we want exact
        // counts.
        $currentFolderByMedia = $this->currentFolderByMedia($mediaIds);
        $assigned             = [];
        foreach ($currentFolderByMedia as $mediaId => $currentFolderId) {
            if ($currentFolderId === $folderId) {
                $assigned[] = $mediaId;
            }
        }

        foreach ($mediaIds as $mediaId) {
            wp_remove_object_terms($mediaId, $folderId, TaxonomyService::TAXONOMY_NAME);
        }

        wp_update_term_count_now([$folderId], TaxonomyService::TAXONOMY_NAME);
        clean_term_cache([$folderId], TaxonomyService::TAXONOMY_NAME);

        if (! empty($assigned)) {
            $metricsByMedia = Database::getMediaStorageMetrics($assigned);
            $totals         = $this->sumMetrics($metricsByMedia);

            $chain = FolderTreeNavigator::ancestorIds($folderId);
            $this->counters->applyChainDelta(
                $chain,
                -$totals['original_size'],
                -count($assigned),
                -$totals['disk_file_count'],
                -$totals['disk_size']
            );
        }

        // Root global counters are invariant: the media is now unassigned (in
        // Root direct), but still inside the site total.
        $this->counters->invalidateUnassignedCache();
    }

    /**
     * Validate that all IDs are attachment post IDs
     *
     * Uses a single bulk query to verify all IDs at once.
     *
     * @param int[] $mediaIds Array of post IDs to validate
     *
     * @return void
     *
     * @throws InvalidArgumentException If any ID is not a valid attachment.
     */
    private function validateAttachmentIds(array $mediaIds): void
    {
        if (empty($mediaIds)) {
            return;
        }

        $mediaIds = array_map(intval(...), $mediaIds);
        $mediaIds = array_values(
            array_filter(
                $mediaIds,
                static fn(int $id): bool => $id > 0
            )
        );

        if (empty($mediaIds)) {
            throw new InvalidArgumentException(
                esc_html__('No valid media IDs provided.', 'foldsnap')
            );
        }

        /** @var int[] $validIds */
        $validIds = get_posts(
            [
                'post__in'       => $mediaIds,
                'post_type'      => TaxonomyService::POST_TYPE,
                'post_status'    => 'any',
                'posts_per_page' => count($mediaIds),
                'fields'         => 'ids',
                'no_found_rows'  => true,
            ]
        );

        $invalidIds = array_diff($mediaIds, $validIds);

        if (! empty($invalidIds)) {
            throw new InvalidArgumentException(
                esc_html(
                    sprintf(
                        'Invalid attachment IDs: %s',
                        implode(', ', $invalidIds)
                    )
                )
            );
        }
    }

    /**
     * Resolve the current folder term ID for each media in a single query.
     *
     * `wp_get_object_terms` accepts an array of object IDs and returns every
     * (object, term) pair via `'all_with_object_id'`, so we get the full map
     * without an N+1 loop.
     *
     * Each media gets at most one folder; if multiple terms come back for
     * the same media (defensive guard against external code or direct SQL
     * that violated the single-folder-per-media invariant) the first one
     * wins, matching the previous single-fetch behaviour.
     *
     * @param int[] $mediaIds Attachment IDs (already validated as positive).
     *
     * @return array<int,int> Map of media ID => folder term ID (0 = unassigned).
     */
    private function currentFolderByMedia(array $mediaIds): array
    {
        /** @var array<int,int> $byMedia */
        $byMedia = [];
        foreach ($mediaIds as $mediaId) {
            $byMedia[(int) $mediaId] = 0;
        }

        if (empty($byMedia)) {
            return [];
        }

        $terms = wp_get_object_terms(
            array_keys($byMedia),
            TaxonomyService::TAXONOMY_NAME,
            ['fields' => 'all_with_object_id']
        );

        if (! is_array($terms)) {
            return $byMedia;
        }

        foreach ($terms as $term) {
            if (! ($term instanceof WP_Term)) {
                continue;
            }
            // `object_id` is dynamically attached by 'all_with_object_id'; not
            // declared on WP_Term so PHPStan sees it as mixed.
            $mediaId = Sanitize::toInt($term->object_id ?? null);
            if ($mediaId <= 0 || ! isset($byMedia[$mediaId])) {
                continue;
            }
            // First term wins; defensive against duplicates from external
            // code that violated the single-folder-per-media invariant.
            if (0 === $byMedia[$mediaId]) {
                $byMedia[$mediaId] = (int) $term->term_id;
            }
        }

        return $byMedia;
    }

    /**
     * Aggregate storage metrics per real folder for a batch of moves.
     *
     * @param array<int,int>                                                        $folderByMedia  Media => folder.
     * @param array<int,array{original_size:int,disk_file_count:int,disk_size:int}> $metricsByMedia Media metrics.
     *
     * @return array<int,array{count:int,original_size:int,disk_file_count:int,disk_size:int}>
     */
    private function aggregateFolderDeltas(array $folderByMedia, array $metricsByMedia): array
    {
        /** @var array<int,array{count:int,original_size:int,disk_file_count:int,disk_size:int}> $deltaByOrigin */
        $deltaByOrigin = [];

        foreach ($folderByMedia as $mediaId => $originId) {
            if ($originId <= 0) {
                continue;
            }
            $deltaByOrigin[$originId] ??= [
                'count'           => 0,
                'original_size'   => 0,
                'disk_file_count' => 0,
                'disk_size'       => 0,
            ];
            $metrics                    = $metricsByMedia[$mediaId];
            ++$deltaByOrigin[$originId]['count'];
            $deltaByOrigin[$originId]['original_size']   += $metrics['original_size'];
            $deltaByOrigin[$originId]['disk_file_count'] += $metrics['disk_file_count'];
            $deltaByOrigin[$originId]['disk_size']       += $metrics['disk_size'];
        }

        return $deltaByOrigin;
    }

    /**
     * Sum the original and derived file metrics for the selected attachments.
     *
     * @param array<int,array{original_size:int,disk_file_count:int,disk_size:int}> $metricsByMedia Metrics by attachment.
     *
     * @return array{original_size:int,disk_file_count:int,disk_size:int}
     */
    private function sumMetrics(array $metricsByMedia): array
    {
        $totals = [
            'original_size'   => 0,
            'disk_file_count' => 0,
            'disk_size'       => 0,
        ];
        foreach ($metricsByMedia as $metrics) {
            $totals['original_size']   += $metrics['original_size'];
            $totals['disk_file_count'] += $metrics['disk_file_count'];
            $totals['disk_size']       += $metrics['disk_size'];
        }
        return $totals;
    }
}
