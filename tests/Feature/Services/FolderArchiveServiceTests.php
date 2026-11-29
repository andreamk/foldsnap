<?php

/**
 * Tests for recursive folder ZIP archives.
 *
 * @package FoldSnap\Tests\Feature\Services
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Feature\Services;

use FoldSnap\Services\FolderArchiveService;
use FoldSnap\Services\FolderCounterService;
use FoldSnap\Services\FolderRepository;
use FoldSnap\Services\MediaFolderAssignmentService;
use FoldSnap\Services\TaxonomyService;
use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use WP_UnitTestCase;
use ZipArchive;

class FolderArchiveServiceTests extends WP_UnitTestCase
{
    private FolderRepository $repository;
    private MediaFolderAssignmentService $assignments;
    private FolderArchiveService $archives;

    /** @var string[] */
    private array $temporaryFiles = [];
    private string $temporaryDirectory;

    /**
     * Set up the folder services.
     *
     * @return void
     */
    public function setUp(): void
    {
        parent::setUp();
        TaxonomyService::register();
        wp_set_current_user(self::factory()->user->create(['role' => 'author']));
        $counters                 = new FolderCounterService();
        $this->repository         = new FolderRepository($counters);
        $this->assignments        = new MediaFolderAssignmentService($this->repository, $counters);
        $this->archives           = new FolderArchiveService($this->repository);
        $this->temporaryDirectory = trailingslashit(get_temp_dir()) . 'foldsnap-archive-tests-' . wp_generate_uuid4();
        wp_mkdir_p($this->temporaryDirectory);
    }

    /**
     * Remove source and archive files created by a test.
     *
     * @return void
     */
    public function tearDown(): void
    {
        foreach ($this->temporaryFiles as $path) {
            if (file_exists($path)) {
                wp_delete_file($path);
            }
        }
        $this->temporaryFiles = [];

        if (is_dir($this->temporaryDirectory)) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator(
                    $this->temporaryDirectory,
                    RecursiveDirectoryIterator::SKIP_DOTS
                ),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($iterator as $item) {
                if ($item->isDir()) {
                    rmdir($item->getPathname());
                } else {
                    wp_delete_file($item->getPathname());
                }
            }
            rmdir($this->temporaryDirectory);
        }

        wp_set_current_user(0);
        parent::tearDown();
    }

    /**
     * Cold-cache previews load attachment metadata together rather than per file.
     *
     * @return void
     */
    public function test_archive_preview_queries(): void
    {
        $folder = $this->repository->create('Cold preview');
        $ids    = [];
        for ($index = 0; $index < 3; ++$index) {
            $ids[] = $this->createFileAttachment('file-' . $index . '.txt', 'abc');
        }
        $this->assignments->assign($folder->getId(), $ids);
        foreach ($ids as $id) {
            wp_cache_delete($id, 'post_meta');
        }
        global $wpdb;
        $reads = 0;
        $track = static function (string $query) use (&$reads, $wpdb): string {
            if (str_starts_with($query, 'SELECT') && str_contains($query, $wpdb->postmeta) && str_contains($query, 'meta_value')) {
                ++$reads;
            }
            return $query;
        };
        add_filter('query', $track);
        try {
            $summary = $this->archives->getDownloadSummary($folder->getId());
        } finally {
            remove_filter('query', $track);
        }
        $this->assertSame(['file_count' => 3, 'total_size' => 9, 'skipped_count' => 0], $summary);
        $this->assertSame(1, $reads);
    }

    /**
     * Test summaries match ZIP files for both modes and both folder scopes.
     *
     * @return void
     */
    public function test_archive_summary(): void
    {
        $folder   = $this->repository->create('Preview');
        $child    = $this->repository->create('Child', $folder->getId());
        $directId = $this->createFileAttachment('photo.jpg', 'root');
        $nestedId = $this->createFileAttachment('nested.txt', 'nested');
        $path     = get_attached_file($directId);
        $this->assertIsString($path);
        file_put_contents(dirname($path) . '/photo-small.jpg', 'small');
        wp_update_attachment_metadata($directId, [
            'file'  => 'photo.jpg',
            'sizes' => [
                'thumbnail' => [
                    'file'   => 'photo-small.jpg',
                    'width'  => 150,
                    'height' => 150,
                ],
            ],
        ]);
        $this->assignments->assign($folder->getId(), [$directId]);
        $this->assignments->assign($child->getId(), [$nestedId]);

        foreach ([['originals', false, 1, 4], ['originals', true, 2, 10], ['all', false, 2, 9], ['all', true, 3, 15]] as [$mode, $recursive, $count, $bytes]) {
            $summary = $this->archives->getDownloadSummary($folder->getId(), $mode, $recursive);
            $this->assertSame(['file_count' => $count, 'total_size' => $bytes, 'skipped_count' => 0], $summary);
            $result                 = $this->archives->createArchive($folder->getId(), $mode, $recursive);
            $this->temporaryFiles[] = $result['path'];
            $zip                    = new ZipArchive();
            $this->assertTrue($zip->open($result['path']));
            $zipCount = 0;
            $zipBytes = 0;
            for ($index = 0; $index < $zip->numFiles; ++$index) {
                $stat = $zip->statIndex($index);
                $this->assertIsArray($stat);
                if (str_ends_with($stat['name'], '/')) {
                    continue;
                }
                ++$zipCount;
                $zipBytes += $stat['size'];
                if (! $recursive) {
                    $this->assertStringNotContainsString('/Child/', $stat['name']);
                }
            }
            $zip->close();
            $this->assertSame($summary['file_count'], $zipCount);
            $this->assertSame($summary['total_size'], $zipBytes);
        }
    }

    /**
     * Test recursive archives preserve folder hierarchy and direct media placement.
     *
     * @return void
     */
    public function test_recursive_archive(): void
    {
        $root  = $this->repository->create('Client');
        $child = $this->repository->create('Photos', $root->getId());
        $this->repository->create('Empty', $child->getId());
        $rootAttachment  = $this->createFileAttachment('contract.txt', 'contract');
        $childAttachment = $this->createFileAttachment('photo.jpg', 'photo');
        $this->assignments->assign($root->getId(), [$rootAttachment]);
        $this->assignments->assign($child->getId(), [$childAttachment]);

        $result                 = $this->archives->createArchive($root->getId());
        $this->temporaryFiles[] = $result['path'];
        $entries                = $this->getArchiveEntries($result['path']);

        $this->assertSame('Client-originals.zip', $result['download_name']);
        $this->assertSame(2, $result['file_count']);
        $this->assertSame(0, $result['skipped_count']);
        $this->assertSame(
            [
                'Client/',
                'Client/Photos/',
                'Client/Photos/Empty/',
                'Client/Photos/photo.jpg',
                'Client/contract.txt',
            ],
            $entries
        );
    }

    /**
     * Test duplicate basenames are retained with deterministic suffixes.
     *
     * @return void
     */
    public function test_archive_keeps_duplicate_filenames(): void
    {
        $folder = $this->repository->create('Duplicates');
        $first  = $this->createFileAttachment('one/shared.txt', 'first');
        $second = $this->createFileAttachment('two/shared.txt', 'second');
        $this->assignments->assign($folder->getId(), [$first, $second]);

        $result                 = $this->archives->createArchive($folder->getId());
        $this->temporaryFiles[] = $result['path'];

        $this->assertSame(
            [
                'Duplicates/',
                'Duplicates/shared-2.txt',
                'Duplicates/shared.txt',
            ],
            $this->getArchiveEntries($result['path'])
        );
    }

    /**
     * Test missing local files are skipped while the folder remains downloadable.
     *
     * @return void
     */
    public function test_archive_skips_missing_attachment_files(): void
    {
        $folder       = $this->repository->create('Remote');
        $attachmentId = self::factory()->attachment->create();
        update_attached_file($attachmentId, '/missing/remote-file.jpg');
        $this->assignments->assign($folder->getId(), [$attachmentId]);

        $result                 = $this->archives->createArchive($folder->getId());
        $this->temporaryFiles[] = $result['path'];

        $this->assertSame(0, $result['file_count']);
        $this->assertSame(1, $result['skipped_count']);
        $this->assertSame(['Remote/'], $this->getArchiveEntries($result['path']));
    }

    /**
     * Test all-files mode includes the deduplicated physical manifest.
     *
     * @return void
     */
    public function test_archive_variants(): void
    {
        $folder    = $this->repository->create('Images');
        $directory = $this->temporaryDirectory . '/image';
        wp_mkdir_p($directory);
        foreach (['photo.jpg', 'photo-scaled.jpg', 'photo-150x150.jpg', 'photo-backup.jpg'] as $filename) {
            file_put_contents($directory . '/' . $filename, $filename);
        }

        $attachmentId = self::factory()->attachment->create(['post_mime_type' => 'image/jpeg']);
        update_attached_file($attachmentId, $directory . '/photo-scaled.jpg');
        wp_update_attachment_metadata(
            $attachmentId,
            [
                'file'           => 'photo-scaled.jpg',
                'original_image' => 'photo.jpg',
                'sizes'          => [
                    'thumbnail' => [
                        'file'   => 'photo-150x150.jpg',
                        'width'  => 150,
                        'height' => 150,
                    ],
                ],
            ]
        );
        update_post_meta(
            $attachmentId,
            '_wp_attachment_backup_sizes',
            ['full-orig' => ['file' => 'photo-backup.jpg']]
        );
        $this->assignments->assign($folder->getId(), [$attachmentId]);

        $originals              = $this->archives->createArchive(
            $folder->getId(),
            FolderArchiveService::MODE_ORIGINALS
        );
        $this->temporaryFiles[] = $originals['path'];
        $this->assertSame(
            [
                'Images/',
                'Images/photo.jpg',
            ],
            $this->getArchiveEntries($originals['path'])
        );

        $result                 = $this->archives->createArchive($folder->getId(), FolderArchiveService::MODE_ALL);
        $this->temporaryFiles[] = $result['path'];

        $this->assertSame('Images-all-files.zip', $result['download_name']);
        $this->assertSame(4, $result['file_count']);
        $this->assertSame(
            [
                'Images/',
                'Images/photo-150x150.jpg',
                'Images/photo-backup.jpg',
                'Images/photo-scaled.jpg',
                'Images/photo.jpg',
            ],
            $this->getArchiveEntries($result['path'])
        );
    }

    /**
     * Test Root is not accepted as a downloadable folder.
     *
     * @return void
     */
    public function test_archive_rejects_root(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->archives->createArchive(0);
    }

    /**
     * Test unknown archive modes are rejected.
     *
     * @return void
     */
    public function test_archive_rejects_unknown_mode(): void
    {
        $folder = $this->repository->create('Folder');
        $this->expectException(InvalidArgumentException::class);
        $this->archives->createArchive($folder->getId(), 'invalid');
    }

    /**
     * Test a missing term cannot produce an archive.
     *
     * @return void
     */
    public function test_archive_rejects_missing_folder(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->archives->createArchive(999999);
    }

    /**
     * Create an attachment backed by a real temporary upload file.
     *
     * @param string $relativePath Relative path below the test directory.
     * @param string $contents     File contents.
     *
     * @return int Attachment ID.
     */
    private function createFileAttachment(string $relativePath, string $contents): int
    {
        $path = $this->temporaryDirectory . '/' . wp_generate_uuid4() . '/' . $relativePath;
        wp_mkdir_p(dirname($path));
        file_put_contents($path, $contents);

        $attachmentId = self::factory()->attachment->create(
            ['post_mime_type' => 'application/octet-stream']
        );
        update_attached_file($attachmentId, $path);
        return $attachmentId;
    }

    /**
     * Read and sort every entry name from a ZIP archive.
     *
     * @param string $path ZIP path.
     *
     * @return string[] Entry names.
     */
    private function getArchiveEntries(string $path): array
    {
        $archive = new ZipArchive();
        $this->assertTrue($archive->open($path));
        $entries = [];
        for ($index = 0; $index < $archive->numFiles; ++$index) {
            $name = $archive->getNameIndex($index);
            if (is_string($name)) {
                $entries[] = $name;
            }
        }
        $archive->close();
        sort($entries);
        return $entries;
    }
}
