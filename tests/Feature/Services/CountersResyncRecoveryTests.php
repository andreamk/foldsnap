<?php

/**
 * Resync recovery from deliberately incorrect persisted state.
 *
 * Expected values come from fixture memberships and physical files, never from
 * the stored counters or the production storage/aggregation implementation.
 *
 * @package FoldSnap\Tests\Feature\Services
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Feature\Services;

use FoldSnap\Models\FolderModel;
use FoldSnap\Models\RootCountersModel;
use FoldSnap\Services\AttachmentStorageService;
use FoldSnap\Services\CountersRecalculator;
use FoldSnap\Services\FolderCounterService;
use FoldSnap\Services\FolderRepository;
use FoldSnap\Services\TaxonomyService;
use FoldSnap\Tests\TestsUtils\ReflectionTestHelper;
use WP_UnitTestCase;

class CountersResyncRecoveryTests extends WP_UnitTestCase
{
    private string $directory;
    private FolderRepository $repository;
    /** @var array<string,int> Named fixture folders. */
    private array $folders = [];
    /** @var array<int,int> Expected folder ID => parent ID. */
    private array $parents = [];
    /** @var array<int,array{folder:int,original:string,files:string[],exists:bool}> */
    private array $media = [];
    /** @var string[] All created files, including files deliberately removed. */
    private array $files = [];

    /**
     * Build an established library with nested, empty, unrelated and Root media.
     *
     * @return void
     */
    public function setUp(): void
    {
        parent::setUp();
        TaxonomyService::register();
        ReflectionTestHelper::resetSingleton(RootCountersModel::class);
        $this->repository = new FolderRepository(new FolderCounterService());
        $this->directory  = trailingslashit(get_temp_dir()) . 'foldsnap-recovery-' . wp_generate_uuid4();
        $this->assertTrue(wp_mkdir_p($this->directory));
        foreach (
            [
                'parent' => null,
                'child'  => 'parent',
                'grand'  => 'child',
                'empty'  => 'parent',
                'other'  => null,
            ] as $name => $parentName
        ) {
            $parent               = null === $parentName ? 0 : $this->folders[$parentName];
            $id                   = $this->repository->create($name, $parent)->getId();
            $this->folders[$name] = $id;
            $this->parents[$id]   = $parent;
        }
        $this->createMedia($this->folders['parent'], 101, 53, 17, 31);
        $this->createMedia($this->folders['child'], 211, null, 19);
        $this->createMedia($this->folders['grand'], 307);
        $this->createMedia(0, 401, null, 23);
        $this->createMedia($this->folders['other'], 29);
        $this->resync(2);
        $this->assertRecoveredState();
    }

    /**
     * Restore persisted state through rollback and remove every fixture file.
     *
     * @return void
     */
    public function tearDown(): void
    {
        foreach ($this->files as $path) {
            wp_delete_file($path);
        }
        if (isset($this->directory) && is_dir($this->directory)) {
            rmdir($this->directory);
        }
        ReflectionTestHelper::resetSingleton(RootCountersModel::class);
        parent::tearDown();
    }

    /**
     * Every derived field starts wrong, including cached values from a prior run.
     *
     * @return void
     */
    public function test_resync_rebuilds_all_corrupted_counters_and_storage_snapshots(): void
    {
        $this->corruptAll();
        $this->resync(1);
        $this->assertRecoveredState();
    }

    /**
     * Each persisted field must be repairable independently of the others.
     *
     * @dataProvider corruptStates
     *
     * @param string          $target Persisted field to corrupt.
     * @param int|string|null $value  Wrong value, or null to remove the field.
     *
     * @return void
     */
    public function test_resync_repairs_each_corrupt_persisted_field(string $target, int|string|null $value): void
    {
        global $wpdb;
        [
            $scope,
            $key,
        ] = array_pad(explode(':', $target, 2), 2, '');
        if ('native' === $scope) {
            $this->assertIsInt($value);
            foreach (array_keys($this->parents) as $id) {
                $wpdb->update($wpdb->term_taxonomy, ['count' => $value], ['term_id' => $id]);
            }
            clean_term_cache(array_keys($this->parents), TaxonomyService::TAXONOMY_NAME);
        } elseif ('folder' === $scope) {
            foreach (array_keys($this->parents) as $id) {
                if (null === $value) {
                    delete_term_meta($id, $key);
                } else {
                    update_term_meta($id, $key, $value);
                }
            }
        } elseif ('attachment' === $scope) {
            foreach (array_keys($this->media) as $id) {
                if (null === $value) {
                    delete_post_meta($id, $key);
                } else {
                    update_post_meta($id, $key, $value);
                }
            }
        } elseif ('root' === $scope) {
            $values = RootCountersModel::getInstance()->toArray();
            if (null === $value) {
                unset($values[$key]);
            } else {
                $values[$key] = $value;
            }
            $encoded = wp_json_encode($values);
            $this->assertIsString($encoded);
            update_option(RootCountersModel::OPTION_NAME, $encoded, false);
            ReflectionTestHelper::resetSingleton(RootCountersModel::class);
        } else {
            $this->assertSame('root-option', $scope);
            if (null === $value) {
                delete_option(RootCountersModel::OPTION_NAME);
            } else {
                update_option(RootCountersModel::OPTION_NAME, $value, false);
            }
            ReflectionTestHelper::resetSingleton(RootCountersModel::class);
        }
        $this->resync(1);
        $this->assertRecoveredState();
    }

    /**
     * Valid database values can still be stale; metadata can also be absent/bad.
     *
     * @return array<string,array{string,int|string|null}>
     */
    public static function corruptStates(): array
    {
        $targets = [
            'folder:' . FolderModel::META_COUNT,
            'folder:' . FolderModel::META_SIZE,
            'folder:' . FolderModel::META_DISK_FILE_COUNT,
            'folder:' . FolderModel::META_DISK_SIZE,
            'attachment:' . AttachmentStorageService::META_ORIGINAL_SIZE,
            'attachment:' . AttachmentStorageService::META_DISK_FILE_COUNT,
            'attachment:' . AttachmentStorageService::META_DISK_SIZE,
            'root:media_count',
            'root:original_size',
            'root:disk_file_count',
            'root:disk_size',
        ];
        $cases   = [
            'native count too high' => [
                'native',
                999999,
            ],
            'native count zero'     => [
                'native',
                0,
            ],
            'Root option absent'    => [
                'root-option',
                null,
            ],
            'Root option invalid'   => [
                'root-option',
                'not-json',
            ],
            'Root option empty'     => [
                'root-option',
                '{}',
            ],
        ];
        foreach ($targets as $target) {
            foreach (
                [
                    'too high'  => 999999,
                    'zero'      => 0,
                    'negative'  => -7,
                    'malformed' => 'not-a-number',
                    'missing'   => null,
                ] as $name => $value
            ) {
                $cases[$target . ' ' . $name] = [
                    $target,
                    $value,
                ];
            }
        }
        return $cases;
    }

    /**
     * Missing/changed physical sources and missing posts must override old totals.
     *
     * @dataProvider missingSources
     *
     * @param string $source Source data changed outside the normal lifecycle.
     * @param int    $limit  Records per chunk.
     *
     * @return void
     */
    public function test_resync_recovers_changed_sources_with_all_counters_corrupt(string $source, int $limit): void
    {
        global $wpdb;
        $this->corruptAll();
        $ids   = array_keys($this->media);
        $id    = $ids[0];
        $paths = $this->media[$id]['files'];
        if ('media-row' === $source || 'all-media-rows' === $source) {
            foreach ('media-row' === $source ? [$id] : $ids as $deletedId) {
                $this->assertSame(1, $wpdb->delete($wpdb->posts, ['ID' => $deletedId], ['%d']));
                $this->media[$deletedId]['exists'] = false;
                clean_post_cache($deletedId);
            }
        } elseif ('resized-original' === $source) {
            $this->assertSame(83, file_put_contents($paths[0], str_repeat('y', 83)));
        } elseif ('all-files' === $source) {
            foreach ($this->files as $path) {
                wp_delete_file($path);
            }
        } else {
            $index = array_search($source, ['original', 'current', 'thumbnail', 'backup'], true);
            $this->assertIsInt($index);
            wp_delete_file($paths[$index]);
        }
        $this->resync($limit);
        $this->assertRecoveredState();
    }

    /**
     * Exercise both cross-chunk propagation and a parent/child in the same batch.
     *
     * @return array<string,array{string,int}>
     */
    public static function missingSources(): array
    {
        $cases = [];
        foreach (['original', 'current', 'thumbnail', 'backup', 'all-files', 'resized-original', 'media-row', 'all-media-rows'] as $source) {
            foreach ([1, 100] as $limit) {
                $cases[$source . ', chunk ' . $limit] = [
                    $source,
                    $limit,
                ];
            }
        }
        return $cases;
    }

    /**
     * Duplicate derived metric rows must not inflate totals after resync.
     *
     * @dataProvider duplicateMetrics
     *
     * @param string $scope Attachment or folder metadata.
     * @param string $key   Derived metric key.
     *
     * @return void
     */
    public function test_resync_recovers_duplicate_derived_metric_rows(string $scope, string $key): void
    {
        $metaType = 'attachment' === $scope ? 'post' : 'term';
        $ids      = array_keys('attachment' === $scope ? $this->media : $this->parents);
        foreach ($ids as $id) {
            add_metadata($metaType, $id, $key, '999999');
            add_metadata($metaType, $id, $key, '-7');
            add_metadata($metaType, $id, 'foldsnap_test_unrelated', 'first');
            add_metadata($metaType, $id, 'foldsnap_test_unrelated', 'second');
            $this->assertCount(3, get_metadata($metaType, $id, $key));
        }
        $this->resync(1);
        $this->assertRecoveredState();
        foreach ($ids as $id) {
            $this->assertCount(1, get_metadata($metaType, $id, $key));
            $this->assertSame(['first', 'second'], get_metadata($metaType, $id, 'foldsnap_test_unrelated'));
        }
    }

    /**
     * Duplicates are possible in WordPress metadata tables, which have no unique key.
     *
     * @return array<string,array{string,string}>
     */
    public static function duplicateMetrics(): array
    {
        $cases = [];
        $keys  = [
            AttachmentStorageService::META_ORIGINAL_SIZE,
            AttachmentStorageService::META_DISK_FILE_COUNT,
            AttachmentStorageService::META_DISK_SIZE,
        ];
        foreach ($keys as $key) {
            $cases[$key] = [
                'attachment',
                $key,
            ];
        }
        foreach ([FolderModel::META_COUNT, FolderModel::META_SIZE, FolderModel::META_DISK_FILE_COUNT, FolderModel::META_DISK_SIZE] as $key) {
            $cases[$key] = [
                'folder',
                $key,
            ];
        }
        return $cases;
    }

    /**
     * Create original/current/thumbnail/backup manifests with distinct metrics.
     *
     * @param int      $folder    Expected direct folder, or Root.
     * @param int      $original  Original file bytes.
     * @param int|null $full      Scaled current file bytes, if distinct.
     * @param int|null $thumbnail Thumbnail bytes.
     * @param int|null $backup    Editor backup bytes.
     *
     * @return void
     */
    private function createMedia(int $folder, int $original, ?int $full = null, ?int $thumbnail = null, ?int $backup = null): void
    {
        $id           = self::factory()->attachment->create();
        $originalPath = $this->createFile($id . '-original.jpg', $original);
        $fullPath     = null === $full ? $originalPath : $this->createFile($id . '-scaled.jpg', $full);
        $paths        = array_values(array_unique([$originalPath, $fullPath]));
        $metadata     = [
            'file'  => basename($fullPath),
            'sizes' => ['duplicate-full' => ['file' => basename($fullPath)]],
        ];
        if ($fullPath !== $originalPath) {
            $metadata['original_image'] = basename($originalPath);
        }
        if (null !== $thumbnail) {
            $path                           = $this->createFile($id . '-thumb.jpg', $thumbnail);
            $metadata['sizes']['thumbnail'] = ['file' => basename($path)];
            $paths[]                        = $path;
        }
        if (null !== $backup) {
            $path = $this->createFile($id . '-backup.jpg', $backup);
            update_post_meta($id, '_wp_attachment_backup_sizes', ['full-orig' => ['file' => basename($path)]]);
            $paths[] = $path;
        }
        update_attached_file($id, $fullPath);
        wp_update_attachment_metadata($id, $metadata);
        if (0 !== $folder) {
            wp_set_object_terms($id, $folder, TaxonomyService::TAXONOMY_NAME);
        }
        $this->media[$id] = [
            'folder'   => $folder,
            'original' => $originalPath,
            'files'    => $paths,
            'exists'   => true,
        ];
    }

    /**
     * Create a physical file and retain its exact cleanup ownership.
     *
     * @param string $name Filename.
     * @param int    $size Byte length.
     *
     * @return string
     */
    private function createFile(string $name, int $size): string
    {
        $path          = $this->directory . '/' . $name;
        $this->files[] = $path;
        $this->assertSame($size, file_put_contents($path, str_repeat('x', $size)));
        return $path;
    }

    /**
     * Make every persisted counter and attachment metric deliberately incorrect.
     *
     * @return void
     */
    private function corruptAll(): void
    {
        global $wpdb;
        foreach (array_keys($this->parents) as $id) {
            $wpdb->update($wpdb->term_taxonomy, ['count' => 999999], ['term_id' => $id]);
            foreach ([FolderModel::META_COUNT, FolderModel::META_SIZE, FolderModel::META_DISK_FILE_COUNT, FolderModel::META_DISK_SIZE] as $key) {
                update_term_meta($id, $key, '999999');
            }
        }
        $keys = [
            AttachmentStorageService::META_ORIGINAL_SIZE,
            AttachmentStorageService::META_DISK_FILE_COUNT,
            AttachmentStorageService::META_DISK_SIZE,
        ];
        foreach (array_keys($this->media) as $id) {
            foreach ($keys as $key) {
                update_post_meta($id, $key, '999999');
            }
        }
        (new FolderCounterService())->setRoot(999999, 999999, 999999, 999999);
        clean_term_cache(array_keys($this->parents), TaxonomyService::TAXONOMY_NAME);
        foreach (array_keys($this->parents) as $id) {
            $folder = $this->repository->getById($id);
            $this->assertNotNull($folder);
            $this->assertSame(999999, $folder->getMediaCount());
            $this->assertSame(999999, $folder->getTotalMediaCount());
        }
        $this->assertSame(999999, RootCountersModel::getInstance()->getMediaCount());
    }

    /**
     * Restart the normal resync and resume every chunk through a fresh service.
     *
     * @param int $limit Records per chunk.
     *
     * @return void
     */
    private function resync(int $limit): void
    {
        (new CountersRecalculator(new FolderCounterService()))->reset();
        for ($chunk = 0; $chunk < 100; ++$chunk) {
            $result = (new CountersRecalculator(new FolderCounterService()))->processChunk($limit);
            $this->assertLessThanOrEqual($limit, $result['processed']);
            if ($result['done']) {
                $this->assertSame(0, $result['remaining']);
                $this->assertSame('1', get_option(CountersRecalculator::OPT_INITIALIZED));
                $this->assertSame('1', get_option(CountersRecalculator::OPT_STORAGE_INITIALIZED));
                return;
            }
        }
        $this->fail('Resync failed to finish within the bounded fixture workload.');
    }

    /**
     * Independently verify snapshots, direct metrics, ancestors, Root and identity.
     *
     * @return void
     */
    private function assertRecoveredState(): void
    {
        $zero   = [
            'media_count'     => 0,
            'size'            => 0,
            'disk_file_count' => 0,
            'disk_size'       => 0,
        ];
        $direct = array_fill_keys([0, ...array_keys($this->parents)], $zero);
        $totals = $direct;
        foreach ($this->media as $id => $fixture) {
            if (!$fixture['exists']) {
                $this->assertNull(get_post($id));
                $this->assertSame([], wp_get_object_terms($id, TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']));
                continue;
            }
            $this->assertNotNull(get_post($id));
            $folderId = $fixture['folder'];
            $this->assertSame(
                0 === $folderId ? [] : [$folderId],
                wp_get_object_terms($id, TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids'])
            );
            $original  = $this->physicalSize($fixture['original']);
            $diskSize  = 0;
            $fileCount = 0;
            foreach ($fixture['files'] as $path) {
                if (is_file($path) && is_readable($path)) {
                    ++$fileCount;
                    $diskSize += $this->physicalSize($path);
                }
            }
            $this->assertSame((string) $original, get_post_meta($id, AttachmentStorageService::META_ORIGINAL_SIZE, true));
            $this->assertSame((string) $fileCount, get_post_meta($id, AttachmentStorageService::META_DISK_FILE_COUNT, true));
            $this->assertSame((string) $diskSize, get_post_meta($id, AttachmentStorageService::META_DISK_SIZE, true));
            $metrics = [
                'media_count'     => 1,
                'size'            => $original,
                'disk_file_count' => $fileCount,
                'disk_size'       => $diskSize,
            ];
            foreach ($metrics as $key => $value) {
                $direct[$folderId][$key] += $value;
                $totals[0][$key]         += $value;
            }
            while ($folderId > 0) {
                foreach ($metrics as $key => $value) {
                    $totals[$folderId][$key] += $value;
                }
                $folderId = $this->parents[$folderId];
            }
        }
        foreach ($totals as $id => $metrics) {
            $folder = $this->repository->getById($id);
            $this->assertNotNull($folder);
            $data = $folder->toArray();
            if (0 !== $id) {
                $this->assertSame($this->parents[$id], $data['parent_id']);
            }
            foreach ($metrics as $key => $value) {
                $this->assertSame($direct[$id][$key], $data[$key], 'Direct ' . $key . ' for folder ' . $id);
                $this->assertSame($value, $data['total_' . $key], 'Recursive ' . $key . ' for folder ' . $id);
            }
        }
    }

    /**
     * Read an expected file size without using the production storage service.
     *
     * @param string $path Physical fixture path.
     *
     * @return int
     */
    private function physicalSize(string $path): int
    {
        clearstatcache(true, $path);
        if (!is_file($path) || !is_readable($path)) {
            return 0;
        }
        $size = filesize($path);
        $this->assertIsInt($size);
        return $size;
    }
}
