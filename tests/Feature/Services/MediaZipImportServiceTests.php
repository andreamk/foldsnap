<?php

/**
 * Tests for ZIP imports into FoldSnap folders.
 *
 * @package FoldSnap\Tests\Feature\Services
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Feature\Services;

use FoldSnap\Services\FolderCounterService;
use FoldSnap\Services\FolderRepository;
use FoldSnap\Services\Integrations\UploadService;
use FoldSnap\Services\MediaFolderAssignmentService;
use FoldSnap\Services\MediaZipImportService;
use FoldSnap\Services\TaxonomyService;
use InvalidArgumentException;
use WP_UnitTestCase;
use ZipArchive;

class MediaZipImportServiceTests extends WP_UnitTestCase
{
    private FolderRepository $folders;
    private MediaZipImportService $importer;
    private string $archivePath;

    /**
     * Configure the archive and WordPress upload services.
     *
     * @return void
     */
    public function setUp(): void
    {
        parent::setUp();
        if (!class_exists(ZipArchive::class)) {
            $this->markTestSkipped('The PHP ZIP extension is required.');
        }
        wp_set_current_user(self::factory()->user->create(['role' => 'author']));
        require_once ABSPATH . 'wp-admin/includes/file.php';
        $this->archivePath = (string) wp_tempnam('foldsnap-import-test.zip');
        $counters          = new FolderCounterService();
        $this->folders     = new FolderRepository($counters);
        $this->importer    = new MediaZipImportService($this->folders, new MediaFolderAssignmentService($this->folders, $counters), new UploadService());
    }

    /**
     * Remove the temporary archive.
     *
     * @return void
     */
    public function tearDown(): void
    {
        if (isset($this->archivePath)) {
            wp_delete_file($this->archivePath);
        }
        parent::tearDown();
    }

    /**
     * Import direct and nested media, retaining a matching folder and an empty one.
     *
     * @return void
     */
    public function test_import_preserves_hierarchy_and_reports_skipped_files(): void
    {
        $destination = $this->folders->create('Upload destination');
        $album       = $this->folders->create('Album', $destination->getId());
        $archive     = new ZipArchive();
        $this->assertTrue($archive->open($this->archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $fixture = dirname(__DIR__, 2) . '/fixtures/foldsnap-variants.png';
        $this->assertTrue($archive->addFromString('unreadable.png', 'This is not an image.'));
        $this->assertTrue($archive->addFile($fixture, 'cover.png'));
        $this->assertTrue($archive->addFile($fixture, 'Album/Photos/photo.png'));
        $this->assertTrue($archive->addEmptyDir('Album/Empty'));
        $this->assertTrue($archive->addFromString('unsupported.foldsnap-test', 'Unsupported format'));
        $this->assertTrue($archive->addFromString('__MACOSX/._cover.png', 'AppleDouble metadata'));
        $this->assertTrue($archive->close());

        $author = get_current_user_id();
        try {
            $result = $this->importer->import($this->archivePath, $destination->getId());
            $this->assertSame(2, $result['imported']);
            $this->assertSame(2, $result['folders_created']);
            $this->assertSame(['unreadable.png', 'unsupported.foldsnap-test'], $result['skipped']);
            $this->assertSame([$album->getId()], $result['changed_parent_ids']);
            $photos = $this->folders->findByName('Photos', $album->getId());
            $this->assertNotNull($photos);
            $this->assertNotNull($this->folders->findByName('Empty', $album->getId()));
            $this->assertSame(2, $this->folders->getById($destination->getId())?->getTotalMediaCount());

            $attachments = get_posts(['post_type' => 'attachment', 'post_status' => 'inherit', 'author' => $author]);
            $actual      = [];
            foreach ($attachments as $attachment) {
                $actual[$attachment->post_title] = wp_get_object_terms($attachment->ID, TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']);
                $this->assertArrayHasKey('thumbnail', wp_get_attachment_metadata($attachment->ID)['sizes']);
            }
            ksort($actual);
            $this->assertSame(['cover' => [$destination->getId()], 'photo' => [$photos->getId()]], $actual);
        } finally {
            foreach (get_posts(['post_type' => 'attachment', 'post_status' => 'inherit', 'author' => $author]) as $attachment) {
                wp_delete_attachment($attachment->ID, true);
            }
            do_action('foldsnap_flush_attachment_counters');
        }
    }

    /**
     * Validate all paths before creating even the first folder.
     *
     * @return void
     */
    public function test_unsafe_path_rejects_the_archive_before_writing_folders(): void
    {
        $destination = $this->folders->create('Upload destination');
        $archive     = new ZipArchive();
        $this->assertTrue($archive->open($this->archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $this->assertTrue($archive->addEmptyDir('Valid'));
        $this->assertTrue($archive->addFromString('parent/../note.txt', 'Note'));
        $this->assertTrue($archive->close());

        try {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('unsafe file or folder path');
            $this->importer->import($this->archivePath, $destination->getId());
        } finally {
            $this->assertSame([], $this->folders->getByParents([$destination->getId()])[$destination->getId()]);
        }
    }

    /**
     * Reject more than 100 entries even when all files share one folder.
     *
     * @return void
     */
    public function test_entry_limit_rejects_archive_before_writing_folders(): void
    {
        $destination = $this->folders->create('Upload destination');
        $archive     = new ZipArchive();
        $this->assertTrue($archive->open($this->archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        for ($index = 0; $index <= 100; ++$index) {
            $this->assertTrue($archive->addFromString("Album/file-$index.txt", 'Document'));
        }
        $this->assertTrue($archive->close());

        try {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('at most 100 entries');
            $this->importer->import($this->archivePath, $destination->getId());
        } finally {
            $this->assertSame([], $this->folders->getByParents([$destination->getId()])[$destination->getId()]);
        }
    }
}
