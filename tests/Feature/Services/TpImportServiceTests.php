<?php

/**
 * Third-party imports against representative source schemas and real WordPress data.
 *
 * @package FoldSnap\Tests
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Feature\Services;

use FoldSnap\Controllers\Pages\MainPageController;
use FoldSnap\Core\Views\View;
use FoldSnap\Services\AttachmentStorageService;
use FoldSnap\Services\FolderCounterService;
use FoldSnap\Services\FolderRepository;
use FoldSnap\Services\MediaFolderAssignmentService;
use FoldSnap\Services\TaxonomyService;
use FoldSnap\Core\TpSupport\AbstractTpImportAdapter;
use FoldSnap\TpSupport\FileBird\FileBirdImportAdapter;
use FoldSnap\TpSupport\Folders\FoldersImportAdapter;
use FoldSnap\TpSupport\RealMediaLibrary\RealMediaLibraryImportAdapter;
use FoldSnap\Services\TpImport\FolderResolver;
use FoldSnap\Services\TpImport\ImportProgress;
use wpdb;
use FoldSnap\Services\TpImport\TpImportService;
use FoldSnap\Tests\TestsUtils\TpImportFixtures;
use FoldSnap\Tests\TestsUtils\RestTestHelper;
use WP_HTML_Tag_Processor;
use WP_REST_Request;
use InvalidArgumentException;
use RuntimeException;
use TypeError;
use LogicException;
use ReflectionMethod;
use WP_UnitTestCase;

class TpImportServiceTests extends WP_UnitTestCase
{
    private FolderRepository $folders;
    private MediaFolderAssignmentService $assignments;

    /**
     * The shared reader must prepare values rather than execute the template directly.
     *
     * @return void
     */
    public function test_adapter_prepares_placeholder_values_before_reading(): void
    {
        $reader = new ReflectionMethod(AbstractTpImportAdapter::class, 'readRows');
        $value  = "O'Reilly \\ %s'; SELECT 1; --";
        $rows   = $reader->invoke(new FileBirdImportAdapter(), 'SELECT %s AS value, %d AS id', $value, 42);

        $this->assertSame([['value' => $value, 'id' => '42']], $rows);
    }

    /**
     * A caller cannot send an already-built query without placeholder values.
     *
     * @return void
     */
    public function test_adapter_rejects_queries_without_placeholder_values(): void
    {
        $reader = new ReflectionMethod(AbstractTpImportAdapter::class, 'readRows');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The source query could not be prepared.');

        $reader->invoke(new FileBirdImportAdapter(), 'SELECT 42 AS id');
    }

    /**
     * @return void
     */
    public static function wpSetUpBeforeClass(): void
    {
        TpImportFixtures::install();
    }

    /**
     * @return void
     */
    public static function wpTearDownAfterClass(): void
    {
        TpImportFixtures::uninstall();
    }

    /**
     * @return void
     */
    public function setUp(): void
    {
        parent::setUp();
        TaxonomyService::register();
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $counters          = new FolderCounterService();
        $this->folders     = new FolderRepository($counters);
        $this->assignments = new MediaFolderAssignmentService($this->folders, $counters);
    }

    /**
     * @return array<string,array{string}>
     */
    public static function sources(): array
    {
        return [
            'FileBird'           => ['filebird'],
            'Folders'            => ['folders'],
            'Real Media Library' => ['real-media-library'],
        ];
    }

    /**
     * @param string $source Source key.
     *
     * @return AbstractTpImportAdapter
     */
    private function adapter(string $source): AbstractTpImportAdapter
    {
        return match ($source) {
            'filebird' => new FileBirdImportAdapter(),
            'folders' => new FoldersImportAdapter(),
            default => new RealMediaLibraryImportAdapter(),
        };
    }

    /**
     * Import with no source plugin loaded; repeats and additions preserve identity.
     *
     * @dataProvider sources
     *
     * @param string $source Source key.
     *
     * @return void
     */
    public function test_import_reuses_hierarchy_and_only_adds_missing_folders(string $source): void
    {
        $root  = TpImportFixtures::folder($source, 'Photos & Notes', 0, 10);
        $child = TpImportFixtures::folder($source, 'Trips', $root, 1);
        TpImportFixtures::folder($source, 'Empty', 0, 20);
        $media = self::factory()->attachment->create(['guid' => 'https://example.org/unchanged.jpg']);
        update_post_meta($media, '_wp_attached_file', '2026/unchanged.jpg');
        update_post_meta($media, AttachmentStorageService::META_ORIGINAL_SIZE, 100);
        update_post_meta($media, AttachmentStorageService::META_DISK_FILE_COUNT, 2);
        update_post_meta($media, AttachmentStorageService::META_DISK_SIZE, 140);
        $url = wp_get_attachment_url($media);
        TpImportFixtures::assign($source, $child, $media);
        $existing = $this->folders->create('Photos & Notes');
        $service  = TpImportService::create();

        $this->assertFalse(taxonomy_exists('media_folder'));
        $this->assertSame(['created' => 2, 'reused' => 1, 'assigned' => 1, 'skipped' => 0], $service->import($source));
        $target = $this->folders->findByName('Trips', $existing->getId());
        $this->assertNotNull($target);
        $this->assertSame([$target->getId()], wp_get_object_terms($media, TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']));
        $this->assertSame(1, $target->getTotalMediaCount());
        $this->assertSame(100, $this->folders->getById($existing->getId())->getTotalSize());
        $this->assertSame(2, $target->getTotalDiskFileCount());
        $this->assertSame(140, $target->getTotalDiskSize());
        $this->assertSame($url, wp_get_attachment_url($media));
        $this->assertSame([$media], $this->adapter($source)->getAttachmentIds($child, 0, 200));

        $this->assertSame(['created' => 0, 'reused' => 3, 'assigned' => 0, 'skipped' => 1], $service->import($source));
        $this->assertSame(1, $this->folders->getById($target->getId())->getTotalMediaCount());
        TpImportFixtures::folder($source, 'New child', $child);
        $this->assertSame(['created' => 1, 'reused' => 3, 'assigned' => 0, 'skipped' => 1], $service->import($source));
        $this->assertNotNull($this->folders->findByName('New child', $target->getId()));
        $this->assertSame(4, (int) wp_count_terms(['taxonomy' => TaxonomyService::TAXONOMY_NAME, 'hide_empty' => false]));
    }

    /**
     * @return void
     */
    public function test_renamed_and_moved_imported_folders_keep_their_identity(): void
    {
        $source  = TpImportFixtures::folder('filebird', 'Original');
        $child   = TpImportFixtures::folder('filebird', 'Child', $source);
        $service = TpImportService::create();
        $service->import('filebird');
        $folder = $this->folders->findByName('Original', 0);
        $parent = $this->folders->create('Manual parent');
        $this->folders->update($folder->getId(), 'Renamed', $parent->getId());
        TpImportFixtures::folder('filebird', 'Added later', $source);

        $result = $service->import('filebird');
        $this->assertSame(1, $result['created']);
        $this->assertSame(2, $result['reused']);
        $this->assertNull($this->folders->findByName('Original', 0));
        $this->assertNotNull($this->folders->findByName('Added later', $folder->getId()));
        $this->assertSame($parent->getId(), $this->folders->getById($folder->getId())->getParentId());
        $childTarget = $this->folders->findByName('Child', $folder->getId());
        $this->assertSame('filebird:' . $child, get_term_meta($childTarget->getId(), FolderResolver::META_SOURCE, true));
    }

    /**
     * @return void
     */
    public function test_same_names_under_different_parents_are_distinct_and_sources_can_share_a_path(): void
    {
        $a = TpImportFixtures::folder('filebird', 'A');
        $b = TpImportFixtures::folder('filebird', 'B');
        TpImportFixtures::folder('filebird', 'Same', $a);
        TpImportFixtures::folder('filebird', 'Same', $b);
        $service = TpImportService::create();
        $this->assertSame(4, $service->import('filebird')['created']);
        $other = TpImportFixtures::folder('folders', 'A');
        TpImportFixtures::folder('folders', 'Same', $other);
        $this->assertSame(['created' => 0, 'reused' => 2, 'assigned' => 0, 'skipped' => 0], $service->import('folders'));
        $this->assertSame(4, (int) wp_count_terms(['taxonomy' => TaxonomyService::TAXONOMY_NAME, 'hide_empty' => false]));
    }

    /**
     * Database accent-insensitive collation must not merge distinct folder names.
     *
     * @return void
     */
    public function test_destination_matching_preserves_accents_and_normalizes_long_names(): void
    {
        $plain    = $this->folders->create('Cafe');
        $long     = str_repeat('A', 210);
        $existing = $this->folders->create($long);
        TpImportFixtures::folder('filebird', 'Café');
        TpImportFixtures::folder('filebird', $long);
        $result = TpImportService::create()->import('filebird');
        $this->assertSame(1, $result['created']);
        $this->assertSame(1, $result['reused']);
        $this->assertNotSame($plain->getId(), $this->folders->findByName('Café', 0)->getId());
        $this->assertSame($existing->getId(), $this->folders->findByName($long, 0)->getId());
    }

    /**
     * @return void
     */
    public function test_existing_assignments_invalid_objects_and_trash_are_preserved(): void
    {
        $source = TpImportFixtures::folder('filebird', 'Source');
        $target = $this->folders->create('Keep');
        $media  = self::factory()->attachment->create();
        $trash  = self::factory()->attachment->create(['post_status' => 'trash']);
        $post   = self::factory()->post->create();
        $this->assignments->assign($target->getId(), [$media]);
        foreach ([$media, $trash, $post, 99999999] as $id) {
            TpImportFixtures::assign('filebird', $source, $id);
        }
        $result = TpImportService::create()->import('filebird');
        $this->assertSame(0, $result['assigned']);
        $this->assertSame(4, $result['skipped']);
        $this->assertSame([$target->getId()], wp_get_object_terms($media, TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']));
    }

    /**
     * @return void
     */
    public function test_filebird_per_user_mode_reads_only_the_current_users_tree(): void
    {
        TpImportFixtures::folder('filebird', 'Shared');
        TpImportFixtures::folder('filebird', 'Mine', 0, 0, get_current_user_id());
        TpImportFixtures::folder('filebird', 'Other owner', 0, 0, get_current_user_id() + 1);
        $adapter = new FileBirdImportAdapter();
        $this->assertSame(['Shared'], array_map(static fn($folder): string => $folder->name, iterator_to_array($adapter->getFolders())));
        update_option('njt_fbv_folder_per_user', '1');
        $this->assertSame(['Mine'], array_map(static fn($folder): string => $folder->name, iterator_to_array($adapter->getFolders())));
    }

    /**
     * @return void
     */
    public function test_real_media_library_excludes_shortcuts_and_normalizes_root(): void
    {
        global $wpdb;
        $root     = TpImportFixtures::folder('real-media-library', 'Collection');
        $item     = self::factory()->attachment->create();
        $shortcut = self::factory()->attachment->create();
        TpImportFixtures::assign('real-media-library', $root, $item);
        $wpdb->insert($wpdb->prefix . 'realmedialibrary_posts', ['fid' => $root, 'attachment' => $shortcut, 'isShortcut' => $item]);
        $adapter = new RealMediaLibraryImportAdapter();
        $this->assertSame(0, iterator_to_array($adapter->getFolders())[0]->parentId);
        $this->assertSame([$item], $adapter->getAttachmentIds($root, 0, 200));
        $this->assertSame(1, TpImportService::create()->import('real-media-library')['assigned']);
        $this->assertSame([], wp_get_object_terms($shortcut, TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']));
    }

    /**
     * @dataProvider sources
     *
     * @param string $source Source key.
     *
     * @return void
     */
    public function test_attachment_pagination_is_ordered_and_exclusive(string $source): void
    {
        $folder = TpImportFixtures::folder($source, 'Paged');
        foreach ([30, 10, 20] as $id) {
            TpImportFixtures::assign($source, $folder, $id);
        }
        $adapter = $this->adapter($source);
        $this->assertSame([10, 20], $adapter->getAttachmentIds($folder, 0, 2));
        $this->assertSame([30], $adapter->getAttachmentIds($folder, 20, 2));
        $this->assertSame([], $adapter->getAttachmentIds($folder, 30, 2));
    }

    /**
     * @return void
     */
    public function test_import_continues_beyond_one_attachment_page(): void
    {
        $folder = TpImportFixtures::folder('filebird', 'Large folder');
        $ids    = self::factory()->attachment->create_many(201);
        foreach ($ids as $id) {
            TpImportFixtures::assign('filebird', $folder, $id);
        }
        $result = TpImportService::create()->import('filebird');
        $target = $this->folders->findByName('Large folder', 0);
        $this->assertSame(201, $result['assigned']);
        $this->assertSame(201, $target->getTotalMediaCount());
        $this->assertSame([$target->getId()], wp_get_object_terms(end($ids), TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']));
    }

    /**
     * Multiple source associations resolve deterministically to the first folder.
     *
     * @return void
     */
    public function test_multiple_source_folders_do_not_duplicate_or_move_the_attachment(): void
    {
        $later = TpImportFixtures::folder('folders', 'Later', 0, 20);
        $first = TpImportFixtures::folder('folders', 'First', 0, 1);
        $media = self::factory()->attachment->create();
        TpImportFixtures::assign('folders', $later, $media);
        TpImportFixtures::assign('folders', $first, $media);
        $result = TpImportService::create()->import('folders');
        $target = $this->folders->findByName('First', 0);
        $this->assertSame(1, $result['assigned']);
        $this->assertSame(1, $result['skipped']);
        $this->assertSame([$target->getId()], wp_get_object_terms($media, TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']));
        $this->assertSame(0, $this->folders->findByName('Later', 0)->getTotalMediaCount());
    }

    /**
     * A source association cannot grant edit permission over an attachment.
     *
     * @return void
     */
    public function test_attachment_permission_is_checked_before_assignment(): void
    {
        $folder = TpImportFixtures::folder('filebird', 'Restricted');
        $media  = self::factory()->attachment->create(['post_author' => get_current_user_id()]);
        TpImportFixtures::assign('filebird', $folder, $media);
        wp_set_current_user(self::factory()->user->create(['role' => 'author']));
        $result = TpImportService::create()->import('filebird');
        $this->assertSame(0, $result['assigned']);
        $this->assertSame(1, $result['skipped']);
        $this->assertSame([], wp_get_object_terms($media, TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']));
    }

    /**
     * @return void
     */
    public function test_invalid_hierarchies_fail_before_creating_any_folder(): void
    {
        global $wpdb;
        TpImportFixtures::folder('filebird', 'Valid');
        $a = TpImportFixtures::folder('filebird', 'A');
        $b = TpImportFixtures::folder('filebird', 'B', $a);
        $wpdb->update($wpdb->prefix . 'fbv', ['parent' => $b], ['id' => $a]);
        try {
            TpImportService::create()->import('filebird');
            $this->fail('A cyclic source must fail.');
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsString('cycle or a missing parent', $error->getMessage());
        }
        $this->assertNull($this->folders->findByName('Valid', 0));
        $wpdb->update($wpdb->prefix . 'fbv', ['parent' => 99999], ['id' => $a]);
        $this->expectException(InvalidArgumentException::class);
        TpImportService::create()->import('filebird');
    }

    /**
     * @return void
     */
    public function test_missing_or_incomplete_source_schema_is_unavailable(): void
    {
        global $wpdb;
        $original = $wpdb->prefix;
        try {
            $wpdb->prefix = $original . 'foldsnap_test_incomplete_';
            $this->assertFalse((new FileBirdImportAdapter())->isAvailable());
            $this->assertFalse((new RealMediaLibraryImportAdapter())->isAvailable());
        } finally {
            $wpdb->prefix = $original;
        }
        $this->assertFalse((new FoldersImportAdapter())->isAvailable());
        $this->expectException(InvalidArgumentException::class);
        TpImportService::create()->import('unsupported');
    }

    /**
     * @return void
     */
    public function test_deleted_destination_is_recreated_without_duplicating_survivors(): void
    {
        TpImportFixtures::folder('filebird', 'Recreate');
        TpImportFixtures::folder('filebird', 'Survive');
        $service = TpImportService::create();
        $service->import('filebird');
        wp_delete_term($this->folders->findByName('Recreate', 0)->getId(), TaxonomyService::TAXONOMY_NAME);
        $this->assertSame(['created' => 1, 'reused' => 1, 'assigned' => 0, 'skipped' => 0], $service->import('filebird'));
    }

    /**
     * A failed provenance write can be retried using destination-path matching.
     *
     * @return void
     */
    public function test_partial_import_can_resume_without_duplicating_completed_work(): void
    {
        TpImportFixtures::folder('filebird', 'First', 0, 1);
        $second = TpImportFixtures::folder('filebird', 'Second', 0, 2);
        $media  = self::factory()->attachment->create();
        TpImportFixtures::assign('filebird', $second, $media);
        $fail = static function ($check, $objectId, $key, $value) use ($second) {
            return FolderResolver::META_SOURCE === $key && 'filebird:' . $second === $value ? false : $check;
        };
        add_filter('add_term_metadata', $fail, 10, 4);
        $service = TpImportService::create();
        try {
            $service->import('filebird');
            $this->fail('The metadata write must fail.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('identity could not be saved', $error->getMessage());
        } finally {
            remove_filter('add_term_metadata', $fail, 10);
        }
        $this->assertSame(['created' => 1, 'reused' => 1, 'assigned' => 1, 'skipped' => 0], $service->import('filebird'));
        $this->assertSame(2, (int) wp_count_terms(['taxonomy' => TaxonomyService::TAXONOMY_NAME, 'hide_empty' => false]));
    }

    /**
     * @return void
     */
    public function test_import_endpoint_requires_administrator_capability(): void
    {
        TpImportFixtures::folder('filebird', 'Protected');
        RestTestHelper::resetServer();
        $request = new WP_REST_Request('POST', '/foldsnap/v1/tp-import');
        $request->set_param('source', 'filebird');
        foreach ([0, self::factory()->user->create(['role' => 'author'])] as $user) {
            wp_set_current_user($user);
            $response = rest_get_server()->dispatch($request);
            $this->assertContains($response->get_status(), [401, 403]);
            $this->assertNull($this->folders->findByName('Protected', 0));
        }
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $response = rest_get_server()->dispatch($request);
        $this->assertSame(200, $response->get_status());
        $this->assertTrue($response->get_data()['done']);
        $this->assertNotNull($this->folders->findByName('Protected', 0));
        $request->set_param('source', 'invalid-source');
        $this->assertSame(400, rest_get_server()->dispatch($request)->get_status());
    }

    /**
     * A large folder continues from the saved media cursor in fresh service instances.
     *
     * @return void
     */
    public function test_chunks_are_bounded_and_resume_after_reloading_the_page(): void
    {
        $folder = TpImportFixtures::folder('filebird', 'Chunked');
        $ids    = self::factory()->attachment->create_many(5);
        foreach ($ids as $id) {
            TpImportFixtures::assign('filebird', $folder, $id);
        }
        $first = TpImportService::create()->processChunk('filebird', 2);
        $this->assertFalse($first['done']);
        $this->assertSame(2, $first['processed']);
        $this->assertSame(1, $first['created']);
        $this->assertSame(1, $first['assigned']);
        $this->assertSame(1, $first['remaining']);

        // The reloaded administration page reads the single site-wide continuation.
        $saved  = ImportProgress::load();
        $second = TpImportService::create()->processChunk('filebird', 2, $saved->runId);
        $this->assertSame($first['run_id'], $second['run_id']);
        $this->assertSame(3, $second['assigned']);
        $last = $second;
        do {
            $last = TpImportService::create()->processChunk('filebird', 2, $last['run_id']);
            $this->assertLessThanOrEqual(2, $last['processed']);
        } while (!$last['done']);
        $this->assertSame(5, $last['assigned']);
        $this->assertSame(0, $last['skipped']);
        $this->assertSame(1, $last['created']);
        $this->assertSame(0, $last['reused']);
        $target = $this->folders->findByName('Chunked', 0);
        $this->assertSame(5, $target->getTotalMediaCount());

        // A retried final request returns its completed run rather than starting again.
        $repeated = TpImportService::create()->processChunk('filebird', 2, $last['run_id']);
        $this->assertTrue($repeated['done']);
        $this->assertSame(0, $repeated['processed']);
        $this->assertSame(5, $repeated['assigned']);
        $fresh = TpImportService::create()->processChunk('filebird', 2);
        $this->assertNotSame($last['run_id'], $fresh['run_id']);
        $this->assertSame(0, $fresh['created']);
    }

    /**
     * The settings page resumes the saved source even when another is available first.
     *
     * @return void
     */
    public function test_settings_restores_the_source_and_run_of_an_unfinished_import(): void
    {
        TpImportFixtures::folder('filebird', 'Other source');
        TpImportFixtures::folder('real-media-library', 'First folder');
        TpImportFixtures::folder('real-media-library', 'Second folder');
        $result = TpImportService::create()->processChunk('real-media-library', 1);
        $this->assertFalse($result['done']);

        $controller = MainPageController::getInstance();
        $view       = View::getInstance();
        $previous   = $view->getGlobalValue('actions');
        $actions    = [];
        foreach ($controller->registerActions([]) as $action) {
            $actions[$action->getKey()] = $action;
        }
        $view->setGlobalValue('actions', $actions);
        ob_start();
        try {
            $controller->renderContent();
            $html = (string) ob_get_contents();
        } finally {
            ob_end_clean();
            if (null === $previous) {
                $view->unsetGlobalValue('actions');
            } else {
                $view->setGlobalValue('actions', $previous);
            }
        }

        $tags = new WP_HTML_Tag_Processor($html);
        $this->assertTrue($tags->next_tag('fieldset'));
        $this->assertSame('foldsnap-import-source', $tags->get_attribute('id'));
        $this->assertNotNull($tags->get_attribute('disabled'));
        $sources = [];
        while ($tags->next_tag()) {
            $source = $tags->get_attribute('value');
            if (is_string($source) && MainPageController::FIELD_IMPORT_SOURCE === $tags->get_attribute('name')) {
                $sources[$source] = [
                    null !== $tags->get_attribute('checked'),
                    null !== $tags->get_attribute('disabled'),
                ];
            }
            if ('foldsnap-import-btn' === $tags->get_attribute('id')) {
                break;
            }
        }
        $this->assertSame([false, false], $sources['filebird']);
        $this->assertSame([true, false], $sources['real-media-library']);
        $this->assertSame($result['run_id'], $tags->get_attribute('data-run-id'));
        $this->assertNull($tags->get_attribute('disabled'));
    }

    /**
     * Folder-only imports must obey the same work budget as media-heavy imports.
     *
     * @return void
     */
    public function test_empty_folders_are_imported_across_bounded_chunks(): void
    {
        for ($index = 0; $index < 5; ++$index) {
            TpImportFixtures::folder('filebird', 'Empty ' . $index);
        }
        $first = TpImportService::create()->processChunk('filebird', 1);
        $this->assertSame(1, $first['created']);
        $this->assertFalse($first['done']);
        $result = $first;
        do {
            $result = TpImportService::create()->processChunk('filebird', 1, $result['run_id']);
            $this->assertSame(1, $result['processed']);
        } while (!$result['done']);
        $this->assertSame(5, $result['created']);
    }

    /**
     * A new completed run invalidates delayed requests from the previous run.
     *
     * @return void
     */
    public function test_new_import_rejects_stale_requests(): void
    {
        TpImportFixtures::folder('filebird', 'Repeat');
        $first = TpImportService::create()->processChunk('filebird', 200);
        $this->assertTrue($first['done']);
        $second = TpImportService::create()->processChunk('filebird', 1);
        $this->assertNotSame($first['run_id'], $second['run_id']);
        $this->assertSame(0, $second['created']);
        $this->assertSame(1, $second['reused']);
        $this->expectException(InvalidArgumentException::class);
        TpImportService::create()->processChunk('filebird', 1, $first['run_id']);
    }

    /**
     * There is one active import for the site, regardless of user or source.
     *
     * @return void
     */
    public function test_parallel_import_starts_are_rejected_without_replacing_progress(): void
    {
        TpImportFixtures::folder('filebird', 'Active');
        TpImportFixtures::folder('folders', 'Must not start');
        $first = TpImportService::create()->processChunk('filebird', 1);
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        foreach (['folders', 'filebird'] as $source) {
            try {
                TpImportService::create()->processChunk($source, 1);
                $this->fail('A second import must be refused.');
            } catch (RuntimeException $error) {
                $this->assertSame(409, $error->getCode());
            }
            $this->assertSame($first['run_id'], ImportProgress::load()->runId);
        }
        $this->assertNull($this->folders->findByName('Must not start', 0));
        $resumed = TpImportService::create()->processChunk('filebird', 200, $first['run_id']);
        $this->assertTrue($resumed['done']);
        $this->assertSame($first['run_id'], $resumed['run_id']);
        $next = TpImportService::create()->processChunk('folders', 200);
        $this->assertTrue($next['done']);
        $this->assertNotSame($first['run_id'], $next['run_id']);
    }

    /**
     * Concurrent chunks cannot both write folders or advance the saved cursor.
     *
     * @return void
     */
    public function test_database_lock_rejects_an_overlapping_chunk(): void
    {
        global $wpdb;
        TpImportFixtures::folder('filebird', 'Locked');
        $first      = TpImportService::create()->processChunk('filebird', 1);
        $connection = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $lock       = 'foldsnap_tp_import_' . md5(site_url() . ':' . $wpdb->prefix);
        try {
            $this->assertSame('1', $connection->get_var($connection->prepare('SELECT GET_LOCK(%s, 0)', $lock)));
            try {
                TpImportService::create()->processChunk('filebird', 1, $first['run_id']);
                $this->fail('An overlapping chunk must be refused.');
            } catch (RuntimeException $error) {
                $this->assertSame(409, $error->getCode());
            }
            $this->assertSame(0, ImportProgress::load()->folderIndex);
        } finally {
            $connection->get_var($connection->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            $connection->close();
        }
        $this->assertTrue(TpImportService::create()->processChunk('filebird', 200, $first['run_id'])['done']);
    }
    /**
     * @return void
     */
    public function test_progress_advances_without_rewriting_the_source_snapshot(): void
    {
        TpImportFixtures::folder('filebird', 'Snapshot');
        $first    = TpImportService::create()->processChunk('filebird', 1);
        $key      = 'foldsnap_opt_tp_import_folders_' . $first['run_id'];
        $snapshot = get_option($key);
        $writes   = 0;
        $observe  = static function ($value) use (&$writes) {
            ++$writes;
            return $value;
        };
        add_filter('pre_update_option_' . $key, $observe);
        try {
            $last = TpImportService::create()->processChunk('filebird', 1, $first['run_id']);
        } finally {
            remove_filter('pre_update_option_' . $key, $observe);
        }
        $this->assertTrue($last['done']);
        $this->assertSame(0, $writes);
        $this->assertSame($snapshot, get_option($key));
        $this->assertArrayNotHasKey('folders', get_option('foldsnap_opt_tp_import'));
        $this->assertTrue(ImportProgress::load()->isDone());
        TpImportService::create()->processChunk('filebird', 1);
        $this->assertFalse(get_option($key));
    }

    /**
     * @return void
     */
    public function test_failed_media_checkpoint_replays_without_double_counting_folder_totals(): void
    {
        $folder = TpImportFixtures::folder('filebird', 'Replay');
        $media  = self::factory()->attachment->create();
        TpImportFixtures::assign('filebird', $folder, $media);
        $first = TpImportService::create()->processChunk('filebird', 1);
        $fail  = static fn($value, $old) => $old;
        add_filter('pre_update_option_foldsnap_opt_tp_import', $fail, 10, 2);
        try {
            TpImportService::create()->processChunk('filebird', 200, $first['run_id']);
            $this->fail('Progress persistence must fail after assigning media.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('progress could not be saved', $error->getMessage());
        } finally {
            remove_filter('pre_update_option_foldsnap_opt_tp_import', $fail, 10);
        }
        $this->assertSame(0, ImportProgress::load()->afterId);
        $target = $this->folders->findByName('Replay', 0);
        $this->assertSame([$target->getId()], wp_get_object_terms($media, TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']));
        $last = TpImportService::create()->processChunk('filebird', 200, $first['run_id']);
        $this->assertTrue($last['done']);
        $this->assertSame(0, $last['assigned']);
        $this->assertSame(1, $last['skipped']);
        $this->assertSame(1, $this->folders->getById($target->getId())->getTotalMediaCount());
    }

    /**
     * @return void
     */
    public function test_inline_snapshot_progress_resumes_and_moves_to_separate_storage(): void
    {
        TpImportFixtures::folder('filebird', 'Legacy');
        $first           = TpImportService::create()->processChunk('filebird', 1);
        $key             = 'foldsnap_opt_tp_import_folders_' . $first['run_id'];
        $data            = get_option('foldsnap_opt_tp_import');
        $data['folders'] = get_option($key);
        update_option('foldsnap_opt_tp_import', $data, false);
        delete_option($key);
        $last = TpImportService::create()->processChunk('filebird', 200, $first['run_id']);
        $this->assertTrue($last['done']);
        $this->assertSame(1, $last['created']);
        $this->assertSame($data['folders'], get_option($key));
        $this->assertArrayNotHasKey('folders', get_option('foldsnap_opt_tp_import'));
    }
    /** @return void */
    public function test_progress_type_error_removes_new_snapshot_and_rethrows_original_error(): void
    {
        $state = new ImportProgress('filebird', []);
        $error = new TypeError('Injected progress failure');
        $fail  = static function () use ($error): void {
            throw $error;
        };
        add_filter('pre_update_option_foldsnap_opt_tp_import', $fail);
        try {
            $state->save();
            $this->fail('Expected the original TypeError.');
        } catch (TypeError $caught) {
            $this->assertSame($error, $caught);
        } finally {
            remove_filter('pre_update_option_foldsnap_opt_tp_import', $fail);
        }
        $this->assertFalse(get_option('foldsnap_opt_tp_import_folders_' . $state->runId));
        $this->assertNull(ImportProgress::load());
    }

    /** @return void */
    public function test_snapshot_hook_exception_removes_snapshot_and_preserves_previous_run(): void
    {
        $previous = new ImportProgress('filebird', []);
        $previous->save();
        $state = new ImportProgress('filebird', []);
        $key   = 'foldsnap_opt_tp_import_folders_' . $state->runId;
        $error = new LogicException('Injected snapshot failure');
        $fail  = static function ($option) use ($key, $error): void {
            if ($option === $key) {
                throw $error;
            }
        };
        add_action('added_option', $fail);
        try {
            $state->save();
            $this->fail('Expected the original LogicException.');
        } catch (LogicException $caught) {
            $this->assertSame($error, $caught);
        } finally {
            remove_action('added_option', $fail);
        }
        $this->assertFalse(get_option($key));
        $this->assertSame($previous->runId, ImportProgress::load()->runId);
    }
}
