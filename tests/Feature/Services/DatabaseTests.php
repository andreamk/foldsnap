<?php

/**
 * Tests for Database service queries
 *
 * Covers targeted folder and attachment aggregate queries.
 *
 * @package FoldSnap\Tests\Feature\Services
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Feature\Services;

use FoldSnap\Models\FolderModel;
use FoldSnap\Services\Database;
use FoldSnap\Services\TaxonomyService;
use WP_UnitTestCase;

class DatabaseTests extends WP_UnitTestCase
{
    /**
     * Set up test environment
     *
     * @return void
     */
    public function setUp(): void
    {
        parent::setUp();
        TaxonomyService::register();
    }

    /**
     * Test getChildrenCounts returns zero for parents with no children
     *
     * @return void
     */
    public function test_get_children_counts_no_children(): void
    {
        $parentId = $this->createTerm('Parent');

        $result = Database::getChildrenCounts([$parentId], TaxonomyService::TAXONOMY_NAME);

        $this->assertSame([$parentId => 0], $result);
    }

    /**
     * Test getChildrenCounts counts only direct children
     *
     * @return void
     */
    public function test_get_children_counts_direct_only(): void
    {
        $parentId = $this->createTerm('Parent');
        $childA   = $this->createTerm('A', ['parent' => $parentId]);
        $childB   = $this->createTerm('B', ['parent' => $parentId]);
        $this->createTerm('Grandchild', ['parent' => $childA]);

        $result = Database::getChildrenCounts([$parentId, $childA, $childB], TaxonomyService::TAXONOMY_NAME);

        $this->assertSame(2, $result[$parentId]);
        $this->assertSame(1, $result[$childA]);
        $this->assertSame(0, $result[$childB]);
    }

    /**
     * Test getChildrenCounts returns empty for empty input
     *
     * @return void
     */
    public function test_get_children_counts_empty_input(): void
    {
        $this->assertSame([], Database::getChildrenCounts([], TaxonomyService::TAXONOMY_NAME));
    }

    /**
     * Repair only the selected folder's missing-post relations, not other data.
     *
     * @return void
     */
    public function test_relationship_repair_preserves_live_media_other_folders_and_taxonomies(): void
    {
        global $wpdb;
        register_taxonomy('foldsnap_test_foreign', 'attachment');
        try {
            $selected = $this->createTerm('Selected');
            $other    = $this->createTerm('Other');
            $foreign  = wp_insert_term('Foreign', 'foldsnap_test_foreign');
            $this->assertIsArray($foreign);
            $foreignId = (int) $foreign['term_id'];
            $orphan    = self::factory()->attachment->create();
            $untouched = self::factory()->attachment->create();
            $outside   = self::factory()->attachment->create();
            $live      = self::factory()->attachment->create();
            wp_set_object_terms($orphan, $selected, TaxonomyService::TAXONOMY_NAME);
            wp_set_object_terms($untouched, $other, TaxonomyService::TAXONOMY_NAME);
            wp_set_object_terms($outside, $foreignId, 'foldsnap_test_foreign');
            wp_set_object_terms($live, $selected, TaxonomyService::TAXONOMY_NAME);
            update_term_meta($selected, FolderModel::META_COUNT, '73');
            foreach ([$orphan, $untouched, $outside] as $id) {
                $this->assertSame(1, $wpdb->delete($wpdb->posts, ['ID' => $id], ['%d']));
            }
            // Warm the term-query cache before the direct SQL cleanup.
            $this->assertSame([$selected], wp_get_object_terms($orphan, TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']));
            for ($pass = 0; $pass < 2; ++$pass) {
                Database::repairFolderRelationships([$selected], TaxonomyService::TAXONOMY_NAME);
                $this->assertSame([], wp_get_object_terms($orphan, TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']));
                $this->assertSame([$other], wp_get_object_terms($untouched, TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']));
                $this->assertSame([$foreignId], wp_get_object_terms($outside, 'foldsnap_test_foreign', ['fields' => 'ids']));
                $this->assertSame([$selected], wp_get_object_terms($live, TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']));
                $this->assertNotNull(get_post($live));
                $this->assertSame(1, get_term($selected, TaxonomyService::TAXONOMY_NAME)->count);
                // Recursive metrics are owned by the surrounding resync only.
                $this->assertSame('73', get_term_meta($selected, FolderModel::META_COUNT, true));
            }
        } finally {
            unregister_taxonomy('foldsnap_test_foreign');
        }
    }

    /**
     * Count and persist each batch with a fixed query budget, including empties.
     *
     * @return void
     */
    public function test_relationship_repair_query_count_does_not_grow_with_batch_size(): void
    {
        global $wpdb;
        $expected = [];
        for ($index = 0; $index < 8; ++$index) {
            $folder = $this->createTerm('Batch ' . $index);
            $count  = $index % 3;
            for ($media = 0; $media < $count; ++$media) {
                $id = self::factory()->attachment->create();
                wp_set_object_terms($id, $folder, TaxonomyService::TAXONOMY_NAME);
            }
            $expected[$folder] = $count;
            $wpdb->update(
                $wpdb->term_taxonomy,
                ['count' => 99],
                [
                    'term_id'  => $folder,
                    'taxonomy' => TaxonomyService::TAXONOMY_NAME,
                ]
            );
        }
        $ids = array_keys($expected);
        clean_term_cache($ids, TaxonomyService::TAXONOMY_NAME);
        foreach ($ids as $id) {
            $this->assertSame(99, get_term($id, TaxonomyService::TAXONOMY_NAME)->count);
        }
        foreach ([array_slice($ids, 0, 1), $ids] as $batch) {
            $before = $wpdb->num_queries;
            Database::repairFolderRelationships($batch, TaxonomyService::TAXONOMY_NAME);
            // One cleanup, one grouped count and one bulk write for either size.
            $this->assertSame(3, $wpdb->num_queries - $before);
            foreach ($batch as $id) {
                $this->assertSame($expected[$id], get_term($id, TaxonomyService::TAXONOMY_NAME)->count);
            }
        }
    }

    /**
     * Batch updates must resolve taxonomy IDs rather than assume term IDs match.
     *
     * @return void
     */
    public function test_relationship_repair_handles_distinct_term_and_taxonomy_ids(): void
    {
        global $wpdb;
        $reserved   = $this->createTerm('Vacant');
        $taxonomyId = get_term($reserved, TaxonomyService::TAXONOMY_NAME)->term_taxonomy_id;
        wp_delete_term($reserved, TaxonomyService::TAXONOMY_NAME);
        $folder = $this->createTerm('Mapped');
        $this->assertNotSame($folder, $taxonomyId);
        $this->assertSame(1, $wpdb->update(
            $wpdb->term_taxonomy,
            ['term_taxonomy_id' => $taxonomyId],
            [
                'term_id'  => $folder,
                'taxonomy' => TaxonomyService::TAXONOMY_NAME,
            ]
        ));
        clean_term_cache([$folder], TaxonomyService::TAXONOMY_NAME);
        $live = self::factory()->attachment->create();
        wp_set_object_terms($live, $folder, TaxonomyService::TAXONOMY_NAME);
        $wpdb->update($wpdb->term_taxonomy, ['count' => 99], ['term_taxonomy_id' => $taxonomyId]);
        $notifications = [];
        $onCount       = static function (int $id, string $taxonomy, int $count) use (&$notifications): void {
            $notifications[] = [
                $id,
                $taxonomy,
                $count,
            ];
        };
        add_action('update_term_count', $onCount, 10, 3);
        try {
            Database::repairFolderRelationships([$folder], TaxonomyService::TAXONOMY_NAME);
        } finally {
            remove_action('update_term_count', $onCount);
        }
        $this->assertSame([[$taxonomyId, TaxonomyService::TAXONOMY_NAME, 1]], $notifications);
        $this->assertSame(1, get_term($folder, TaxonomyService::TAXONOMY_NAME)->count);
        $this->assertSame([$folder], wp_get_object_terms($live, TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']));
    }

    /**
     * Root and an empty batch must not turn into an unscoped delete.
     *
     * @return void
     */
    public function test_relationship_repair_with_empty_scope_preserves_orphans(): void
    {
        global $wpdb;
        $folder = $this->createTerm('Untouched');
        $id     = self::factory()->attachment->create();
        wp_set_object_terms($id, $folder, TaxonomyService::TAXONOMY_NAME);
        $this->assertSame(1, $wpdb->delete($wpdb->posts, ['ID' => $id], ['%d']));
        Database::repairFolderRelationships([], TaxonomyService::TAXONOMY_NAME);
        Database::repairFolderRelationships([0, -1], TaxonomyService::TAXONOMY_NAME);
        $this->assertSame([$folder], wp_get_object_terms($id, TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']));
    }

    /**
     * Duplicate cleanup must not leak into another chunk or unrelated metadata.
     *
     * @return void
     */
    public function test_counter_metadata_deduplication_is_scoped_to_batch_and_keys(): void
    {
        foreach (['post', 'term'] as $type) {
            $first  = 'post' === $type ? self::factory()->attachment->create() : $this->createTerm('First');
            $second = 'post' === $type ? self::factory()->attachment->create() : $this->createTerm('Second');
            $key    = 'post' === $type ? Database::ATTACHMENT_FILESIZE_META : FolderModel::META_SIZE;
            foreach ([$first, $second] as $id) {
                add_metadata($type, $id, $key, '10');
                add_metadata($type, $id, $key, '20');
                add_metadata($type, $id, 'foldsnap_test_other', 'a');
                add_metadata($type, $id, 'foldsnap_test_other', 'b');
                $this->assertSame(['10', '20'], get_metadata($type, $id, $key));
            }
            Database::deduplicateCounterMetrics([], $type);
            $this->assertSame(['10', '20'], get_metadata($type, $first, $key));
            Database::deduplicateCounterMetrics([$first], $type);
            $this->assertSame(['10'], get_metadata($type, $first, $key));
            $this->assertSame(['10', '20'], get_metadata($type, $second, $key));
            foreach ([$first, $second] as $id) {
                $this->assertSame(['a', 'b'], get_metadata($type, $id, 'foldsnap_test_other'));
            }
        }
    }

    /**
     * Create a taxonomy term and return its ID
     *
     * @param string               $name Term name
     * @param array<string, mixed> $args Optional args for wp_insert_term
     *
     * @return int Term ID
     */
    private function createTerm(string $name, array $args = []): int
    {
        $result = wp_insert_term($name, TaxonomyService::TAXONOMY_NAME, $args);
        return (int) $result['term_id'];
    }
}
