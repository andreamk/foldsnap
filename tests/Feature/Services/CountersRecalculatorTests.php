<?php

/**
 * Tests for CountersRecalculator
 *
 * @package FoldSnap\Tests\Feature\Services
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Feature\Services;

use FoldSnap\Models\FolderModel;
use FoldSnap\Models\RootCountersModel;
use FoldSnap\Services\CountersRecalculator;
use FoldSnap\Services\Database;
use FoldSnap\Services\FolderCounterService;
use FoldSnap\Services\FolderRepository;
use FoldSnap\Services\TaxonomyService;
use FoldSnap\Tests\TestsUtils\ReflectionTestHelper;
use WP_UnitTestCase;

class CountersRecalculatorTests extends WP_UnitTestCase
{
    private FolderCounterService $counters;
    private FolderRepository $repository;
    private CountersRecalculator $recalculator;
    /** @var string[] */
    private array $files = [];

    /**
     * Set up
     *
     * @return void
     */
    public function setUp(): void
    {
        parent::setUp();
        TaxonomyService::register();
        delete_option(RootCountersModel::OPTION_NAME);
        ReflectionTestHelper::resetSingleton(RootCountersModel::class);
        $this->counters     = new FolderCounterService();
        $this->repository   = new FolderRepository($this->counters);
        $this->recalculator = new CountersRecalculator($this->counters);
    }

    /**
     * Tear down — reset state for next test
     *
     * @return void
     */
    public function tearDown(): void
    {
        delete_option(CountersRecalculator::OPT_STACK);
        delete_option(CountersRecalculator::OPT_INITIALIZED);
        delete_option(CountersRecalculator::OPT_STORAGE_CURSOR);
        delete_option(CountersRecalculator::OPT_STORAGE_INITIALIZED);
        delete_option(RootCountersModel::OPTION_NAME);
        ReflectionTestHelper::resetSingleton(RootCountersModel::class);
        foreach ($this->files as $file) {
            wp_delete_file($file);
        }
        parent::tearDown();
    }

    /**
     * Test running on an empty tree finishes immediately and marks initialized
     *
     * @return void
     */
    public function test_run_on_empty_tree_completes(): void
    {
        $result = $this->recalculator->processChunk();

        $this->assertTrue($result['done']);
        $this->assertSame(0, $result['processed']);
        $this->assertSame(0, $result['remaining']);
        $this->assertSame('1', get_option(CountersRecalculator::OPT_INITIALIZED));
    }

    /**
     * Test full pass over a tree leaves correct totals on every node
     *
     * @return void
     */
    public function test_full_pass_writes_correct_totals(): void
    {
        $parent = $this->repository->create('Parent');
        $child  = $this->repository->create('Child', $parent->getId());
        $grand  = $this->repository->create('Grand', $child->getId());

        $att1 = $this->createAttachmentWithSize(100);
        $att2 = $this->createAttachmentWithSize(200);
        $att3 = $this->createAttachmentWithSize(50);

        // Attach via raw WP API to bypass the incremental delta logic — this
        // simulates the migration scenario where counter meta is stale and
        // recalculate has to repopulate it from scratch.
        wp_set_object_terms($att1, $parent->getId(), TaxonomyService::TAXONOMY_NAME);
        wp_set_object_terms($att2, $child->getId(), TaxonomyService::TAXONOMY_NAME);
        wp_set_object_terms($att3, $grand->getId(), TaxonomyService::TAXONOMY_NAME);

        // Drive recalculate to completion.
        do {
            $result = $this->recalculator->processChunk(2);
        } while (! $result['done']);

        $this->assertSame('1', get_term_meta($grand->getId(), FolderModel::META_COUNT, true));
        $this->assertSame('50', get_term_meta($grand->getId(), FolderModel::META_SIZE, true));
        $this->assertSame('1', get_term_meta($grand->getId(), FolderModel::META_DISK_FILE_COUNT, true));
        $this->assertSame('50', get_term_meta($grand->getId(), FolderModel::META_DISK_SIZE, true));

        $this->assertSame('2', get_term_meta($child->getId(), FolderModel::META_COUNT, true));
        $this->assertSame('250', get_term_meta($child->getId(), FolderModel::META_SIZE, true));
        $this->assertSame('2', get_term_meta($child->getId(), FolderModel::META_DISK_FILE_COUNT, true));
        $this->assertSame('250', get_term_meta($child->getId(), FolderModel::META_DISK_SIZE, true));

        $this->assertSame('3', get_term_meta($parent->getId(), FolderModel::META_COUNT, true));
        $this->assertSame('350', get_term_meta($parent->getId(), FolderModel::META_SIZE, true));
        $this->assertSame('3', get_term_meta($parent->getId(), FolderModel::META_DISK_FILE_COUNT, true));
        $this->assertSame('350', get_term_meta($parent->getId(), FolderModel::META_DISK_SIZE, true));

        $this->assertSame(3, $this->counters->getGlobalCount());
        $this->assertSame(350, $this->counters->getGlobalSize());
        $this->assertSame(3, $this->counters->getGlobalDiskFileCount());
        $this->assertSame(350, $this->counters->getGlobalDiskSize());
    }

    /**
     * Resync repairs relationships and counters after deletion bypasses hooks.
     *
     * @return void
     */
    public function test_unhooked_deletion_removes_orphans_and_restores_all_counters(): void
    {
        global $wpdb;
        $parent  = $this->repository->create('Parent');
        $child   = $this->repository->create('Child', $parent->getId());
        $deleted = $this->createAttachmentWithSize(100);
        $live    = $this->createAttachmentWithSize(200);
        wp_set_object_terms($deleted, $parent->getId(), TaxonomyService::TAXONOMY_NAME);
        wp_set_object_terms($live, $child->getId(), TaxonomyService::TAXONOMY_NAME);

        // Simulate third-party/direct deletion without WordPress lifecycle hooks.
        $this->assertSame(1, $wpdb->delete($wpdb->posts, ['ID' => $deleted], ['%d']));
        $this->assertSame([$parent->getId()], wp_get_object_terms($deleted, TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']));
        $this->recalculator->reset();
        for ($chunk = 0; $chunk < 30; ++$chunk) {
            $result = $this->recalculator->processChunk(1);
            if ($result['done']) {
                break;
            }
        }
        $this->assertTrue($result['done']);
        $this->assertSame([], wp_get_object_terms($deleted, TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']));
        $this->assertSame([$child->getId()], wp_get_object_terms($live, TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']));
        $this->assertNotNull(get_post($live));

        $parentData = $this->repository->getById($parent->getId())->toArray();
        $childData  = $this->repository->getById($child->getId())->toArray();
        $rootData   = $this->repository->getById(0)->toArray();
        foreach ([$parentData, $childData, $rootData] as $data) {
            $this->assertSame(1, $data['total_media_count']);
            $this->assertSame(200, $data['total_size']);
            $this->assertSame(1, $data['total_disk_file_count']);
            $this->assertSame(200, $data['total_disk_size']);
        }
        $this->assertSame(0, $parentData['media_count']);
        $this->assertSame(1, $childData['media_count']);
        $this->assertSame(0, $rootData['media_count']);
    }

    /**
     * Test recalculate is idempotent — running twice yields the same result
     *
     * @return void
     */
    public function test_idempotent(): void
    {
        $folder = $this->repository->create('Folder');

        $att = $this->createAttachmentWithSize(123);
        wp_set_object_terms($att, $folder->getId(), TaxonomyService::TAXONOMY_NAME);

        do {
            $r = $this->recalculator->processChunk(10);
        } while (! $r['done']);

        $size1  = get_term_meta($folder->getId(), FolderModel::META_SIZE, true);
        $count1 = get_term_meta($folder->getId(), FolderModel::META_COUNT, true);

        // Second pass: reset stack + flag, run again.
        $this->recalculator->reset();
        do {
            $r = $this->recalculator->processChunk(10);
        } while (! $r['done']);

        $this->assertSame($size1, get_term_meta($folder->getId(), FolderModel::META_SIZE, true));
        $this->assertSame($count1, get_term_meta($folder->getId(), FolderModel::META_COUNT, true));
    }

    /**
     * Test reset() clears the stack and the initialized flag
     *
     * @return void
     */
    public function test_reset_clears_state(): void
    {
        update_option(CountersRecalculator::OPT_STACK, [1, 2, 3]);
        update_option(CountersRecalculator::OPT_INITIALIZED, '1');

        $this->recalculator->reset();

        $this->assertFalse(get_option(CountersRecalculator::OPT_STACK));
        $this->assertFalse(get_option(CountersRecalculator::OPT_INITIALIZED));
    }

    /**
     * Test the first pass backfills dedicated attachment filesize meta.
     *
     * @return void
     */
    public function test_first_pass_backfills_attachment_filesizes(): void
    {
        $attachmentId = $this->createAttachmentWithSize(321);
        $this->assertSame('', get_post_meta($attachmentId, Database::ATTACHMENT_FILESIZE_META, true));

        do {
            $result = $this->recalculator->processChunk(1);
        } while (! $result['done']);

        $this->assertSame(
            '321',
            get_post_meta($attachmentId, Database::ATTACHMENT_FILESIZE_META, true)
        );
        $this->assertSame('1', get_option(CountersRecalculator::OPT_STORAGE_INITIALIZED));
    }

    /**
     * Test ensureFolderCountersInitialized normalizes legacy terms
     *
     * @return void
     */
    public function test_first_chunk_normalizes_meta_for_existing_terms(): void
    {
        // Insert a term via raw WP API — no meta initialization.
        $result = wp_insert_term('Legacy', TaxonomyService::TAXONOMY_NAME);
        $this->assertIsArray($result);
        $termId = (int) $result['term_id'];

        $this->assertSame('', get_term_meta($termId, FolderModel::META_SIZE, true));
        $this->assertSame('', get_term_meta($termId, FolderModel::META_COUNT, true));

        do {
            $r = $this->recalculator->processChunk(10);
        } while (! $r['done']);

        $this->assertSame('0', get_term_meta($termId, FolderModel::META_SIZE, true));
        $this->assertSame('0', get_term_meta($termId, FolderModel::META_COUNT, true));
    }

    /**
     * Create attachment with filesize meta
     *
     * @param int $fileSize Size in bytes.
     *
     * @return int Attachment ID.
     */
    private function createAttachmentWithSize(int $fileSize): int
    {
        $attachmentId = $this->factory()->attachment->create();
        $path         = wp_tempnam('foldsnap-recalculate.bin');
        if (! is_string($path)) {
            $this->fail('Unable to create attachment fixture.');
        }
        file_put_contents($path, str_repeat('x', $fileSize));
        $this->files[] = $path;
        update_attached_file($attachmentId, $path);
        return $attachmentId;
    }
}
