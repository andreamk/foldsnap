<?php

/**
 * Database queries for folder operations
 *
 * Encapsulates batched aggregates, repairs and atomic writes not provided
 * by the WordPress APIs. Reads need current values during mutations and
 * resync; writes invalidate the affected caches. The unassigned count is
 * cached by FolderCounterService.
 *
 * Queries use $wpdb->prepare(), %i identifiers and inline placeholder
 * construction so PHPCS can inspect their SQL. Suppressions cover only
 * the specific direct-query warnings or documented scanner limitations.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Services;

use FoldSnap\Models\FolderModel;
use FoldSnap\Utils\Sanitize;
use RuntimeException;

class Database
{
    public const ATTACHMENT_FILESIZE_META = AttachmentStorageService::META_ORIGINAL_SIZE;

    /**
     * Read a JSON object backed by one WordPress option.
     *
     * @param string $optionName Option name.
     *
     * @return array<string,mixed>|null Null when missing or malformed.
     */
    public static function getJsonOption(string $optionName): ?array
    {
        $value = get_option($optionName, null);
        if (! is_string($value)) {
            return null;
        }
        $decoded = json_decode($value, true);
        return is_array($decoded) ? self::stringKeyMap($decoded) : null;
    }

    /**
     * Persist a complete JSON object without autoloading its option.
     *
     * @param string              $optionName Option name.
     * @param array<string,mixed> $value      Complete object.
     *
     * @return void
     */
    public static function saveJsonOption(string $optionName, array $value): void
    {
        $json = wp_json_encode($value);
        update_option($optionName, is_string($json) ? $json : '{}', false);
    }

    /**
     * Read an array-backed WordPress option.
     *
     * @param string $optionName Option name.
     *
     * @return array<string,mixed>|null Null when missing or malformed.
     */
    public static function getArrayOption(string $optionName): ?array
    {
        $value = get_option($optionName, null);
        if (! is_array($value)) {
            return null;
        }
        return self::stringKeyMap($value);
    }

    /**
     * Persist a complete array-backed WordPress option without autoloading it.
     *
     * @param string              $optionName Option name.
     * @param array<string,mixed> $value      Complete option value.
     *
     * @return void
     */
    public static function saveArrayOption(string $optionName, array $value): void
    {
        update_option($optionName, $value, false);
    }

    /**
     * Retain only string-keyed entries from a persisted map.
     *
     * @param array<mixed> $value Untrusted option array.
     *
     * @return array<string,mixed>
     */
    private static function stringKeyMap(array $value): array
    {
        $result = [];
        foreach ($value as $key => $entry) {
            if (is_string($key)) {
                $result[$key] = $entry;
            }
        }
        return $result;
    }

    /**
     * Extract the `filesize` field from a `_wp_attachment_metadata` array.
     *
     * Returns 0 when the value is missing, the metadata is not an array,
     * or `filesize` is not numeric — covering attachments uploaded before
     * the field existed and rows with corrupted serialized payloads.
     *
     * @param mixed $meta Unserialized attachment metadata.
     *
     * @return int Bytes (0 if absent or invalid).
     */
    public static function extractFileSize(mixed $meta): int
    {
        return is_array($meta) ? Sanitize::toInt($meta['filesize'] ?? null) : 0;
    }

    /**
     * Find sibling term names matching a base name or its numbered variants
     *
     * Returns term names that match either the exact name or the pattern
     * "name (N)" under the specified parent in the given taxonomy.
     * Uses LIKE with esc_like for safe pattern matching.
     *
     * @param string $taxonomy  Taxonomy name
     * @param string $name      Base name to search for
     * @param int    $parentId  Parent term ID (0 for root)
     * @param int    $excludeId Term ID to exclude from results (0 for none)
     *
     * @return string[] Matching term names
     */
    public static function getSiblingNameMatches(
        string $taxonomy,
        string $name,
        int $parentId,
        int $excludeId
    ): array {
        /** @var \wpdb $wpdb */
        global $wpdb;

        $likePattern = $wpdb->esc_like($name) . ' (%)';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $results = $wpdb->get_col(
            $wpdb->prepare(
                'SELECT t.name
                FROM %i t
                INNER JOIN %i tt ON t.term_id = tt.term_id
                WHERE tt.taxonomy = %s
                AND tt.parent = %d
                AND t.term_id != %d
                AND (t.name = %s OR t.name LIKE %s)',
                $wpdb->terms,
                $wpdb->term_taxonomy,
                $taxonomy,
                $parentId,
                $excludeId,
                $name,
                $likePattern
            )
        );

        if (! is_array($results)) {
            return [];
        }

        /** @var string[] $results */
        return $results;
    }

    /**
     * Count every attachment of the given post type with status `inherit`.
     *
     * @param string $postType Post type to filter
     *
     * @return int Total number of attachments
     */
    public static function getGlobalMediaCount(string $postType): int
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $count = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE post_type = %s AND post_status = %s',
                $wpdb->posts,
                $postType,
                'inherit'
            )
        );

        return Sanitize::toInt($count);
    }

    /**
     * Sum dedicated filesize meta across every attachment.
     *
     * @param string $postType Post type to filter.
     *
     * @return int Total bytes.
     */
    public static function getGlobalTotalSize(string $postType): int
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $total = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COALESCE(SUM(CAST(pm.meta_value AS UNSIGNED)), 0)
                FROM %i p
                INNER JOIN %i pm
                    ON p.ID = pm.post_id
                    AND pm.meta_key = %s
                WHERE p.post_type = %s
                AND p.post_status = %s',
                $wpdb->posts,
                $wpdb->postmeta,
                self::ATTACHMENT_FILESIZE_META,
                $postType,
                'inherit'
            )
        );

        return Sanitize::toInt($total);
    }

    /**
     * Sum global physical attachment file counts.
     *
     * @param string $postType Attachment post type.
     *
     * @return int
     */
    public static function getGlobalDiskFileCount(string $postType): int
    {
        return self::getGlobalMetaTotal(AttachmentStorageService::META_DISK_FILE_COUNT, $postType);
    }

    /**
     * Sum global physical attachment disk usage.
     *
     * @param string $postType Attachment post type.
     *
     * @return int
     */
    public static function getGlobalDiskSize(string $postType): int
    {
        return self::getGlobalMetaTotal(AttachmentStorageService::META_DISK_SIZE, $postType);
    }

    /**
     * Sum one numeric attachment meta globally.
     *
     * @param string $metaKey  Post meta key.
     * @param string $postType Attachment post type.
     *
     * @return int
     */
    private static function getGlobalMetaTotal(string $metaKey, string $postType): int
    {
        /** @var \wpdb $wpdb */
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $total = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COALESCE(SUM(CAST(pm.meta_value AS UNSIGNED)), 0)
                FROM %i p
                INNER JOIN %i pm ON p.ID = pm.post_id AND pm.meta_key = %s
                WHERE p.post_type = %s AND p.post_status = %s',
                $wpdb->posts,
                $wpdb->postmeta,
                $metaKey,
                $postType,
                'inherit'
            )
        );
        return Sanitize::toInt($total);
    }

    /**
     * Count media items not assigned to any folder
     *
     * Single COUNT query — does not load post IDs into memory.
     *
     * @param string $taxonomy Taxonomy name
     * @param string $postType Post type to filter
     *
     * @return int Number of unassigned media items
     */
    public static function countUnassignedMedia(string $taxonomy, string $postType): int
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $count = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*)
                FROM %i p
                WHERE p.post_type = %s
                AND p.post_status = %s
                AND NOT EXISTS (
                    SELECT 1
                    FROM %i tr
                    INNER JOIN %i tt
                        ON tr.term_taxonomy_id = tt.term_taxonomy_id
                    WHERE tr.object_id = p.ID
                    AND tt.taxonomy = %s
                )',
                $wpdb->posts,
                $postType,
                'inherit',
                $wpdb->term_relationships,
                $wpdb->term_taxonomy,
                $taxonomy
            )
        );

        return Sanitize::toInt($count);
    }

    /**
     * Get direct child term IDs for a set of parent terms
     *
     * One query that returns the union of direct children across every
     * requested parent (used by the recalculate stack builder to walk the
     * tree top-down, one level at a time). Children are returned in
     * `term_id ASC` order; duplicates are not possible because a term has
     * exactly one parent.
     *
     * @param int[]  $parentIds Parent term IDs (0 = top-level)
     * @param string $taxonomy  Taxonomy name
     *
     * @return int[] Child term IDs across all requested parents
     */
    public static function getChildTermIdsForParents(array $parentIds, string $taxonomy): array
    {
        $parentIds = array_map(intval(...), $parentIds);

        if (empty($parentIds)) {
            return [];
        }

        /** @var \wpdb $wpdb */
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_col(
            $wpdb->prepare(
                'SELECT term_id
                FROM %i
                WHERE taxonomy = %s
                AND parent IN (' . implode(',', array_fill(0, count($parentIds), '%d')) . ')
                ORDER BY term_id ASC',
                array_merge([$wpdb->term_taxonomy, $taxonomy], $parentIds)
            )
        );

        if (! is_array($rows)) {
            return [];
        }

        $ids = [];
        foreach ($rows as $val) {
            $tid = Sanitize::toInt($val);
            if ($tid > 0) {
                $ids[] = $tid;
            }
        }

        return $ids;
    }

    /**
     * Count direct children for each parent term
     *
     * Single GROUP BY query covering all requested parents. Returns 0 for
     * parents with no children.
     *
     * @param int[]  $parentIds Parent term IDs (0 = root, ignored)
     * @param string $taxonomy  Taxonomy name
     *
     * @return array<int, int> Map of parent term ID => number of direct children
     */
    public static function getChildrenCounts(array $parentIds, string $taxonomy): array
    {
        /** @var array<int, int> $counts */
        $counts = [];

        $parentIds = array_map(intval(...), $parentIds);

        foreach ($parentIds as $parentId) {
            $counts[$parentId] = 0;
        }

        if (empty($parentIds)) {
            return $counts;
        }

        /** @var \wpdb $wpdb */
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT parent, COUNT(*) AS child_count
            FROM %i
            WHERE taxonomy = %s
            AND parent IN (' . implode(',', array_fill(0, count($parentIds), '%d')) . ')
            GROUP BY parent',
            array_merge([$wpdb->term_taxonomy, $taxonomy], $parentIds)
        ));

        if (! is_array($rows)) {
            return $counts;
        }

        foreach ($rows as $row) {
            if (! is_object($row)) {
                continue;
            }

            $parentId = property_exists($row, 'parent') ? Sanitize::toInt($row->parent, -1) : -1;
            $count    = property_exists($row, 'child_count') ? Sanitize::toInt($row->child_count) : 0;

            // parent=0 is valid: it's the top-level (children of the virtual Root).
            if ($parentId >= 0 && array_key_exists($parentId, $counts)) {
                $counts[$parentId] = $count;
            }
        }

        return $counts;
    }

    /**
     * Repair a resync batch's orphaned relations and native direct counts.
     *
     * Only relations whose post no longer exists are removed. Scope both the
     * taxonomy and folder IDs so other plugins' relations remain untouched.
     * Call during resync, never on the ordinary assignment/read request path.
     *
     * @param int[]  $folderIds Folder term IDs in the current resync batch.
     * @param string $taxonomy  Folder taxonomy.
     *
     * @return void
     */
    public static function repairFolderRelationships(array $folderIds, string $taxonomy): void
    {
        $folderIds = array_values(array_unique(array_filter(
            array_map(intval(...), $folderIds),
            static fn (int $id): bool => $id > 0
        )));
        if (empty($folderIds)) {
            return;
        }

        /** @var \wpdb $wpdb */
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $deleted = $wpdb->query($wpdb->prepare(
            'DELETE tr FROM %i tr
            INNER JOIN %i tt ON tr.term_taxonomy_id = tt.term_taxonomy_id
            LEFT JOIN %i p ON tr.object_id = p.ID
            WHERE tt.taxonomy = %s
            AND tt.term_id IN (' . implode(',', array_fill(0, count($folderIds), '%d')) . ')
            AND p.ID IS NULL',
            array_merge([$wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->posts, $taxonomy], $folderIds)
        ) ?? '');
        if (false === $deleted) {
            throw new RuntimeException(esc_html__('Orphaned folder relationships could not be removed.', 'foldsnap'));
        }
        if ($deleted > 0) {
            wp_cache_set_terms_last_changed();
        }

        // Match the folder taxonomy's generic WordPress counter semantics,
        // but count the entire batch together instead of querying each term.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT tt.term_id, tt.term_taxonomy_id, COUNT(tr.object_id) AS direct_count
            FROM %i tt
            LEFT JOIN %i tr ON tt.term_taxonomy_id = tr.term_taxonomy_id
            WHERE tt.taxonomy = %s AND tt.term_id IN (' . implode(',', array_fill(0, count($folderIds), '%d')) . ')
            GROUP BY tt.term_id, tt.term_taxonomy_id',
            array_merge([$wpdb->term_taxonomy, $wpdb->term_relationships, $taxonomy], $folderIds)
        ));
        if (!is_array($rows) || '' !== $wpdb->last_error) {
            throw new RuntimeException(esc_html__('Folder relationship counts could not be read.', 'foldsnap'));
        }

        $counts = [];
        $values = [];
        foreach ($rows as $row) {
            $termId     = Sanitize::toInt($row->term_id);
            $taxonomyId = Sanitize::toInt($row->term_taxonomy_id);
            $count      = Sanitize::toInt($row->direct_count);

            $counts[$taxonomyId] = $termId;

            $values[] = $taxonomyId;
            $values[] = $count;
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Native WordPress compatibility hook.
            do_action('update_term_count', $taxonomyId, $taxonomy, $count);
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Native WordPress compatibility hook.
            do_action('edit_term_taxonomy', $taxonomyId, $taxonomy, []);
        }
        if (empty($counts)) {
            return;
        }

        // Resolve by taxonomy ID, not term ID: the two need not be equal.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $updated = $wpdb->query($wpdb->prepare(
            'UPDATE %i SET count = CASE term_taxonomy_id ' . implode(' ', array_fill(0, count($counts), 'WHEN %d THEN %d')) . ' ELSE count END
            WHERE taxonomy = %s AND term_id IN (' . implode(',', array_fill(0, count($folderIds), '%d')) . ')',
            array_merge([$wpdb->term_taxonomy], $values, [$taxonomy], $folderIds)
        ) ?? '');
        if (false === $updated) {
            throw new RuntimeException(esc_html__('Folder relationship counts could not be updated.', 'foldsnap'));
        }
        foreach (array_keys($counts) as $taxonomyId) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Native WordPress compatibility hook.
            do_action('edited_term_taxonomy', $taxonomyId, $taxonomy, []);
        }
        clean_term_cache(array_values($counts), $taxonomy, false);
    }

    /**
     * Keep one row per derived metric before a resync batch rebuilds its values.
     *
     * Only FoldSnap's counter keys are eligible. The oldest row survives; the
     * resync immediately replaces its value using actual files/relationships.
     *
     * @param int[]         $objectIds Current batch of attachment or folder IDs.
     * @param 'post'|'term' $metaType  WordPress metadata owner.
     *
     * @return void
     */
    public static function deduplicateCounterMetrics(array $objectIds, string $metaType): void
    {
        $objectIds = array_values(array_unique(array_filter($objectIds, static fn (int $id): bool => $id > 0)));
        if (empty($objectIds)) {
            return;
        }
        /** @var \wpdb $wpdb */
        global $wpdb;
        if ('post' === $metaType) {
            $table  = $wpdb->postmeta;
            $column = 'post_id';
            $keys   = [
                AttachmentStorageService::META_ORIGINAL_SIZE,
                AttachmentStorageService::META_DISK_FILE_COUNT,
                AttachmentStorageService::META_DISK_SIZE,
            ];
        } elseif ('term' === $metaType) {
            $table  = $wpdb->termmeta;
            $column = 'term_id';
            $keys   = [
                FolderModel::META_COUNT,
                FolderModel::META_SIZE,
                FolderModel::META_DISK_FILE_COUNT,
                FolderModel::META_DISK_SIZE,
            ];
        } else {
            throw new RuntimeException(esc_html__('Unsupported counter metadata owner.', 'foldsnap'));
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $deleted = $wpdb->query($wpdb->prepare(
            'DELETE duplicate FROM %i duplicate
            INNER JOIN %i original ON duplicate.%i = original.%i
                AND duplicate.meta_key = original.meta_key AND duplicate.meta_id > original.meta_id
            WHERE duplicate.%i IN (' . implode(',', array_fill(0, count($objectIds), '%d')) . ')
                AND duplicate.meta_key IN (' . implode(',', array_fill(0, count($keys), '%s')) . ')',
            array_merge([$table, $table, $column, $column, $column], $objectIds, $keys)
        ) ?? '');
        if (false === $deleted) {
            throw new RuntimeException(esc_html__('Duplicate counter metadata could not be removed.', 'foldsnap'));
        }
        if ($deleted > 0) {
            wp_cache_delete_multiple($objectIds, $metaType . '_meta');
        }
    }

    /**
     * Read direct media counts (term_taxonomy.count) for a list of folders
     *
     * Queries wp_term_taxonomy directly so callers get the freshest count
     * even when the WP_Term object cache may be stale (e.g. immediately
     * after wp_defer_term_counting(false) within the same request).
     *
     * @param int[]  $folderIds Folder term IDs
     * @param string $taxonomy  Taxonomy name
     *
     * @return array<int, int> Map of folder term ID => direct media count
     */
    public static function getDirectCountsForFolders(array $folderIds, string $taxonomy): array
    {
        /** @var array<int, int> $counts */
        $counts = [];

        $folderIds = array_map(intval(...), $folderIds);

        foreach ($folderIds as $folderId) {
            $counts[$folderId] = 0;
        }

        if (empty($folderIds)) {
            return $counts;
        }

        /** @var \wpdb $wpdb */
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT term_id, count
            FROM %i
            WHERE taxonomy = %s
            AND term_id IN (' . implode(',', array_fill(0, count($folderIds), '%d')) . ')',
            array_merge([$wpdb->term_taxonomy, $taxonomy], $folderIds)
        ));

        if (! is_array($rows)) {
            return $counts;
        }

        foreach ($rows as $row) {
            if (! is_object($row)) {
                continue;
            }

            $termId = property_exists($row, 'term_id') ? Sanitize::toInt($row->term_id) : 0;
            $count  = property_exists($row, 'count') ? Sanitize::toInt($row->count) : 0;

            if ($termId > 0) {
                $counts[$termId] = $count;
            }
        }

        return $counts;
    }

    /**
     * Read all persisted storage metrics for a list of attachments.
     *
     * Missing metric rows are healed from the physical attachment manifest.
     *
     * @param int[] $mediaIds Attachment IDs.
     *
     * @return array<int,array{original_size:int,disk_file_count:int,disk_size:int}>
     */
    public static function getMediaStorageMetrics(array $mediaIds): array
    {
        $mediaIds = array_values(array_unique(array_filter(
            array_map(intval(...), $mediaIds),
            static fn (int $id): bool => $id > 0
        )));
        /** @var array<int,array{original_size:int,disk_file_count:int,disk_size:int}> $result */
        $result = [];
        foreach ($mediaIds as $mediaId) {
            $result[$mediaId] = [
                'original_size'   => 0,
                'disk_file_count' => 0,
                'disk_size'       => 0,
            ];
        }
        if (empty($mediaIds)) {
            return $result;
        }

        /** @var \wpdb $wpdb */
        global $wpdb;
        $metaKeys = [
            AttachmentStorageService::META_ORIGINAL_SIZE,
            AttachmentStorageService::META_DISK_FILE_COUNT,
            AttachmentStorageService::META_DISK_SIZE,
        ];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT post_id, meta_key, meta_value
                FROM %i
                WHERE post_id IN (' . implode(',', array_fill(0, count($mediaIds), '%d')) . ')
                AND meta_key IN (%s, %s, %s)',
                array_merge([$wpdb->postmeta], $mediaIds, $metaKeys)
            )
        );

        /** @var array<int,array<string,bool>> $found */
        $found = [];
        if (is_array($rows)) {
            foreach ($rows as $row) {
                if (! is_object($row)) {
                    continue;
                }
                $mediaId = property_exists($row, 'post_id') ? Sanitize::toInt($row->post_id) : 0;
                $key     = property_exists($row, 'meta_key') && is_string($row->meta_key) ? $row->meta_key : '';
                $value   = property_exists($row, 'meta_value') ? max(0, Sanitize::toInt($row->meta_value)) : 0;
                if (! isset($result[$mediaId])) {
                    continue;
                }
                if (AttachmentStorageService::META_ORIGINAL_SIZE === $key) {
                    $result[$mediaId]['original_size'] = $value;
                } elseif (AttachmentStorageService::META_DISK_FILE_COUNT === $key) {
                    $result[$mediaId]['disk_file_count'] = $value;
                } elseif (AttachmentStorageService::META_DISK_SIZE === $key) {
                    $result[$mediaId]['disk_size'] = $value;
                } else {
                    continue;
                }
                $found[$mediaId][$key] = true;
            }
        }

        $storage = new AttachmentStorageService();
        foreach ($mediaIds as $mediaId) {
            if (count($found[$mediaId] ?? []) < count($metaKeys)) {
                $result[$mediaId] = $storage->refreshStoredMetrics($mediaId);
            }
        }
        return $result;
    }

    /**
     * Read one attachment's persisted storage metrics.
     *
     * @param int $attachmentId Attachment ID.
     *
     * @return array{original_size:int,disk_file_count:int,disk_size:int}
     */
    public static function getStoredAttachmentStorageMetrics(int $attachmentId): array
    {
        $metrics = self::getMediaStorageMetrics([$attachmentId]);
        return $metrics[$attachmentId] ?? [
            'original_size'   => 0,
            'disk_file_count' => 0,
            'disk_size'       => 0,
        ];
    }

    /**
     * Read one attachment's dedicated filesize, with a legacy fallback.
     *
     * @param int $attachmentId Attachment ID.
     *
     * @return int Bytes.
     */
    public static function getStoredAttachmentFileSize(int $attachmentId): int
    {
        $stored = get_post_meta($attachmentId, self::ATTACHMENT_FILESIZE_META, true);
        if (is_numeric($stored)) {
            return max(0, Sanitize::toInt($stored));
        }

        return self::extractFileSize(
            get_post_meta($attachmentId, '_wp_attachment_metadata', true)
        );
    }

    /**
     * Atomically adjust one integer option and invalidate its cache entry.
     *
     * @param string $optionName Option key.
     * @param int    $delta      Signed delta.
     *
     * @return void
     */
    public static function atomicAdjustOption(string $optionName, int $delta): void
    {
        if (0 === $delta) {
            return;
        }

        add_option($optionName, '0', '', false);

        /** @var \wpdb $wpdb */
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $wpdb->query($wpdb->prepare(
            'UPDATE %i
            SET option_value = GREATEST(0, CAST(option_value AS SIGNED) + %d),
                autoload = %s
            WHERE option_name = %s',
            $wpdb->options,
            $delta,
            'no',
            $optionName
        ) ?? '');

        wp_cache_delete($optionName, 'options');
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
    }

    /**
     * Atomically adjust every numeric field in one JSON-backed option.
     *
     * @param string            $optionName Option row name.
     * @param array<string,int> $deltas     JSON field => signed delta.
     *
     * @return void
     */
    public static function atomicAdjustJsonOption(string $optionName, array $deltas): void
    {
        if (empty($deltas)) {
            return;
        }

        /** @var \wpdb $wpdb */
        global $wpdb;
        $arguments = [$wpdb->options];
        foreach ($deltas as $key => $delta) {
            $arguments[] = $key;
            $arguments[] = '$.' . $key;
            $arguments[] = '0';
            $arguments[] = $delta;
        }
        $arguments[] = 'no';
        $arguments[] = $optionName;

        // PHPCS cannot count the four arguments per JSON field assembled in the loop.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
        $wpdb->query($wpdb->prepare(
            'UPDATE %i SET option_value = JSON_OBJECT(' . implode(', ', array_fill(
                0,
                count($deltas),
                '%s, GREATEST(0, CAST(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(option_value, %s)), %s) AS SIGNED) + %d)'
            )) . '), autoload = %s WHERE option_name = %s',
            $arguments
        ) ?? '');

        wp_cache_delete($optionName, 'options');
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
    }

    /**
     * Backfill dedicated filesize meta for one attachment chunk.
     *
     * @param int    $afterId  Process attachments with a greater ID.
     * @param int    $limit    Maximum rows to process.
     * @param string $postType Attachment post type.
     *
     * @return array{processed:int,last_id:int,remaining:int,done:bool}
     */
    public static function backfillAttachmentFileSizes(int $afterId, int $limit, string $postType): array
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        $limit = max(1, min(1000, $limit));

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT p.ID, pm.meta_value
                FROM %i p
                LEFT JOIN %i pm
                    ON p.ID = pm.post_id
                    AND pm.meta_key = %s
                WHERE p.post_type = %s
                AND p.post_status = %s
                AND p.ID > %d
                ORDER BY p.ID ASC
                LIMIT %d',
                $wpdb->posts,
                $wpdb->postmeta,
                '_wp_attachment_metadata',
                $postType,
                'inherit',
                max(0, $afterId),
                $limit
            )
        );

        if (! is_array($rows) || empty($rows)) {
            return [
                'processed' => 0,
                'last_id'   => max(0, $afterId),
                'remaining' => 0,
                'done'      => true,
            ];
        }

        $lastId    = max(0, $afterId);
        $processed = 0;
        foreach ($rows as $row) {
            if (! is_object($row)) {
                continue;
            }
            $attachmentId = property_exists($row, 'ID') ? Sanitize::toInt($row->ID) : 0;
            if ($attachmentId <= 0) {
                continue;
            }
            $serialized = property_exists($row, 'meta_value') ? $row->meta_value : null;
            $metadata   = is_string($serialized) ? maybe_unserialize($serialized) : null;
            update_post_meta(
                $attachmentId,
                self::ATTACHMENT_FILESIZE_META,
                (string) self::extractFileSize($metadata)
            );
            $lastId = $attachmentId;
            $processed++;
        }

        $remaining = Sanitize::toInt(
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->get_var(
                $wpdb->prepare(
                    'SELECT COUNT(*)
                    FROM %i
                    WHERE post_type = %s
                    AND post_status = %s
                    AND ID > %d',
                    $wpdb->posts,
                    $postType,
                    'inherit',
                    $lastId
                )
            )
        );

        return [
            'processed' => $processed,
            'last_id'   => $lastId,
            'remaining' => $remaining,
            'done'      => 0 === $remaining,
        ];
    }

    /**
     * Rebuild persisted storage snapshots for one attachment chunk.
     *
     * @param int    $afterId  Process IDs above this cursor.
     * @param int    $limit    Chunk size.
     * @param string $postType Attachment post type.
     *
     * @return array{processed:int,last_id:int,remaining:int,done:bool}
     */
    public static function backfillAttachmentStorageMetrics(int $afterId, int $limit, string $postType): array
    {
        /** @var \wpdb $wpdb */
        global $wpdb;
        $limit = max(1, min(1000, $limit));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $ids = $wpdb->get_col(
            $wpdb->prepare(
                'SELECT ID FROM %i
                WHERE post_type = %s AND post_status = %s AND ID > %d
                ORDER BY ID ASC LIMIT %d',
                $wpdb->posts,
                $postType,
                'inherit',
                $afterId,
                $limit
            )
        );

        $storage   = new AttachmentStorageService();
        $lastId    = $afterId;
        $processed = 0;
        if (is_array($ids)) {
            self::deduplicateCounterMetrics(array_map(Sanitize::toInt(...), $ids), 'post');
            foreach ($ids as $rawId) {
                $attachmentId = Sanitize::toInt($rawId);
                if ($attachmentId <= 0) {
                    continue;
                }
                $storage->refreshStoredMetrics($attachmentId);
                $lastId = $attachmentId;
                ++$processed;
            }
        }

        $remaining = Sanitize::toInt(
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->get_var(
                $wpdb->prepare(
                    'SELECT COUNT(*) FROM %i
                    WHERE post_type = %s AND post_status = %s AND ID > %d',
                    $wpdb->posts,
                    $postType,
                    'inherit',
                    $lastId
                )
            )
        );

        return [
            'processed' => $processed,
            'last_id'   => $lastId,
            'remaining' => $remaining,
            'done'      => 0 === $remaining,
        ];
    }

    /**
     * Bulk increment/decrement an integer term meta across many terms.
     *
     * Pre-condition: every term in $termIds must already have a row in
     * wp_termmeta for $metaKey. Negative results are clamped to zero in SQL
     * via GREATEST.
     *
     * @param int[]  $termIds Term IDs whose meta to adjust.
     * @param string $metaKey Term meta key.
     * @param int    $delta   Signed delta to add to the current value.
     *
     * @return void
     */
    public static function bulkAdjustTermMeta(array $termIds, string $metaKey, int $delta): void
    {
        $termIds = array_values(array_filter(array_map(intval(...), $termIds), static fn (int $id): bool => $id > 0));

        if (empty($termIds) || 0 === $delta) {
            return;
        }

        /** @var \wpdb $wpdb */
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $wpdb->query($wpdb->prepare(
            'UPDATE %i
            SET meta_value = GREATEST(0, CAST(meta_value AS SIGNED) + %d)
            WHERE meta_key = %s
            AND term_id IN (' . implode(',', array_fill(0, count($termIds), '%d')) . ')',
            array_merge([$wpdb->termmeta, $delta, $metaKey], $termIds)
        ) ?? '');

        // Bust the term-meta object cache so subsequent get_term_meta reads
        // hit the database. The 'term_meta' cache group is keyed by term_id.
        wp_cache_delete_multiple($termIds, 'term_meta');
    }

    /**
     * Sum folder_count and folder_size of the direct children of each parent.
     *
     * Single JOIN+GROUP BY query: for each parent, aggregates the children's
     * `foldsnap_folder_count` and `foldsnap_folder_size` term meta.
     *
     * @param int[]  $parentIds Parent term IDs.
     * @param string $taxonomy  Taxonomy name.
     *
     * @return array<int,array{count:int,size:int,disk_file_count:int,disk_size:int}>
     */
    public static function getChildrenTotalsForFolders(array $parentIds, string $taxonomy): array
    {
        /** @var array<int,array{count:int,size:int,disk_file_count:int,disk_size:int}> $result */
        $result = [];

        $parentIds = array_values(array_filter(array_map(intval(...), $parentIds), static fn (int $id): bool => $id >= 0));

        foreach ($parentIds as $id) {
            $result[$id] = [
                'count'           => 0,
                'size'            => 0,
                'disk_file_count' => 0,
                'disk_size'       => 0,
            ];
        }

        if (empty($parentIds)) {
            return $result;
        }

        /** @var \wpdb $wpdb */
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT tt.parent AS parent_id,
                COALESCE(SUM(CASE WHEN tm.meta_key = %s THEN CAST(tm.meta_value AS SIGNED) END), 0) AS total_count,
                COALESCE(SUM(CASE WHEN tm.meta_key = %s THEN CAST(tm.meta_value AS SIGNED) END), 0) AS total_size,
                COALESCE(SUM(CASE WHEN tm.meta_key = %s THEN CAST(tm.meta_value AS SIGNED) END), 0) AS total_disk_file_count,
                COALESCE(SUM(CASE WHEN tm.meta_key = %s THEN CAST(tm.meta_value AS SIGNED) END), 0) AS total_disk_size
            FROM %i tt
            LEFT JOIN %i tm
                ON tm.term_id = tt.term_id
                AND tm.meta_key IN (%s, %s, %s, %s)
            WHERE tt.taxonomy = %s
            AND tt.parent IN (' . implode(',', array_fill(0, count($parentIds), '%d')) . ')
            GROUP BY tt.parent',
            array_merge(
                [
                    \FoldSnap\Models\FolderModel::META_COUNT,
                    \FoldSnap\Models\FolderModel::META_SIZE,
                    \FoldSnap\Models\FolderModel::META_DISK_FILE_COUNT,
                    \FoldSnap\Models\FolderModel::META_DISK_SIZE,
                    $wpdb->term_taxonomy,
                    $wpdb->termmeta,
                    \FoldSnap\Models\FolderModel::META_COUNT,
                    \FoldSnap\Models\FolderModel::META_SIZE,
                    \FoldSnap\Models\FolderModel::META_DISK_FILE_COUNT,
                    \FoldSnap\Models\FolderModel::META_DISK_SIZE,
                    $taxonomy,
                ],
                $parentIds
            )
        ));

        if (! is_array($rows)) {
            return $result;
        }

        foreach ($rows as $row) {
            if (! is_object($row)) {
                continue;
            }

            $parentId      = property_exists($row, 'parent_id') ? Sanitize::toInt($row->parent_id) : 0;
            $count         = property_exists($row, 'total_count') ? Sanitize::toInt($row->total_count) : 0;
            $size          = property_exists($row, 'total_size') ? Sanitize::toInt($row->total_size) : 0;
            $diskFileCount = property_exists($row, 'total_disk_file_count') ? Sanitize::toInt($row->total_disk_file_count) : 0;
            $diskSize      = property_exists($row, 'total_disk_size') ? Sanitize::toInt($row->total_disk_size) : 0;

            if ($parentId >= 0) {
                $result[$parentId] = [
                    'count'           => $count,
                    'size'            => $size,
                    'disk_file_count' => $diskFileCount,
                    'disk_size'       => $diskSize,
                ];
            }
        }

        return $result;
    }

    /**
     * Insert size/count term meta rows (value 0) for terms missing them.
     *
     * Idempotent: terms that already have rows are skipped. Only the supplied
     * IDs are touched.
     *
     * @param int[]  $termIds  Term IDs to normalize.
     * @param string $taxonomy Taxonomy name.
     *
     * @return void
     */
    public static function ensureFolderCountersInitialized(array $termIds, string $taxonomy): void
    {
        $termIds = array_values(array_filter(array_map(intval(...), $termIds), static fn (int $id): bool => $id > 0));

        if (empty($termIds)) {
            return;
        }

        /** @var \wpdb $wpdb */
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $existing = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT tm.term_id, tm.meta_key
                FROM %i tm
                INNER JOIN %i tt ON tt.term_id = tm.term_id
                WHERE tt.taxonomy = %s
                AND tm.meta_key IN (%s, %s, %s, %s)
                AND tm.term_id IN (' . implode(',', array_fill(0, count($termIds), '%d')) . ')',
                array_merge(
                    [
                        $wpdb->termmeta,
                        $wpdb->term_taxonomy,
                        $taxonomy,
                        \FoldSnap\Models\FolderModel::META_SIZE,
                        \FoldSnap\Models\FolderModel::META_COUNT,
                        \FoldSnap\Models\FolderModel::META_DISK_FILE_COUNT,
                        \FoldSnap\Models\FolderModel::META_DISK_SIZE,
                    ],
                    $termIds
                )
            )
        );

        /** @var array<int, array<string, true>> $present */
        $present = [];
        if (is_array($existing)) {
            foreach ($existing as $row) {
                if (! is_object($row)) {
                    continue;
                }
                $tid = property_exists($row, 'term_id') ? Sanitize::toInt($row->term_id) : 0;
                $key = property_exists($row, 'meta_key') ? Sanitize::str($row->meta_key) : '';
                if ($tid > 0 && '' !== $key) {
                    $present[$tid][$key] = true;
                }
            }
        }

        foreach ($termIds as $tid) {
            if (! isset($present[$tid][\FoldSnap\Models\FolderModel::META_SIZE])) {
                add_term_meta($tid, \FoldSnap\Models\FolderModel::META_SIZE, '0', true);
            }
            if (! isset($present[$tid][\FoldSnap\Models\FolderModel::META_COUNT])) {
                add_term_meta($tid, \FoldSnap\Models\FolderModel::META_COUNT, '0', true);
            }
            if (! isset($present[$tid][\FoldSnap\Models\FolderModel::META_DISK_FILE_COUNT])) {
                add_term_meta($tid, \FoldSnap\Models\FolderModel::META_DISK_FILE_COUNT, '0', true);
            }
            if (! isset($present[$tid][\FoldSnap\Models\FolderModel::META_DISK_SIZE])) {
                add_term_meta($tid, \FoldSnap\Models\FolderModel::META_DISK_SIZE, '0', true);
            }
        }
    }

    /**
     * Return direct attachment IDs grouped by folder in one query.
     *
     * @param int[]  $folderIds   Folder term IDs.
     * @param string $taxonomy    Taxonomy name.
     * @param bool   $allStatuses Include inactive media when authorizing term deletion.
     *
     * @return array<int, int[]> Map of folder ID to attachment IDs.
     */
    public static function getAttachmentIdsByFolderIds(array $folderIds, string $taxonomy, bool $allStatuses = false): array
    {
        $folderIds = array_values(array_unique(array_filter(
            array_map(intval(...), $folderIds),
            static fn (int $folderId): bool => $folderId > 0
        )));

        /** @var array<int, int[]> $result */
        $result = [];
        foreach ($folderIds as $folderId) {
            $result[$folderId] = [];
        }

        if (empty($folderIds)) {
            return $result;
        }

        /** @var \wpdb $wpdb */
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT tt.term_id AS folder_id, tr.object_id AS attachment_id
                FROM %i tr
                INNER JOIN %i tt
                    ON tr.term_taxonomy_id = tt.term_taxonomy_id
                INNER JOIN %i p
                    ON tr.object_id = p.ID
                WHERE tt.taxonomy = %s
                AND p.post_type = %s
                AND (%d = 1 OR p.post_status = %s)
                AND tt.term_id IN (' . implode(',', array_fill(0, count($folderIds), '%d')) . ')
                ORDER BY tt.term_id ASC, tr.object_id ASC',
                array_merge(
                    [
                        $wpdb->term_relationships,
                        $wpdb->term_taxonomy,
                        $wpdb->posts,
                        $taxonomy,
                        'attachment',
                        (int) $allStatuses,
                        'inherit',
                    ],
                    $folderIds
                )
            )
        );

        if ('' !== $wpdb->last_error || !is_array($rows)) {
            throw new RuntimeException(esc_html__('Unable to load the attachments in this folder.', 'foldsnap'));
        }

        foreach ($rows as $row) {
            if (! is_object($row)) {
                continue;
            }
            $folderId     = property_exists($row, 'folder_id') ? Sanitize::toInt($row->folder_id) : 0;
            $attachmentId = property_exists($row, 'attachment_id') ? Sanitize::toInt($row->attachment_id) : 0;
            if ($folderId > 0 && $attachmentId > 0 && array_key_exists($folderId, $result)) {
                $result[$folderId][] = $attachmentId;
            }
        }

        return $result;
    }

    /**
     * Aggregate direct storage metrics for folders.
     *
     * @param int[]  $folderIds Folder IDs.
     * @param string $taxonomy  Taxonomy name.
     *
     * @return array<int,array{original_size:int,disk_file_count:int,disk_size:int}>
     */
    public static function getDirectStorageMetricsForFolders(array $folderIds, string $taxonomy): array
    {
        $byFolder = self::getAttachmentIdsByFolderIds($folderIds, $taxonomy);
        $allIds   = [];
        foreach ($byFolder as $attachmentIds) {
            $allIds = array_merge($allIds, $attachmentIds);
        }
        $byMedia = self::getMediaStorageMetrics($allIds);

        /** @var array<int,array{original_size:int,disk_file_count:int,disk_size:int}> $result */
        $result = [];
        foreach ($byFolder as $folderId => $attachmentIds) {
            $result[$folderId] = [
                'original_size'   => 0,
                'disk_file_count' => 0,
                'disk_size'       => 0,
            ];
            foreach ($attachmentIds as $attachmentId) {
                $metrics = $byMedia[$attachmentId] ?? null;
                if (null === $metrics) {
                    continue;
                }
                $result[$folderId]['original_size']   += $metrics['original_size'];
                $result[$folderId]['disk_file_count'] += $metrics['disk_file_count'];
                $result[$folderId]['disk_size']       += $metrics['disk_size'];
            }
        }
        return $result;
    }
}
