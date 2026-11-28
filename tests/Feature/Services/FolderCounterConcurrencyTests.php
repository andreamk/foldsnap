<?php

/**
 * Real-process counter validation against independent membership/file totals.
 *
 * @package FoldSnap\Tests\Feature\Services
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Feature\Services;

use FoldSnap\Models\RootCountersModel;
use FoldSnap\Services\AttachmentStorageService;
use FoldSnap\Services\CountersRecalculator;
use FoldSnap\Services\FolderCounterService;
use FoldSnap\Services\FolderRepository;
use FoldSnap\Services\MediaFolderAssignmentService;
use FoldSnap\Services\TaxonomyService;
use FoldSnap\Tests\TestsUtils\ReflectionTestHelper;
use WP_Term;
use WP_UnitTestCase;

class FolderCounterConcurrencyTests extends WP_UnitTestCase
{
    private FolderRepository $repository;
    /** @var int[] */
    private array $folders = [];
    /** @var array<int,string> Attachment ID => physical file. */
    private array $attachments = [];
    /** @var array<string,mixed> */
    private array $savedOptions = [];

    /**
     * Commit fixtures so independent worker connections can see them.
     *
     * Unlike ordinary tests, cleanup is explicit: rollback cannot undo workers.
     * Only the dedicated PHPUnit database is used; no live site is bootstrapped.
     *
     * @return void
     */
    public function setUp(): void
    {
        parent::setUp();
        global $wpdb;
        self::commit_transaction();
        $wpdb->query('SET autocommit = 1');
        TaxonomyService::register();
        foreach (
            [
                RootCountersModel::OPTION_NAME,
                CountersRecalculator::OPT_STACK,
                CountersRecalculator::OPT_INITIALIZED,
                CountersRecalculator::OPT_STORAGE_CURSOR,
                CountersRecalculator::OPT_STORAGE_INITIALIZED,
                TaxonomyService::TAXONOMY_NAME . '_children',
            ] as $key
        ) {
            $this->savedOptions[$key] = get_option($key);
        }
        $this->assertSame([], get_posts(['post_type' => 'attachment', 'post_status' => 'any', 'fields' => 'ids']));
        ReflectionTestHelper::resetSingleton(RootCountersModel::class);
        $counters         = new FolderCounterService();
        $this->repository = new FolderRepository($counters);
        $parent           = $this->repository->create('Concurrent parent');
        $this->folders[]  = $parent->getId();
        $this->folders[]  = $this->repository->create('Concurrent A', $parent->getId())->getId();
        $this->folders[]  = $this->repository->create('Concurrent B', $parent->getId())->getId();
        foreach ([101, 307] as $size) {
            $id   = self::factory()->attachment->create();
            $path = wp_tempnam('foldsnap-concurrency.bin', wp_upload_dir()['path']);
            $this->assertIsString($path);
            $this->attachments[$id] = $path;
            $this->assertSame($size, file_put_contents($path, str_repeat('x', $size)));
            update_attached_file($id, $path);
            (new AttachmentStorageService())->refreshStoredMetrics($id);
        }
        $counters->setRoot(408, 2, 2, 408);
    }

    /**
     * Remove committed fixtures and restore options even after an assertion fails.
     *
     * @return void
     */
    public function tearDown(): void
    {
        global $wpdb;
        foreach ($this->attachments as $id => $path) {
            wp_delete_attachment($id, true);
            // A stale assignment can recreate metric rows after the post is gone.
            $wpdb->delete($wpdb->postmeta, ['post_id' => $id], ['%d']);
            wp_delete_file($path);
        }
        do_action('foldsnap_flush_attachment_counters');
        foreach (array_reverse($this->folders) as $id) {
            wp_delete_term($id, TaxonomyService::TAXONOMY_NAME);
        }
        foreach ($this->savedOptions as $key => $value) {
            if (false === $value) {
                delete_option($key);
            } else {
                update_option($key, $value);
            }
        }
        ReflectionTestHelper::resetSingleton(RootCountersModel::class);
        (new FolderCounterService())->invalidateUnassignedCache();
        $wpdb->query('SET autocommit = 0');
        parent::tearDown();
    }

    /**
     * Disjoint media still contend on the same ancestor's four counter rows.
     *
     * @return void
     */
    public function test_parallel_disjoint_assignments_preserve_all_counters(): void
    {
        $ids = array_keys($this->attachments);
        $this->assertSame([], $this->counterDifferences());
        $this->assignInParallel([
            [
                'folder_id' => $this->folders[1],
                'media_ids' => [$ids[0]],
            ],
            [
                'folder_id' => $this->folders[2],
                'media_ids' => [$ids[1]],
            ],
        ]);
        $this->assertMediaInFolder($ids[0], $this->folders[1]);
        $this->assertMediaInFolder($ids[1], $this->folders[2]);
        $this->assertSame([], $this->counterDifferences());
    }

    /**
     * Overlapping assignments may drift, but membership and resync must be sound.
     *
     * Both workers read Root membership before either writes. Completing the
     * first write before releasing the second gives a deterministic stale-read
     * schedule, without sleeps or probabilistic stress-loop timing.
     *
     * @return void
     */
    public function test_overlapping_same_media_assignments_recover_after_resync(): void
    {
        $ids = array_keys($this->attachments);
        $job = [
            'folder_id' => $this->folders[1],
            'media_ids' => [$ids[0]],
        ];
        $this->assertSame([], $this->counterDifferences());
        $this->assignInParallel([$job, $job], true);
        $this->assertMediaInFolder($ids[0], $this->folders[1]);
        $this->assertMediaInFolder($ids[1], 0);
        $this->assertResyncRecovers();
    }

    /**
     * A stale subtree snapshot must not lose media when its parent changes.
     *
     * @return void
     */
    public function test_assignment_during_reparenting_recovers_after_resync(): void
    {
        $ids = array_keys($this->attachments);
        (new MediaFolderAssignmentService($this->repository, new FolderCounterService()))->assign($this->folders[1], [$ids[0]]);
        $this->assertSame([], $this->counterDifferences());
        $this->assignInParallel([
            [
                'folder_id' => $this->folders[1],
                'media_ids' => [$ids[1]],
            ],
            [
                'action'    => 'reparent',
                'folder_id' => $this->folders[1],
                'parent_id' => $this->folders[2],
            ],
        ], true);
        $folder = $this->repository->getById($this->folders[1]);
        $this->assertNotNull($folder);
        $this->assertSame($this->folders[2], $folder->getParentId());
        foreach ($ids as $id) {
            $this->assertMediaInFolder($id, $this->folders[1]);
        }
        $this->assertResyncRecovers();
    }

    /**
     * Deletion captures the old folder while another request moves the media.
     *
     * @return void
     */
    public function test_move_during_media_deletion_recovers_after_resync(): void
    {
        $ids = array_keys($this->attachments);
        (new MediaFolderAssignmentService($this->repository, new FolderCounterService()))->assign($this->folders[1], [$ids[0]]);
        $this->assertSame([], $this->counterDifferences());
        $this->assignInParallel([
            [
                'folder_id' => $this->folders[2],
                'media_ids' => [$ids[0]],
            ],
            [
                'action'   => 'delete_media',
                'media_id' => $ids[0],
            ],
        ], true);
        $this->assertNull(get_post($ids[0]));
        $this->assertMediaInFolder($ids[1], 0);
        $this->assertResyncRecovers();
        $this->assertSame([], wp_get_object_terms($ids[0], TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']));
    }

    /**
     * A stale assignment can recreate a relationship after attachment deletion.
     *
     * @return void
     */
    public function test_move_after_media_deletion_removes_orphan_on_resync(): void
    {
        $ids = array_keys($this->attachments);
        (new MediaFolderAssignmentService($this->repository, new FolderCounterService()))->assign($this->folders[1], [$ids[0]]);
        $this->assertSame([], $this->counterDifferences());
        $this->assignInParallel([
            [
                'action'   => 'delete_media',
                'media_id' => $ids[0],
            ],
            [
                'folder_id' => $this->folders[2],
                'media_ids' => [$ids[0]],
            ],
        ], true);
        $this->assertNull(get_post($ids[0]));
        clearstatcache(true, $this->attachments[$ids[0]]);
        $this->assertFileDoesNotExist($this->attachments[$ids[0]]);
        $this->assertSame([$this->folders[2]], wp_get_object_terms($ids[0], TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']));
        $this->assertMediaInFolder($ids[1], 0);
        $this->assertResyncRecovers();
        $this->assertSame([], wp_get_object_terms($ids[0], TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']));
    }

    /**
     * Deleting a folder preserves even media assigned after its snapshot.
     *
     * @return void
     */
    public function test_assignment_during_folder_deletion_preserves_media_and_recovers(): void
    {
        $ids = array_keys($this->attachments);
        (new MediaFolderAssignmentService($this->repository, new FolderCounterService()))->assign($this->folders[1], [$ids[0]]);
        $this->assertSame([], $this->counterDifferences());
        $this->assignInParallel([
            [
                'folder_id' => $this->folders[1],
                'media_ids' => [$ids[1]],
            ],
            [
                'action'    => 'delete_folder',
                'folder_id' => $this->folders[1],
            ],
        ], true);
        $this->assertNull($this->repository->getById($this->folders[1]));
        foreach ($ids as $id) {
            $this->assertMediaInFolder($id, 0);
        }
        $this->assertResyncRecovers();
    }

    /**
     * Live assignment can race with a recount's absolute folder writes.
     *
     * @return void
     */
    public function test_assignment_during_recount_recovers_on_next_resync(): void
    {
        $ids = array_keys($this->attachments);
        $this->assertSame([], $this->counterDifferences());
        $this->assignInParallel([
            [
                'folder_id' => $this->folders[2],
                'media_ids' => [$ids[0]],
            ],
            ['action' => 'recalculate'],
        ], true);
        $this->assertMediaInFolder($ids[0], $this->folders[2]);
        $this->assertMediaInFolder($ids[1], 0);
        $this->assertResyncRecovers();
    }

    /**
     * A recount batch may contain media deleted after its direct totals read.
     *
     * @return void
     */
    public function test_deletion_during_recount_recovers_on_next_resync(): void
    {
        $ids = array_keys($this->attachments);
        (new MediaFolderAssignmentService($this->repository, new FolderCounterService()))->assign($this->folders[1], [$ids[0]]);
        $this->assertSame([], $this->counterDifferences());
        $this->assignInParallel([
            [
                'action'   => 'delete_media',
                'media_id' => $ids[0],
            ],
            ['action' => 'recalculate'],
        ], true);
        $this->assertNull(get_post($ids[0]));
        $this->assertMediaInFolder($ids[1], 0);
        $this->assertResyncRecovers();
    }

    /**
     * Require correct identities/files independently of the accepted counter drift.
     *
     * @param int $id       Attachment ID.
     * @param int $folderId Expected folder, or Root.
     *
     * @return void
     */
    private function assertMediaInFolder(int $id, int $folderId): void
    {
        $this->assertNotNull(get_post($id));
        $this->assertFileExists($this->attachments[$id]);
        $this->assertSame(
            0 === $folderId ? [] : [$folderId],
            wp_get_object_terms($id, TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids'])
        );
    }

    /**
     * Temporary drift is accepted; a fresh, quiescent resync must repair it.
     *
     * Do not require drift: a future implementation with stronger consistency
     * should also pass. Record both snapshots if recovery fails.
     *
     * @return void
     */
    private function assertResyncRecovers(): void
    {
        $before       = $this->counterDifferences();
        $recalculator = new CountersRecalculator(new FolderCounterService());
        $recalculator->reset();
        for ($chunk = 0; $chunk < 100; ++$chunk) {
            $result = $recalculator->processChunk(2);
            if ($result['done']) {
                break;
            }
        }
        $this->assertTrue($result['done'], 'Recovery recount did not complete.');
        $after = $this->counterDifferences();
        $this->assertSame([], $after, json_encode([
            'before_recount' => $before,
            'after_recount'  => $after,
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }

    /**
     * Release workers only after both have reached their snapshot checkpoints.
     *
     * @param array<array{action?:string,folder_id?:int,media_ids?:int[],parent_id?:int,media_id?:int}> $jobs    Operations.
     * @param bool                                                                                      $ordered Complete writes in a controlled order.
     *
     * @return void
     */
    private function assignInParallel(array $jobs, bool $ordered = false): void
    {
        global $wpdb;
        $constants = [];
        foreach (['ABSPATH', 'DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DB_HOST', 'DB_CHARSET', 'DB_COLLATE'] as $name) {
            $constants[$name] = constant($name);
        }
        $workers  = [];
        $results  = [];
        $finished = false;
        try {
            foreach ($jobs as $job) {
                $pipes   = [];
                $process = proc_open(
                    [
                        PHP_BINARY,
                        dirname(__DIR__, 2) . '/TestsUtils/CounterConcurrencyWorker.php',
                    ],
                    [
                        0 => [
                            'pipe',
                            'r',
                        ],
                        1 => [
                            'pipe',
                            'w',
                        ],
                        2 => [
                            'pipe',
                            'w',
                        ],
                    ],
                    $pipes
                );
                $this->assertIsResource($process);
                $workers[] = [
                    'process' => $process,
                    'pipes'   => $pipes,
                ];
                stream_set_timeout($pipes[1], 30);
                fwrite($pipes[0], json_encode($job + ['constants' => $constants, 'prefix' => $wpdb->prefix], JSON_THROW_ON_ERROR) . "\n");
            }
            foreach ($workers as $worker) {
                $this->assertSame("ready\n", fgets($worker['pipes'][1]), 'Worker failed to reach its membership checkpoint.');
            }
            foreach ($workers as $worker) {
                fwrite($worker['pipes'][0], "go\n");
                if ($ordered) {
                    $this->assertSame("done\n", fgets($worker['pipes'][1]), 'Ordered worker failed to complete assignment.');
                }
            }
            if (!$ordered) {
                foreach ($workers as $worker) {
                    $this->assertSame("done\n", fgets($worker['pipes'][1]), 'Worker failed to complete assignment.');
                }
            }
            $finished = true;
        } finally {
            foreach ($workers as $worker) {
                // Closing stdin releases a worker waiting at an unreached barrier.
                fclose($worker['pipes'][0]);
                if (!$finished) {
                    proc_terminate($worker['process']);
                }
                fclose($worker['pipes'][1]);
                $errors = stream_get_contents($worker['pipes'][2]);
                fclose($worker['pipes'][2]);
                $results[] = [
                    'errors' => $errors,
                    'status' => proc_close($worker['process']),
                ];
            }
            wp_cache_flush();
            ReflectionTestHelper::resetSingleton(RootCountersModel::class);
        }
        foreach ($results as $result) {
            $this->assertSame('', $result['errors'], 'Worker emitted an error.');
            $this->assertSame(0, $result['status'], 'Worker exited unsuccessfully.');
        }
    }

    /**
     * Derive expected totals from actual relations and physical files, not meta.
     *
     * @return array<int,array{expected:array<string,int>,actual:array<string,int>}>
     */
    private function counterDifferences(): array
    {
        $empty    = [
            'media_count'     => 0,
            'size'            => 0,
            'disk_file_count' => 0,
            'disk_size'       => 0,
        ];
        $folders  = array_filter($this->folders, static fn (int $id): bool => get_term($id, TaxonomyService::TAXONOMY_NAME) instanceof WP_Term);
        $direct   = array_fill_keys([0, ...$folders], $empty);
        $expected = $direct;
        foreach ($this->attachments as $id => $path) {
            if (null === get_post($id)) {
                continue;
            }
            $terms = wp_get_object_terms($id, TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']);
            $this->assertIsArray($terms);
            $this->assertLessThanOrEqual(1, count($terms), 'An attachment acquired multiple folders.');
            $folderId = $terms[0] ?? 0;
            $size     = filesize($path);
            $this->assertIsInt($size);
            $metrics = [
                'media_count'     => 1,
                'size'            => $size,
                'disk_file_count' => 1,
                'disk_size'       => $size,
            ];
            foreach ($metrics as $key => $value) {
                $direct[$folderId][$key] += $value;
                $expected[0][$key]       += $value;
            }
            $visited = [];
            while ($folderId > 0) {
                $this->assertArrayNotHasKey($folderId, $visited, 'Folder hierarchy acquired a cycle.');
                $visited[$folderId] = true;
                foreach ($metrics as $key => $value) {
                    $expected[$folderId][$key] += $value;
                }
                $term = get_term($folderId, TaxonomyService::TAXONOMY_NAME);
                $this->assertInstanceOf(WP_Term::class, $term);
                $folderId = $term->parent;
            }
        }
        $differences = [];
        foreach ($expected as $id => $metrics) {
            $folder = $this->repository->getById($id);
            $this->assertNotNull($folder);
            $data   = $folder->toArray();
            $actual = [];
            $wanted = [];
            foreach ($metrics as $key => $value) {
                $wanted[$key]            = $direct[$id][$key];
                $actual[$key]            = $data[$key];
                $wanted['total_' . $key] = $value;
                $actual['total_' . $key] = $data['total_' . $key];
            }
            if ($wanted !== $actual) {
                $differences[$id] = [
                    'expected' => $wanted,
                    'actual'   => $actual,
                ];
            }
        }
        return $differences;
    }
}
