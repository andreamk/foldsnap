<?php

/**
 * Tests for attachment-owned physical storage discovery.
 *
 * @package FoldSnap\Tests\Feature\Services
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Feature\Services;

use FoldSnap\Services\AttachmentStorageService;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use WP_UnitTestCase;

class AttachmentStorageServiceTests extends WP_UnitTestCase
{
    private string $directory;

    /**
     * Create an isolated attachment directory.
     *
     * @return void
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->directory = trailingslashit(get_temp_dir()) . 'foldsnap-storage-' . wp_generate_uuid4();
        wp_mkdir_p($this->directory);
    }

    /**
     * Remove every physical fixture.
     *
     * @return void
     */
    public function tearDown(): void
    {
        if (is_dir($this->directory)) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->directory, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($iterator as $item) {
                if ($item->isDir()) {
                    rmdir($item->getPathname());
                } else {
                    wp_delete_file($item->getPathname());
                }
            }
            rmdir($this->directory);
        }
        parent::tearDown();
    }

    /**
     * Test original, current full, generated, and editor backup files are deduplicated and measured.
     *
     * @return void
     */
    public function test_snapshot_measures_every_attachment_file(): void
    {
        $files = [
            'photo.jpg'         => 'original-file',
            'photo-scaled.jpg'  => 'current-full',
            'photo-150x150.jpg' => 'thumbnail',
            'photo-backup.jpg'  => 'editor-backup',
        ];
        foreach ($files as $filename => $contents) {
            file_put_contents($this->directory . '/' . $filename, $contents);
        }

        $attachmentId = self::factory()->attachment->create();
        update_attached_file($attachmentId, $this->directory . '/photo-scaled.jpg');
        wp_update_attachment_metadata(
            $attachmentId,
            [
                'file'           => 'photo-scaled.jpg',
                'original_image' => 'photo.jpg',
                'sizes'          => [
                    'thumbnail' => [
                        'file'      => 'photo-150x150.jpg',
                        'width'     => 150,
                        'height'    => 150,
                        'mime-type' => 'image/jpeg',
                    ],
                ],
            ]
        );
        update_post_meta(
            $attachmentId,
            '_wp_attachment_backup_sizes',
            [
                'full-orig' => [
                    'file'   => 'photo-backup.jpg',
                    'width'  => 1200,
                    'height' => 800,
                ],
            ]
        );

        $snapshot = (new AttachmentStorageService())->getSnapshot($attachmentId);

        $this->assertSame(strlen('original-file'), $snapshot['original_size']);
        $this->assertSame(4, $snapshot['disk_file_count']);
        $this->assertSame(array_sum(array_map('strlen', $files)), $snapshot['disk_size']);
        $this->assertCount(4, $snapshot['files']);
        $this->assertSame('photo.jpg', $snapshot['original']['filename']);
    }

    /**
     * Test duplicate manifest paths are counted once and missing files are excluded from disk totals.
     *
     * @return void
     */
    public function test_snapshot_deduplicates_paths_and_excludes_missing_files(): void
    {
        file_put_contents($this->directory . '/photo.jpg', 'original');
        $attachmentId = self::factory()->attachment->create();
        update_attached_file($attachmentId, $this->directory . '/photo.jpg');
        wp_update_attachment_metadata(
            $attachmentId,
            [
                'file'  => 'photo.jpg',
                'sizes' => [
                    'duplicate' => ['file' => 'photo.jpg'],
                    'missing'   => ['file' => 'missing.jpg'],
                ],
            ]
        );

        $snapshot = (new AttachmentStorageService())->getSnapshot($attachmentId);

        $this->assertCount(2, $snapshot['files']);
        $this->assertSame(1, $snapshot['disk_file_count']);
        $this->assertSame(strlen('original'), $snapshot['disk_size']);
    }

    /**
     * Test editor full-orig backup is used when original_image is absent.
     *
     * @return void
     */
    public function test_snapshot_uses_editor_original_backup_as_original(): void
    {
        file_put_contents($this->directory . '/edited.jpg', 'edited');
        file_put_contents($this->directory . '/uploaded.jpg', 'uploaded-original');
        $attachmentId = self::factory()->attachment->create();
        update_attached_file($attachmentId, $this->directory . '/edited.jpg');
        update_post_meta(
            $attachmentId,
            '_wp_attachment_backup_sizes',
            ['full-orig' => ['file' => 'uploaded.jpg']]
        );

        $storage  = new AttachmentStorageService();
        $snapshot = $storage->getSnapshot($attachmentId);
        $metrics  = $storage->refreshStoredMetrics($attachmentId);

        $this->assertSame('uploaded.jpg', $snapshot['original']['filename']);
        $this->assertSame(strlen('uploaded-original'), $metrics['original_size']);
        $this->assertSame('2', get_post_meta($attachmentId, AttachmentStorageService::META_DISK_FILE_COUNT, true));
        $this->assertSame(
            (string) (strlen('edited') + strlen('uploaded-original')),
            get_post_meta($attachmentId, AttachmentStorageService::META_DISK_SIZE, true)
        );
    }
}
