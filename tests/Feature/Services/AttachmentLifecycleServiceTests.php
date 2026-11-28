<?php

/**
 * Tests for AttachmentLifecycleService
 *
 * @package FoldSnap\Tests\Feature\Services
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Feature\Services;

use FoldSnap\Models\FolderModel;
use FoldSnap\Models\RootCountersModel;
use FoldSnap\Services\AttachmentLifecycleService;
use FoldSnap\Services\Database;
use FoldSnap\Services\FolderCounterService;
use FoldSnap\Services\FolderRepository;
use FoldSnap\Services\MediaFolderAssignmentService;
use FoldSnap\Services\TaxonomyService;
use FoldSnap\Tests\TestsUtils\ReflectionTestHelper;
use WP_UnitTestCase;

class AttachmentLifecycleServiceTests extends WP_UnitTestCase
{
    private FolderCounterService $counters;
    private FolderRepository $repository;
    private MediaFolderAssignmentService $assignments;
    private AttachmentLifecycleService $service;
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
        $this->counters    = new FolderCounterService();
        $this->repository  = new FolderRepository($this->counters);
        $this->assignments = new MediaFolderAssignmentService($this->repository, $this->counters);
        $this->service     = new AttachmentLifecycleService($this->counters, $this->assignments);

        $userId = self::factory()->user->create(['role' => 'administrator']);
        wp_set_current_user($userId);
    }

    /**
     * Tear down — clean global counter options
     *
     * @return void
     */
    public function tearDown(): void
    {
        foreach ($this->files as $file) {
            wp_delete_file($file);
        }
        delete_option(RootCountersModel::OPTION_NAME);
        ReflectionTestHelper::resetSingleton(RootCountersModel::class);
        unset(
            $_POST[AttachmentLifecycleService::UPLOAD_FOLDER_FIELD],
            $_POST[AttachmentLifecycleService::UPLOAD_NONCE_FIELD]
        );
        parent::tearDown();
    }

    /**
     * Test new uploads bump the global Root counters
     *
     * @return void
     */
    public function test_metadata_generated_increments_root_counters(): void
    {
        $att = $this->createAttachmentWithFile(1234);

        $this->service->onMetadataGenerated(['filesize' => 1234], $att, 'create');
        ReflectionTestHelper::invokeMethod($this->service, 'flush');

        $this->assertSame(1, $this->counters->getGlobalCount());
        $this->assertSame(1234, $this->counters->getGlobalSize());
    }

    /**
     * Test regenerations (context !== 'create') do NOT bump counters
     *
     * @return void
     */
    public function test_regeneration_does_not_increment(): void
    {
        $att = $this->createAttachmentWithFile(999);
        (new \FoldSnap\Services\AttachmentStorageService())->refreshStoredMetrics($att);

        $this->service->onMetadataGenerated(['filesize' => 999], $att, 'update');
        ReflectionTestHelper::invokeMethod($this->service, 'flush');

        $this->assertSame(0, $this->counters->getGlobalCount());
        $this->assertSame(0, $this->counters->getGlobalSize());
    }

    /**
     * Test deleting an unassigned attachment subtracts only from Root
     *
     * @return void
     */
    public function test_delete_unassigned_attachment_decrements_only_root(): void
    {
        $this->counters->setRoot(5000, 3, 3, 5000);

        $att = $this->createAttachmentWithFile(500);
        (new \FoldSnap\Services\AttachmentStorageService())->refreshStoredMetrics($att);

        $this->service->onAttachmentDelete($att);
        ReflectionTestHelper::invokeMethod($this->service, 'flush');

        $this->assertSame(2, $this->counters->getGlobalCount());
        $this->assertSame(4500, $this->counters->getGlobalSize());
    }

    /**
     * Test deleting an assigned attachment subtracts from chain AND Root
     *
     * @return void
     */
    public function test_delete_assigned_attachment_decrements_chain_and_root(): void
    {
        $parent = $this->repository->create('Parent');
        $child  = $this->repository->create('Child', $parent->getId());

        $att = $this->createAttachmentWithFile(800);
        (new \FoldSnap\Services\AttachmentStorageService())->refreshStoredMetrics($att);
        $this->assignments->assign($child->getId(), [$att]);

        // Pre-state: chain has the media, Root global is 1/800 (set by us
        // since lifecycle hooks don't fire in unit tests).
        $this->counters->setRoot(800, 1, 1, 800);

        $this->service->onAttachmentDelete($att);
        ReflectionTestHelper::invokeMethod($this->service, 'flush');

        $this->assertSame(0, $this->counters->getGlobalCount());
        $this->assertSame(0, $this->counters->getGlobalSize());

        $this->assertSame('0', get_term_meta($child->getId(), FolderModel::META_COUNT, true));
        $this->assertSame('0', get_term_meta($child->getId(), FolderModel::META_SIZE, true));
        $this->assertSame('0', get_term_meta($parent->getId(), FolderModel::META_COUNT, true));
        $this->assertSame('0', get_term_meta($parent->getId(), FolderModel::META_SIZE, true));
    }

    /**
     * Test an async upload is assigned to the requested folder after metadata generation.
     *
     * @return void
     */
    public function test_upload_is_assigned_to_requested_folder(): void
    {
        $folder = $this->repository->create('Uploads');
        $att    = $this->createAttachmentWithFile(2048);

        $_POST[AttachmentLifecycleService::UPLOAD_FOLDER_FIELD] = (string) $folder->getId();
        $_POST[AttachmentLifecycleService::UPLOAD_NONCE_FIELD]  = wp_create_nonce(
            AttachmentLifecycleService::UPLOAD_NONCE_ACTION
        );

        $this->service->onAttachmentAdded($att);
        $this->service->onMetadataGenerated(['filesize' => 2048], $att, 'create');
        ReflectionTestHelper::invokeMethod($this->service, 'flush');

        $terms = wp_get_object_terms($att, TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']);
        $this->assertSame([$folder->getId()], array_map('intval', $terms));
        $this->assertSame('2048', get_post_meta($att, Database::ATTACHMENT_FILESIZE_META, true));
        $this->assertSame('1', get_term_meta($folder->getId(), FolderModel::META_COUNT, true));
        $this->assertSame('2048', get_term_meta($folder->getId(), FolderModel::META_SIZE, true));
        $this->assertSame(1, $this->counters->getGlobalCount());
        $this->assertSame(2048, $this->counters->getGlobalSize());
    }

    /**
     * Test an invalid upload nonce leaves the attachment in Root.
     *
     * @return void
     */
    public function test_upload_with_invalid_nonce_stays_in_root(): void
    {
        $folder = $this->repository->create('Uploads');
        $att    = $this->createAttachmentWithFile(100);

        $_POST[AttachmentLifecycleService::UPLOAD_FOLDER_FIELD] = (string) $folder->getId();
        $_POST[AttachmentLifecycleService::UPLOAD_NONCE_FIELD]  = 'invalid';

        $this->service->onAttachmentAdded($att);
        $this->service->onMetadataGenerated(['filesize' => 100], $att, 'create');
        ReflectionTestHelper::invokeMethod($this->service, 'flush');

        $terms = wp_get_object_terms($att, TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']);
        $this->assertSame([], $terms);
        $this->assertSame('0', get_term_meta($folder->getId(), FolderModel::META_COUNT, true));
    }

    /**
     * Test multiple additions in one request batch into a single Root update
     *
     * @return void
     */
    public function test_multiple_additions_batched(): void
    {
        $a = $this->createAttachmentWithFile(100);
        $b = $this->createAttachmentWithFile(200);
        $c = $this->createAttachmentWithFile(300);

        $this->service->onMetadataGenerated(['filesize' => 100], $a, 'create');
        $this->service->onMetadataGenerated(['filesize' => 200], $b, 'create');
        $this->service->onMetadataGenerated(['filesize' => 300], $c, 'create');
        ReflectionTestHelper::invokeMethod($this->service, 'flush');

        $this->assertSame(3, $this->counters->getGlobalCount());
        $this->assertSame(600, $this->counters->getGlobalSize());
        $this->assertSame(3, $this->counters->getGlobalDiskFileCount());
        $this->assertSame(600, $this->counters->getGlobalDiskSize());
    }

    /**
     * Create an attachment backed by a physical file.
     *
     * @param int $size File size.
     *
     * @return int
     */
    private function createAttachmentWithFile(int $size): int
    {
        $attachmentId = $this->factory()->attachment->create();
        $path         = wp_tempnam('foldsnap-lifecycle.bin');
        if (! is_string($path)) {
            $this->fail('Unable to create attachment fixture.');
        }
        file_put_contents($path, str_repeat('x', $size));
        $this->files[] = $path;
        update_attached_file($attachmentId, $path);
        return $attachmentId;
    }
}
