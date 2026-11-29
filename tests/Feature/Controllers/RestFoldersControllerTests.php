<?php

/**
 * Tests for RestFoldersController
 *
 * @package FoldSnap\Tests\Feature\Controllers
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Feature\Controllers;

use FoldSnap\Models\FolderModel;
use FoldSnap\Services\CountersRecalculator;
use FoldSnap\Services\Database;
use FoldSnap\Services\FolderCounterService;
use FoldSnap\Services\FolderRepository;
use FoldSnap\Services\MediaFolderAssignmentService;
use FoldSnap\Services\TaxonomyService;
use FoldSnap\Tests\TestsUtils\RestTestHelper;
use TypeError;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

class RestFoldersControllerTests extends WP_UnitTestCase
{
    private FolderRepository $repository;
    private MediaFolderAssignmentService $assignments;
    /** @var string[] */
    private array $files = [];

    /**
     * Set up test environment
     *
     * @return void
     */
    public function setUp(): void
    {
        parent::setUp();

        TaxonomyService::register();
        $counters          = new FolderCounterService();
        $this->repository  = new FolderRepository($counters);
        $this->assignments = new MediaFolderAssignmentService($this->repository, $counters);

        $userId = self::factory()->user->create(['role' => 'administrator']);
        wp_set_current_user($userId);

        RestTestHelper::resetServer();
    }

    /**
     * Remove physical attachment fixtures.
     *
     * @return void
     */
    public function tearDown(): void
    {
        foreach ($this->files as $file) {
            wp_delete_file($file);
        }
        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // Auth
    // -------------------------------------------------------------------------

    /**
     * REST discovery hides internal folder routes from users without media library access.
     *
     * @return void
     */
    public function test_discovery_permissions(): void
    {
        $subscriber = self::factory()->user->create(['role' => 'subscriber']);
        foreach ([0, $subscriber] as $userId) {
            wp_set_current_user($userId);
            $index = $this->dispatchRequest(new WP_REST_Request('GET', '/'))->get_data();

            $this->assertNotContains('foldsnap/v1', $index['namespaces']);
            $this->assertContains('wp/v2', $index['namespaces']);
            $this->assertContains('wp-abilities/v1', $index['namespaces']);
            foreach (array_keys($index['routes']) as $route) {
                $this->assertFalse(str_starts_with($route, '/foldsnap/v1'));
            }
            $this->assertArrayHasKey('/wp/v2/posts', $index['routes']);
            $this->assertSame(404, $this->dispatchRequest(new WP_REST_Request('GET', '/foldsnap/v1'))->get_status());
            $this->assertNull($this->dispatchRequest(new WP_REST_Request('OPTIONS', '/foldsnap/v1/folders'))->get_data());
        }
    }

    /**
     * Users with media library access can discover and call the folder routes.
     *
     * @return void
     */
    public function test_authorized_discovery(): void
    {
        $admin = get_current_user_id();
        wp_set_current_user(0);
        $this->dispatchRequest(new WP_REST_Request('GET', '/'));
        wp_set_current_user($admin);

        $index = $this->dispatchRequest(new WP_REST_Request('GET', '/'))->get_data();
        $this->assertContains('foldsnap/v1', $index['namespaces']);
        $this->assertArrayHasKey('/foldsnap/v1/folders', $index['routes']);
        $this->assertArrayHasKey('/wp-abilities/v1/abilities', $index['routes']);
        $namespace = $this->dispatchRequest(new WP_REST_Request('GET', '/foldsnap/v1'));
        $this->assertSame(200, $namespace->get_status());
        $this->assertArrayHasKey('/foldsnap/v1/folders', $namespace->get_data()['routes']);
        $options = $this->dispatchRequest(new WP_REST_Request('OPTIONS', '/foldsnap/v1/folders'));
        $this->assertNotEmpty($options->get_data()['endpoints']);
        $this->assertSame(200, $this->dispatchRequest(new WP_REST_Request('GET', '/foldsnap/v1/folders'))->get_status());
    }

    /**
     * Test unauthorized user gets 401 on folders endpoint
     *
     * @return void
     */
    public function test_anonymous_access(): void
    {
        wp_set_current_user(0);

        $response = $this->dispatchRequest(new WP_REST_Request('GET', '/foldsnap/v1/folders'));

        $this->assertSame(401, $response->get_status());
    }

    /**
     * Test subscriber (no upload_files capability) gets 403
     *
     * @return void
     */
    public function test_subscriber_access(): void
    {
        $subscriberId = self::factory()->user->create(['role' => 'subscriber']);
        wp_set_current_user($subscriberId);

        $response = $this->dispatchRequest(new WP_REST_Request('GET', '/foldsnap/v1/folders'));

        $this->assertSame(403, $response->get_status());
    }

    /**
     * Test archive previews reject both anonymous and non-uploading users.
     *
     * @return void
     */
    public function test_summary_permissions(): void
    {
        $folder     = $this->repository->create('Preview access');
        $subscriber = self::factory()->user->create(['role' => 'subscriber']);
        foreach ([0 => 401, $subscriber => 403] as $userId => $status) {
            wp_set_current_user($userId);
            $request = new WP_REST_Request('GET', '/foldsnap/v1/folders/' . $folder->getId() . '/download-summary');
            $request->set_param('mode', 'all');
            $request->set_param('include_subfolders', false);
            $this->assertSame($status, $this->dispatchRequest($request)->get_status());
        }
    }

    /**
     * Test archive preview validation rejects invalid targets and modes.
     *
     * @return void
     */
    public function test_invalid_summary_selection(): void
    {
        foreach ([0, 999999] as $folderId) {
            $request  = new WP_REST_Request('GET', '/foldsnap/v1/folders/' . $folderId . '/download-summary');
            $response = $this->dispatchRequest($request);
            $this->assertSame(400, $response->get_status());
            $this->assertSame('invalid_argument', $response->get_data()['code']);
        }
        $folder  = $this->repository->create('Preview validation');
        $request = new WP_REST_Request('GET', '/foldsnap/v1/folders/' . $folder->getId() . '/download-summary');
        $request->set_param('mode', 'invalid');
        $response = $this->dispatchRequest($request);
        $this->assertSame(400, $response->get_status());
        $this->assertSame('rest_invalid_param', $response->get_data()['code']);
    }

    // -------------------------------------------------------------------------
    // GET /folders — children mode
    // -------------------------------------------------------------------------

    /**
     * Test default GET /folders returns root-level children with mode=children
     *
     * @return void
     */
    public function test_default_folder_view(): void
    {
        $this->repository->create('Alpha');
        $this->repository->create('Bravo');

        $response = $this->dispatchRequest(new WP_REST_Request('GET', '/foldsnap/v1/folders'));
        $data     = $response->get_data();

        $this->assertSame(200, $response->get_status());
        $this->assertSame('children', $data['mode']);
        $this->assertCount(2, $data['folders']);
        $this->assertSame([0], $data['requested_parent_ids']);
        $this->assertArrayHasKey('root', $data);
        $this->assertArrayNotHasKey('missing_parent_ids', $data);
    }

    /**
     * A parent check distinguishes deleted folders from empty folders and Root.
     *
     * @return void
     */
    public function test_missing_parent_ids(): void
    {
        $empty = $this->repository->create('Empty')->getId();
        $gone  = $this->repository->create('Deleted')->getId();
        wp_delete_term($gone, TaxonomyService::TAXONOMY_NAME);

        $request = new WP_REST_Request('GET', '/foldsnap/v1/folders');
        $request->set_param('parent_ids', [0, $empty, $gone]);
        $request->set_param('check_parents', '1');
        $response = $this->dispatchRequest($request);

        $this->assertSame(200, $response->get_status());
        $this->assertSame([$gone], $response->get_data()['missing_parent_ids']);
    }

    /**
     * Test GET /folders includes the decorated Root folder in the envelope
     *
     * Root is exposed alongside the children list so the client can hydrate
     * `foldersById[0]` without a separate round-trip.
     *
     * @return void
     */
    public function test_root_envelope(): void
    {
        $this->repository->create('Alpha');

        $response = $this->dispatchRequest(new WP_REST_Request('GET', '/foldsnap/v1/folders'));
        $data     = $response->get_data();

        $this->assertArrayHasKey('root', $data);
        $this->assertNotNull($data['root']);
        $this->assertSame(0, $data['root']['id']);
        $this->assertTrue($data['root']['is_root']);
        $this->assertArrayHasKey('total_media_count', $data['root']);
        $this->assertArrayHasKey('has_children', $data['root']);
    }

    /**
     * Test GET /folders does NOT return nested children inline
     *
     * @return void
     */
    public function test_flat_children(): void
    {
        $parent = $this->repository->create('Parent');
        $this->repository->create('Child', $parent->getId());

        $response = $this->dispatchRequest(new WP_REST_Request('GET', '/foldsnap/v1/folders'));
        $data     = $response->get_data();

        // Only the root-level Parent is returned; Child must be fetched via
        // a separate parent_ids[]=Parent.id request.
        $this->assertCount(1, $data['folders']);
        $this->assertSame('Parent', $data['folders'][0]['name']);
        $this->assertArrayNotHasKey('children', $data['folders'][0]);
    }

    /**
     * Test folder rows include decorated fields total_media_count, total_size, has_children
     *
     * @return void
     */
    public function test_folder_decoration(): void
    {
        $parent = $this->repository->create('Parent');
        $child  = $this->repository->create('Child', $parent->getId());

        $att = $this->createAttachmentWithSize(1500);
        $this->assignments->assign($child->getId(), [$att]);

        $response = $this->dispatchRequest(new WP_REST_Request('GET', '/foldsnap/v1/folders'));
        $data     = $response->get_data();

        $parentRow = $data['folders'][0];
        $this->assertSame(1, $parentRow['total_media_count']);
        $this->assertSame(1500, $parentRow['total_size']);
        $this->assertTrue($parentRow['has_children']);
    }

    /**
     * Test parent_ids[] filter returns children of the requested parents
     *
     * @return void
     */
    public function test_parent_filter(): void
    {
        $parent = $this->repository->create('Parent');
        $this->repository->create('A', $parent->getId());
        $this->repository->create('B', $parent->getId());
        $this->repository->create('Other');

        $request = new WP_REST_Request('GET', '/foldsnap/v1/folders');
        $request->set_param('parent_ids', [$parent->getId()]);

        $response = $this->dispatchRequest($request);
        $data     = $response->get_data();

        $this->assertCount(2, $data['folders']);
        $names = array_map(static fn (array $f): string => $f['name'], $data['folders']);
        $this->assertContains('A', $names);
        $this->assertContains('B', $names);
        $this->assertSame([$parent->getId()], $data['requested_parent_ids']);
    }

    /**
     * Test pagination of children mode
     *
     * @return void
     */
    public function test_get_folders_paginates(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->repository->create('Folder ' . $i);
        }

        $request = new WP_REST_Request('GET', '/foldsnap/v1/folders');
        $request->set_param('per_page', '2');
        $request->set_param('page', '2');

        $response = $this->dispatchRequest($request);
        $data     = $response->get_data();

        $this->assertSame(5, $data['total']);
        $this->assertSame(3, $data['total_pages']);
        $this->assertCount(2, $data['folders']);
    }

    // -------------------------------------------------------------------------
    // GET /folders — search mode
    // -------------------------------------------------------------------------

    /**
     * Test search mode returns paginated matches with breadcrumbs
     *
     * @return void
     */
    public function test_folder_search(): void
    {
        $parent = $this->repository->create('Photos');
        $this->repository->create('Photos 2024', $parent->getId());
        $this->repository->create('Documents');

        $request = new WP_REST_Request('GET', '/foldsnap/v1/folders');
        $request->set_param('search', 'Photo');

        $response = $this->dispatchRequest($request);
        $data     = $response->get_data();

        $this->assertSame(200, $response->get_status());
        $this->assertSame('search', $data['mode']);
        $this->assertSame('Photo', $data['query']);
        $this->assertSame(2, $data['total']);
        $this->assertCount(2, $data['results']);

        // Each result has folder + breadcrumb (ancestors only).
        foreach ($data['results'] as $r) {
            $this->assertArrayHasKey('folder', $r);
            $this->assertArrayHasKey('breadcrumb', $r);
        }

        // The nested "Photos 2024" should have one ancestor in its breadcrumb.
        $nested = null;
        foreach ($data['results'] as $r) {
            if ('Photos 2024' === $r['folder']['name']) {
                $nested = $r;
                break;
            }
        }
        $this->assertNotNull($nested);
        // Breadcrumb is ancestors (Root + Photos), excluding the folder itself.
        $this->assertCount(2, $nested['breadcrumb']);
        $this->assertTrue($nested['breadcrumb'][0]['is_root']);
        $this->assertSame('Photos', $nested['breadcrumb'][1]['name']);
    }

    /**
     * Test destination searches order all matches by depth before pagination.
     *
     * @return void
     */
    public function test_destination_search_order(): void
    {
        $parent = $this->repository->create('Parent');
        $nested = $this->repository->create('Match A nested', $parent->getId());
        $deep   = $this->repository->create('Match A deepest', $nested->getId());
        $first  = $this->repository->create('Match B top');
        $second = $this->repository->create('Match C top');
        $ids    = [];
        for ($page = 1; $page <= 2; ++$page) {
            $request = new WP_REST_Request('GET', '/foldsnap/v1/folders');
            $request->set_param('search', 'Match');
            $request->set_param('orderby', 'depth');
            $request->set_param('per_page', 2);
            $request->set_param('page', $page);
            $response = $this->dispatchRequest($request);
            $this->assertSame(200, $response->get_status());
            $data = $response->get_data();
            $this->assertSame(4, $data['total']);
            $this->assertSame(2, $data['total_pages']);
            foreach ($data['results'] as $entry) {
                $ids[] = $entry['folder']['id'];
            }
        }
        $this->assertSame([$first->getId(), $second->getId(), $nested->getId(), $deep->getId()], $ids);
    }

    /**
     * Test search returns mode=search even with no matches
     *
     * @return void
     */
    public function test_empty_search(): void
    {
        $this->repository->create('Photos');

        $request = new WP_REST_Request('GET', '/foldsnap/v1/folders');
        $request->set_param('search', 'xyz');

        $response = $this->dispatchRequest($request);
        $data     = $response->get_data();

        $this->assertSame('search', $data['mode']);
        $this->assertSame(0, $data['total']);
        $this->assertSame([], $data['results']);
    }

    // -------------------------------------------------------------------------
    // GET /folders/{id}/path
    // -------------------------------------------------------------------------

    /**
     * Test path endpoint returns ancestor chain (Root → ... → target)
     *
     * @return void
     */
    public function test_folder_path(): void
    {
        $top   = $this->repository->create('Top');
        $child = $this->repository->create('Child', $top->getId());
        $grand = $this->repository->create('Grand', $child->getId());

        $request  = new WP_REST_Request('GET', '/foldsnap/v1/folders/' . $grand->getId() . '/path');
        $response = $this->dispatchRequest($request);
        $data     = $response->get_data();

        $this->assertSame(200, $response->get_status());
        $this->assertCount(4, $data['path']);
        $this->assertSame(0, $data['path'][0]['id']);
        $this->assertTrue($data['path'][0]['is_root']);
        $this->assertSame($top->getId(), $data['path'][1]['id']);
        $this->assertSame($child->getId(), $data['path'][2]['id']);
        $this->assertSame($grand->getId(), $data['path'][3]['id']);
    }

    /**
     * Test path endpoint returns just Root for id=0
     *
     * @return void
     */
    public function test_root_path(): void
    {
        $request  = new WP_REST_Request('GET', '/foldsnap/v1/folders/0/path');
        $response = $this->dispatchRequest($request);
        $data     = $response->get_data();

        $this->assertSame(200, $response->get_status());
        $this->assertCount(1, $data['path']);
        $this->assertTrue($data['path'][0]['is_root']);
    }

    /**
     * Test path endpoint returns empty path for missing folder
     *
     * @return void
     */
    public function test_missing_folder_path(): void
    {
        $request  = new WP_REST_Request('GET', '/foldsnap/v1/folders/999999/path');
        $response = $this->dispatchRequest($request);
        $data     = $response->get_data();

        $this->assertSame(200, $response->get_status());
        $this->assertSame([], $data['path']);
    }

    // -------------------------------------------------------------------------
    // POST /folders (create)
    // -------------------------------------------------------------------------

    /**
     * Test create folder returns mutation envelope (folder + paths + affected_parents)
     *
     * @return void
     */
    public function test_creation_envelope(): void
    {
        $request = new WP_REST_Request('POST', '/foldsnap/v1/folders');
        $request->set_param('name', 'My Folder');

        $response = $this->dispatchRequest($request);
        $data     = $response->get_data();

        $this->assertSame(201, $response->get_status());
        $this->assertSame('My Folder', $data['folder']['name']);
        $this->assertArrayHasKey('paths', $data);
        $this->assertArrayHasKey('affected_parents', $data);
        $this->assertArrayHasKey('root', $data);
        // Path is [Root, MyFolder] — Root is always the first ancestor.
        $this->assertCount(1, $data['paths']);
        $this->assertCount(2, $data['paths'][0]);
        $this->assertTrue($data['paths'][0][0]['is_root']);
        $this->assertSame('My Folder', $data['paths'][0][1]['name']);
    }

    /**
     * Test create folder under a parent flips parent's has_children
     *
     * @return void
     */
    public function test_new_child_invalidation(): void
    {
        $parent = $this->repository->create('Parent');

        $request = new WP_REST_Request('POST', '/foldsnap/v1/folders');
        $request->set_param('name', 'Child');
        $request->set_param('parent_id', (string) $parent->getId());

        $response = $this->dispatchRequest($request);
        $data     = $response->get_data();

        $this->assertSame(201, $response->get_status());
        $this->assertCount(1, $data['affected_parents']);
        $this->assertSame($parent->getId(), $data['affected_parents'][0]['id']);
        $this->assertTrue($data['affected_parents'][0]['has_children']);
    }

    /**
     * Test create folder requires name
     *
     * @return void
     */
    public function test_required_folder_name(): void
    {
        $request  = new WP_REST_Request('POST', '/foldsnap/v1/folders');
        $response = $this->dispatchRequest($request);

        $this->assertSame(400, $response->get_status());
    }

    /**
     * An invalid color prevents folder creation.
     *
     * @return void
     */
    public function test_invalid_creation_color(): void
    {
        $request = new WP_REST_Request('POST', '/foldsnap/v1/folders');
        $request->set_param('name', 'Rejected');
        $request->set_param('color', 'invalid');

        $response = $this->dispatchRequest($request);

        $this->assertSame(400, $response->get_status());
        $this->assertSame('invalid_argument', $response->get_data()['code']);
        $this->assertSame([], $this->repository->getByParents([0])[0]);
    }

    // -------------------------------------------------------------------------
    // PUT /folders/{id} (update)
    // -------------------------------------------------------------------------

    /**
     * Test update changes name
     *
     * @return void
     */
    public function test_folder_rename(): void
    {
        $folder = $this->repository->create('Old');

        $request = new WP_REST_Request('PUT', '/foldsnap/v1/folders/' . $folder->getId());
        $request->set_param('name', 'New');

        $response = $this->dispatchRequest($request);
        $data     = $response->get_data();

        $this->assertSame(200, $response->get_status());
        $this->assertSame('New', $data['folder']['name']);
    }

    /**
     * An invalid color prevents an update from changing the folder name.
     *
     * @return void
     */
    public function test_invalid_update_color(): void
    {
        $folder = $this->repository->create('Original', 0, '#abc');

        $request = new WP_REST_Request('PUT', '/foldsnap/v1/folders/' . $folder->getId());
        $request->set_param('name', 'Rejected');
        $request->set_param('color', 'invalid');

        $response = $this->dispatchRequest($request);

        $this->assertSame(400, $response->get_status());
        $this->assertSame('invalid_argument', $response->get_data()['code']);
        $stored = $this->repository->getById($folder->getId());
        $this->assertInstanceOf(FolderModel::class, $stored);
        $this->assertSame($folder->toArray(), $stored->toArray());
    }

    /**
     * Test sibling-order endpoint persists deterministic positions.
     *
     * @return void
     */
    public function test_sibling_reordering(): void
    {
        $first  = $this->repository->create('First', 0, '', 0);
        $second = $this->repository->create('Second', 0, '', 1);
        $third  = $this->repository->create('Third', 0, '', 2);

        $request = new WP_REST_Request(
            'PUT',
            '/foldsnap/v1/folders/' . $first->getId() . '/order'
        );
        $request->set_param('target_id', (string) $third->getId());
        $request->set_param('position', 'after');

        $response = $this->dispatchRequest($request);
        $siblings = $this->repository->getByParents([0])[0];

        $this->assertSame(200, $response->get_status());
        $this->assertSame(
            [
                $second->getId(),
                $third->getId(),
                $first->getId(),
            ],
            array_map(static fn (FolderModel $folder): int => $folder->getId(), $siblings)
        );
    }

    /**
     * Test reparenting reports both old and new parents in affected_parents
     *
     * @return void
     */
    public function test_reparent_invalidation(): void
    {
        $oldParent = $this->repository->create('Old Parent');
        $newParent = $this->repository->create('New Parent');
        $child     = $this->repository->create('Child', $oldParent->getId());

        $request = new WP_REST_Request('PUT', '/foldsnap/v1/folders/' . $child->getId());
        $request->set_param('parent_id', (string) $newParent->getId());

        $response = $this->dispatchRequest($request);
        $data     = $response->get_data();

        $this->assertSame(200, $response->get_status());

        $affectedIds = array_map(static fn (array $p): int => $p['id'], $data['affected_parents']);
        $this->assertContains($oldParent->getId(), $affectedIds);
        $this->assertContains($newParent->getId(), $affectedIds);
    }

    /**
     * Test reparent envelope includes ancestor chains for BOTH old and new parents.
     *
     * Without the old chain in `paths`, the client could not refresh counts/sizes
     * upstream of the source folder after a move.
     *
     * @return void
     */
    public function test_reparent_paths(): void
    {
        // Use depth-2 ancestry on the OLD side so a chain that drops a level
        // (oldParent missing while grandparent stays) would fail this test.
        $oldGrandparent = $this->repository->create('Old Grandparent');
        $oldParent      = $this->repository->create('Old Parent', $oldGrandparent->getId());
        $newParent      = $this->repository->create('New Parent');
        $child          = $this->repository->create('Child', $oldParent->getId());

        $request = new WP_REST_Request('PUT', '/foldsnap/v1/folders/' . $child->getId());
        $request->set_param('parent_id', (string) $newParent->getId());

        $response = $this->dispatchRequest($request);
        $data     = $response->get_data();

        $this->assertSame(200, $response->get_status());

        // Reparent must surface BOTH chains as separate entries: destination
        // (Root → newParent → child) and origin (Root → oldGrandparent → oldParent).
        $this->assertCount(2, $data['paths']);

        $chainsByLeafId = [];
        foreach ($data['paths'] as $chain) {
            $leaf                          = end($chain);
            $chainsByLeafId[ $leaf['id'] ] = $chain;
        }

        $destChain = $chainsByLeafId[ $child->getId() ] ?? null;
        $this->assertNotNull($destChain, 'Destination chain must end at the moved child.');
        $destIds = array_map(static fn (array $f): int => $f['id'], $destChain);
        $this->assertContains($newParent->getId(), $destIds);

        $originChain = $chainsByLeafId[ $oldParent->getId() ] ?? null;
        $this->assertNotNull($originChain, 'Origin chain must end at the old parent (not the moved child).');
        $originIds = array_map(static fn (array $f): int => $f['id'], $originChain);
        $this->assertContains($oldGrandparent->getId(), $originIds);
        $this->assertContains($oldParent->getId(), $originIds);
        $this->assertNotContains($child->getId(), $originIds, 'Origin chain must not still contain the moved child.');
    }

    // -------------------------------------------------------------------------
    // DELETE /folders/{id}
    // -------------------------------------------------------------------------

    /**
     * Search shares one Root aggregation while retaining each breadcrumb.
     *
     * @return void
     */
    public function test_root_search_totals(): void
    {
        $parent = $this->repository->create('Search match parent');
        $child  = $this->repository->create('Search match child', $parent->getId());
        $reads  = 0;
        $track  = static function (string $query) use (&$reads): string {
            if (str_contains($query, 'tt.parent AS parent_id') && str_contains($query, 'tt.parent IN (0)')) {
                ++$reads;
            }
            return $query;
        };
        add_filter('query', $track);
        try {
            $request = new WP_REST_Request('GET', '/foldsnap/v1/folders');
            $request->set_param('search', 'Search match');
            $response = $this->dispatchRequest($request);
        } finally {
            remove_filter('query', $track);
        }
        $this->assertSame(200, $response->get_status());
        $results = $response->get_data()['results'];
        $this->assertCount(2, $results);
        $paths = array_column($results, 'breadcrumb');
        $this->assertContains([['id' => 0, 'name' => 'Root', 'is_root' => true]], $paths);
        $this->assertContains([
            [
                'id'      => 0,
                'name'    => 'Root',
                'is_root' => true,
            ],
            [
                'id'      => $parent->getId(),
                'name'    => 'Search match parent',
                'is_root' => false,
            ],
        ], $paths);
        $this->assertSame(1, $reads);
    }

    /**
     * Folder routes expose only the attachments the caller can read.
     *
     * @return void
     */
    public function test_media_read_permissions(): void
    {
        $folder      = $this->repository->create('Shared');
        $allowed     = $this->createAttachmentWithSize(5);
        $private     = $this->createAttachmentWithSize(11);
        $privatePost = self::factory()->post->create(['post_status' => 'private']);
        wp_update_post(['ID' => $private, 'post_parent' => $privatePost, 'post_author' => get_current_user_id()]);
        $this->assignments->assign($folder->getId(), [$allowed, $private]);
        wp_set_current_user(self::factory()->user->create(['role' => 'author']));
        $this->assertTrue(current_user_can('upload_files'));
        $this->assertFalse(current_user_can('read_post', $private));

        $base    = '/foldsnap/v1/';
        $summary = $this->dispatchRequest(new WP_REST_Request('GET', $base . 'folders/' . $folder->getId() . '/download-summary'));
        $this->assertSame(200, $summary->get_status());
        $this->assertSame(['file_count' => 1, 'total_size' => 5, 'skipped_count' => 0], $summary->get_data());

        $hidden  = $this->dispatchRequest(new WP_REST_Request('GET', $base . 'media/' . $private . '/folder-path'));
        $missing = $this->dispatchRequest(new WP_REST_Request('GET', $base . 'media/9999999/folder-path'));
        $this->assertSame(404, $hidden->get_status());
        $this->assertSame($missing->get_data(), $hidden->get_data());
        $visible = $this->dispatchRequest(new WP_REST_Request('GET', $base . 'media/' . $allowed . '/folder-path'));
        $this->assertSame($folder->getId(), $visible->get_data()['path'][1]['id']);

        $list = new WP_REST_Request('GET', $base . 'media');
        $list->set_param('folder_id', $folder->getId());
        $this->assertSame([$allowed], array_column($this->dispatchRequest($list)->get_data()['media'], 'id'));
    }

    /**
     * Batch operations check every affected attachment before changing folder assignments.
     *
     * @return void
     */
    public function test_batch_edit_permissions(): void
    {
        $folder  = $this->repository->create('Parent');
        $child   = $this->repository->create('Child', $folder->getId());
        $allowed = $this->createAttachmentWithSize(5);
        $denied  = $this->createAttachmentWithSize(11);
        $author  = self::factory()->user->create(['role' => 'author']);
        wp_update_post(['ID' => $allowed, 'post_author' => $author]);
        wp_update_post(['ID' => $denied, 'post_author' => get_current_user_id()]);
        $this->assignments->assign($child->getId(), [$allowed, $denied]);
        wp_set_current_user($author);
        $this->assertTrue(current_user_can('edit_post', $allowed));
        $this->assertFalse(current_user_can('edit_post', $denied));
        $base = '/foldsnap/v1/folders/';
        foreach (['POST' => $folder, 'DELETE' => $child] as $method => $target) {
            $request = new WP_REST_Request($method, $base . $target->getId() . '/media');
            $request->set_param('media_ids', [$allowed, $denied]);
            $this->assertSame(403, $this->dispatchRequest($request)->get_status());
            $this->assertSame([$child->getId()], wp_get_object_terms($allowed, TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']));
        }
        foreach (['root', 'delete'] as $mode) {
            $request = new WP_REST_Request('DELETE', $base . $folder->getId());
            $request->set_param('media_action', $mode);
            $this->assertSame(403, $this->dispatchRequest($request)->get_status());
            foreach ([$allowed, $denied] as $id) {
                $this->assertNotNull(get_post($id));
                $this->assertSame([$child->getId()], wp_get_object_terms($id, TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']));
            }
            $this->assertNotNull($this->repository->getById($folder->getId()));
        }
        $move = new WP_REST_Request('POST', $base . $folder->getId() . '/media');
        $move->set_param('media_ids', [$allowed]);
        $this->assertSame(200, $this->dispatchRequest($move)->get_status());
        $this->assertSame([$folder->getId()], wp_get_object_terms($allowed, TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']));
    }

    /**
     * Folder deletion checks edit access even for attachments outside the active media list.
     *
     * @return void
     */
    public function test_inactive_attachment_permissions(): void
    {
        $folder = $this->repository->create('Private media');
        $id     = $this->createAttachmentWithSize(3);
        $this->assignments->assign($folder->getId(), [$id]);
        wp_update_post(['ID' => $id, 'post_status' => 'private', 'post_author' => get_current_user_id()]);
        $admin = get_current_user_id();
        wp_set_current_user(self::factory()->user->create(['role' => 'author']));
        $request = new WP_REST_Request('DELETE', '/foldsnap/v1/folders/' . $folder->getId());
        $request->set_param('media_action', 'delete');
        $this->assertSame(403, $this->dispatchRequest($request)->get_status());
        $this->assertSame([$folder->getId()], wp_get_object_terms($id, TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']));
        wp_set_current_user($admin);
        $this->assertSame(200, $this->dispatchRequest($request)->get_status());
        $this->assertSame('private', get_post_field('post_status', $id, 'raw'));
        $this->assertSame([], wp_get_object_terms($id, TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']));
    }

    /**
     * Non-deletable media survive without a folder; other media and folders are deleted.
     *
     * @return void
     */
    public function test_permanent_delete_permissions(): void
    {
        $parent  = $this->repository->create('Protected parent');
        $child   = $this->repository->create('Protected child', $parent->getId());
        $allowed = $this->createAttachmentWithSize(100);
        $denied  = $this->createAttachmentWithSize(200);
        wp_update_post(['ID' => $allowed, 'post_status' => 'inherit']);
        wp_update_post(['ID' => $denied, 'post_status' => 'inherit']);
        $this->assignments->assign($parent->getId(), [$allowed]);
        $this->assignments->assign($child->getId(), [$denied]);
        $deny = static function (array $caps, string $cap, int $userId, array $args) use ($denied): array {
            return 'delete_post' === $cap && ($args[0] ?? null) === $denied ? ['do_not_allow'] : $caps;
        };
        add_filter('map_meta_cap', $deny, 10, 4);
        try {
            $this->assertTrue(current_user_can('delete_post', $allowed));
            $this->assertFalse(current_user_can('delete_post', $denied));
            $request = new WP_REST_Request('DELETE', '/foldsnap/v1/folders/' . $parent->getId());
            $request->set_param('media_action', 'delete');
            $response = $this->dispatchRequest($request);
        } finally {
            remove_filter('map_meta_cap', $deny, 10);
        }

        $this->assertSame(200, $response->get_status());
        $this->assertTrue($response->get_data()['deleted']);
        $this->assertSame([$child->getId(), $parent->getId()], $response->get_data()['deleted_ids']);
        $this->assertNull(get_post($allowed));
        $this->assertNotNull(get_post($denied));
        $this->assertFileExists(get_attached_file($denied));
        $this->assertSame([], wp_get_object_terms($denied, TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']));
        $this->assertNull($this->repository->getById($parent->getId()));
        $this->assertNull($this->repository->getById($child->getId()));
    }

    /**
     * A veto leaves the surviving media unassigned while folder deletion completes.
     *
     * @dataProvider deletionVetoCases
     *
     * @param bool $vetoLast Whether the last rather than first deletion is vetoed.
     *
     * @return void
     */
    public function test_permanent_delete_veto(bool $vetoLast): void
    {
        $parent = $this->repository->create('Veto parent');
        $child  = $this->repository->create('Veto child', $parent->getId());
        $first  = $this->createAttachmentWithSize(100);
        $last   = $this->createAttachmentWithSize(200);
        $this->assignments->assign($parent->getId(), [$first]);
        $this->assignments->assign($child->getId(), [$last]);
        $recalculator = new CountersRecalculator(new FolderCounterService());
        do {
            $progress = $recalculator->processChunk(100);
        } while (! $progress['done']);
        $vetoedId  = $vetoLast ? $last : $first;
        $deletedId = $vetoLast ? $first : $last;
        $veto      = static function (mixed $delete, WP_Post $post) use ($vetoedId): mixed {
            return $post->ID === $vetoedId ? false : $delete;
        };
        add_filter('pre_delete_attachment', $veto, 10, 2);
        try {
            $request = new WP_REST_Request('DELETE', '/foldsnap/v1/folders/' . $parent->getId());
            $request->set_param('media_action', 'delete');
            $response = $this->dispatchRequest($request);
        } finally {
            remove_filter('pre_delete_attachment', $veto, 10);
        }
        $this->assertSame(200, $response->get_status());
        $this->assertTrue($response->get_data()['deleted']);
        $this->assertSame([$child->getId(), $parent->getId()], $response->get_data()['deleted_ids']);
        $this->assertNotNull(get_post($vetoedId));
        $this->assertFileExists(get_attached_file($vetoedId));
        $this->assertSame([], wp_get_object_terms($vetoedId, TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']));
        $this->assertNull(get_post($deletedId));
        $this->assertNull($this->repository->getById($parent->getId()));
        $this->assertNull($this->repository->getById($child->getId()));
        $root  = $response->get_data()['root'];
        $bytes = $vetoLast ? 200 : 100;
        $this->assertSame(1, $root['media_count']);
        $this->assertSame(1, $root['total_media_count']);
        $this->assertSame($bytes, $root['total_size']);
        $this->assertSame(1, $root['total_disk_file_count']);
        $this->assertSame($bytes, $root['total_disk_size']);
    }

    /**
     * Provide scenarios in which attachment deletion is vetoed.
     *
     * @return array<string,array{bool}> Failure before and after another deletion.
     */
    public static function deletionVetoCases(): array
    {
        return [
            'first deletion vetoed' => [false],
            'last deletion vetoed'  => [true],
        ];
    }

    /**
     * Test delete folder returns deleted=true and old parent in affected
     *
     * @return void
     */
    public function test_deletion_envelope(): void
    {
        $parent = $this->repository->create('Parent');
        $child  = $this->repository->create('Child', $parent->getId());

        $request  = new WP_REST_Request('DELETE', '/foldsnap/v1/folders/' . $child->getId());
        $response = $this->dispatchRequest($request);
        $data     = $response->get_data();

        $this->assertSame(200, $response->get_status());
        $this->assertTrue($data['deleted']);
        $this->assertSame($child->getId(), $data['id']);

        $affectedIds = array_map(static fn (array $p): int => $p['id'], $data['affected_parents']);
        $this->assertContains($parent->getId(), $affectedIds);

        // Parent no longer has children after the delete.
        foreach ($data['affected_parents'] as $entry) {
            if ($entry['id'] === $parent->getId()) {
                $this->assertFalse($entry['has_children']);
            }
        }
    }

    /**
     * Test delete root-level folder skips parent ID 0 in affected
     *
     * @return void
     */
    public function test_root_deletion(): void
    {
        $folder = $this->repository->create('Root');

        $request  = new WP_REST_Request('DELETE', '/foldsnap/v1/folders/' . $folder->getId());
        $response = $this->dispatchRequest($request);
        $data     = $response->get_data();

        $this->assertSame(200, $response->get_status());
        $this->assertSame([], $data['affected_parents']);
    }

    /**
     * Test delete missing folder returns 400
     *
     * @return void
     */
    public function test_missing_folder_deletion(): void
    {
        $response = $this->dispatchRequest(new WP_REST_Request('DELETE', '/foldsnap/v1/folders/999999'));

        $this->assertSame(400, $response->get_status());
    }

    // -------------------------------------------------------------------------
    // Media assignment
    // -------------------------------------------------------------------------

    /**
     * Test assignMedia returns mutation envelope with destination chain
     *
     * @return void
     */
    public function test_assignment_envelope(): void
    {
        $parent = $this->repository->create('Parent');
        $child  = $this->repository->create('Child', $parent->getId());
        $att    = $this->createAttachmentWithSize(800);

        $request = new WP_REST_Request('POST', '/foldsnap/v1/folders/' . $child->getId() . '/media');
        $request->set_param('media_ids', [$att]);

        $response = $this->dispatchRequest($request);
        $data     = $response->get_data();

        $this->assertSame(200, $response->get_status());
        $this->assertTrue($data['assigned']);
        // Chain is Root → Parent → Child.
        $this->assertCount(1, $data['paths']);
        $this->assertCount(3, $data['paths'][0]);
        $this->assertTrue($data['paths'][0][0]['is_root']);
        $this->assertSame($parent->getId(), $data['paths'][0][1]['id']);
        $this->assertSame($child->getId(), $data['paths'][0][2]['id']);
        // Parent's total includes the just-assigned media.
        $this->assertSame(1, $data['paths'][0][1]['total_media_count']);
        $this->assertSame(800, $data['paths'][0][1]['total_size']);
    }

    /**
     * Test assignMedia includes origin chains so previous folders refresh
     *
     * Moving a media from one folder to another must surface BOTH ancestor
     * chains in `paths`: the destination chain (gained the media) and the
     * origin chain (lost it). Without this the origin's total_media_count
     * stays stale until a full refetch.
     *
     * @return void
     */
    public function test_reassignment_paths(): void
    {
        $originParent = $this->repository->create('OriginParent');
        $origin       = $this->repository->create('Origin', $originParent->getId());
        $destParent   = $this->repository->create('DestParent');
        $dest         = $this->repository->create('Dest', $destParent->getId());

        $att = $this->createAttachmentWithSize(500);
        $this->assignments->assign($origin->getId(), [$att]);

        $request = new WP_REST_Request('POST', '/foldsnap/v1/folders/' . $dest->getId() . '/media');
        $request->set_param('media_ids', [$att]);

        $response = $this->dispatchRequest($request);
        $data     = $response->get_data();

        $this->assertSame(200, $response->get_status());
        $this->assertCount(2, $data['paths'], 'expected destination + origin chains');

        // First chain is always the destination: Root → DestParent → Dest.
        $destChain = $data['paths'][0];
        $this->assertCount(3, $destChain);
        $this->assertTrue($destChain[0]['is_root']);
        $this->assertSame($destParent->getId(), $destChain[1]['id']);
        $this->assertSame($dest->getId(), $destChain[2]['id']);
        $this->assertSame(1, $destChain[1]['total_media_count']);
        $this->assertSame(500, $destChain[1]['total_size']);

        // Second chain is the origin: Root → OriginParent → Origin, totals at 0.
        $originChain = $data['paths'][1];
        $this->assertCount(3, $originChain);
        $this->assertTrue($originChain[0]['is_root']);
        $this->assertSame($originParent->getId(), $originChain[1]['id']);
        $this->assertSame($origin->getId(), $originChain[2]['id']);
        $this->assertSame(0, $originChain[1]['total_media_count']);
        $this->assertSame(0, $originChain[1]['total_size']);

        // Origin's parent should also appear in affected_parents so the UI
        // can refresh its has_children chevron if needed.
        $affectedIds = array_column($data['affected_parents'], 'id');
        $this->assertContains($origin->getId(), $affectedIds);
    }

    /**
     * Test assignMedia rejects missing media_ids
     *
     * @return void
     */
    public function test_required_media_ids(): void
    {
        $folder = $this->repository->create('Folder');

        $request  = new WP_REST_Request('POST', '/foldsnap/v1/folders/' . $folder->getId() . '/media');
        $response = $this->dispatchRequest($request);

        $this->assertSame(400, $response->get_status());
    }

    /**
     * Test removeMedia returns updated path totals
     *
     * @return void
     */
    public function test_removal_envelope(): void
    {
        $folder = $this->repository->create('Folder');
        $att    = $this->createAttachmentWithSize(500);
        $this->assignments->assign($folder->getId(), [$att]);

        $request = new WP_REST_Request('DELETE', '/foldsnap/v1/folders/' . $folder->getId() . '/media');
        $request->set_param('media_ids', [$att]);

        $response = $this->dispatchRequest($request);
        $data     = $response->get_data();

        $this->assertSame(200, $response->get_status());
        $this->assertTrue($data['removed']);
        $this->assertSame(0, $data['folder']['total_media_count']);
        $this->assertSame(0, $data['folder']['total_size']);
    }

    // -------------------------------------------------------------------------
    // GET /media
    // -------------------------------------------------------------------------

    /**
     * Test get media for an assigned folder returns its attachments
     *
     * @return void
     */
    public function test_assigned_media(): void
    {
        $folder = $this->repository->create('Photos');
        $att    = $this->factory()->attachment->create();
        $this->assignments->assign($folder->getId(), [$att]);

        $request = new WP_REST_Request('GET', '/foldsnap/v1/media');
        $request->set_param('folder_id', (string) $folder->getId());

        $response = $this->dispatchRequest($request);
        $data     = $response->get_data();

        $this->assertSame(200, $response->get_status());
        $this->assertSame(1, $data['total']);
        $this->assertCount(1, $data['media']);
        $this->assertSame($att, $data['media'][0]['id']);
    }

    /**
     * Test get media with folder_id=0 returns unassigned
     *
     * @return void
     */
    public function test_unassigned_media(): void
    {
        $folder   = $this->repository->create('Photos');
        $assigned = $this->factory()->attachment->create();
        $this->factory()->attachment->create();

        $this->assignments->assign($folder->getId(), [$assigned]);

        $request = new WP_REST_Request('GET', '/foldsnap/v1/media');
        $request->set_param('folder_id', '0');

        $response = $this->dispatchRequest($request);
        $data     = $response->get_data();

        $this->assertSame(1, $data['total']);
    }

    /**
     * Test get media requires folder_id parameter
     *
     * @return void
     */
    public function test_required_folder_filter(): void
    {
        $response = $this->dispatchRequest(new WP_REST_Request('GET', '/foldsnap/v1/media'));

        $this->assertSame(400, $response->get_status());
    }

    /**
     * Test get media returns empty for empty folder
     *
     * @return void
     */
    public function test_empty_folder_media(): void
    {
        $folder = $this->repository->create('Empty');

        $request = new WP_REST_Request('GET', '/foldsnap/v1/media');
        $request->set_param('folder_id', (string) $folder->getId());

        $response = $this->dispatchRequest($request);
        $data     = $response->get_data();

        $this->assertSame(200, $response->get_status());
        $this->assertSame([], $data['media']);
        $this->assertSame(0, $data['total']);
    }

    /**
     * Test attachment folder path returns the complete assigned breadcrumb.
     *
     * @return void
     */
    public function test_attachment_path(): void
    {
        $parent     = $this->repository->create('Photos');
        $child      = $this->repository->create('Trips', $parent->getId());
        $attachment = $this->factory()->attachment->create();
        $this->assignments->assign($child->getId(), [$attachment]);

        $response = $this->dispatchRequest(
            new WP_REST_Request(
                'GET',
                '/foldsnap/v1/media/' . $attachment . '/folder-path'
            )
        );
        $data     = $response->get_data();

        $this->assertSame(200, $response->get_status());
        $this->assertSame(['Root', 'Photos', 'Trips'], wp_list_pluck($data['path'], 'name'));
        $this->assertSame([0, $parent->getId(), $child->getId()], wp_list_pluck($data['path'], 'id'));
    }

    /**
     * Test an unassigned attachment resolves to Root.
     *
     * @return void
     */
    public function test_unassigned_attachment_path(): void
    {
        $attachment = $this->factory()->attachment->create();

        $response = $this->dispatchRequest(
            new WP_REST_Request(
                'GET',
                '/foldsnap/v1/media/' . $attachment . '/folder-path'
            )
        );
        $data     = $response->get_data();

        $this->assertSame(200, $response->get_status());
        $this->assertCount(1, $data['path']);
        $this->assertSame(0, $data['path'][0]['id']);
        $this->assertTrue($data['path'][0]['is_root']);
    }

    /**
     * Test attachment folder path rejects unknown attachment IDs.
     *
     * @return void
     */
    public function test_unknown_attachment_path(): void
    {
        $response = $this->dispatchRequest(
            new WP_REST_Request('GET', '/foldsnap/v1/media/999999/folder-path')
        );

        $this->assertSame(404, $response->get_status());
        $this->assertSame('invalid_attachment', $response->get_data()['code']);
    }

    /**
     * Test POST /folders/recalculate runs and reports completion on empty tree
     *
     * @return void
     */
    public function test_recount_completion(): void
    {
        $request = new WP_REST_Request('POST', '/foldsnap/v1/folders/recalculate');
        $request->set_param('limit', 10);

        $response = $this->dispatchRequest($request);
        $data     = $response->get_data();

        $this->assertSame(200, $response->get_status());
        $this->assertTrue($data['done']);
        $this->assertSame(0, $data['processed']);
        $this->assertSame(0, $data['remaining']);
        $this->assertSame(number_format_i18n(0), $data['library_status']['mediaCount']);
        $this->assertNotSame('Not recorded yet', $data['library_status']['lastSync']);
    }

    /**
     * Test POST /folders/recalculate with reset=true clears the pending stack
     *
     * @return void
     */
    public function test_recount_reset(): void
    {
        // Pre-populate the pending stack and the "already initialized" flag
        // as if a previous run had been interrupted halfway.
        update_option(CountersRecalculator::OPT_STACK, [42, 99], false);
        update_option(CountersRecalculator::OPT_INITIALIZED, '1');

        $request = new WP_REST_Request('POST', '/foldsnap/v1/folders/recalculate');
        $request->set_param('limit', 10);
        $request->set_param('reset', true);

        $response = $this->dispatchRequest($request);
        $data     = $response->get_data();

        $this->assertSame(200, $response->get_status());
        $this->assertTrue($data['done']);

        // After reset on an empty tree the stack is rebuilt from scratch and
        // immediately drained — and the initialized flag is set back to '1'
        // by the completion path. The key invariant the reset path
        // guarantees: the stale [42, 99] entries are gone.
        $stack = get_option(CountersRecalculator::OPT_STACK, null);
        $this->assertSame([], (array) $stack);

        // Stale ids must be discarded, not processed; an empty tree means
        // zero work — anything > 0 would mean the stale [42, 99] leaked through.
        $this->assertSame(0, $data['processed']);
    }

    /**
     * Test POST /folders/recalculate is forbidden for non-admins
     *
     * @return void
     */
    public function test_recount_permissions(): void
    {
        $subscriberId = self::factory()->user->create(['role' => 'subscriber']);
        wp_set_current_user($subscriberId);

        $response = $this->dispatchRequest(new WP_REST_Request('POST', '/foldsnap/v1/folders/recalculate'));

        $this->assertSame(403, $response->get_status());
    }

    /**
     * Dispatch a REST request through the server
     *
     * @param WP_REST_Request $request REST request object
     *
     * @return WP_REST_Response
     */
    private function dispatchRequest(WP_REST_Request $request): WP_REST_Response
    {
        return rest_do_request($request);
    }

    /**
     * Create an attachment with filesize in its metadata
     *
     * @param int $fileSize File size in bytes
     *
     * @return int Attachment post ID
     */
    private function createAttachmentWithSize(int $fileSize): int
    {
        $attachmentId = $this->factory()->attachment->create();

        $path = wp_tempnam('foldsnap-rest.bin');
        if (! is_string($path)) {
            $this->fail('Unable to create attachment fixture.');
        }
        file_put_contents($path, str_repeat('x', $fileSize));
        $this->files[] = $path;
        update_attached_file($attachmentId, $path);
        update_post_meta($attachmentId, Database::ATTACHMENT_FILESIZE_META, (string) $fileSize);

        return $attachmentId;
    }
    /**
     * Unexpected handler errors return a generic REST response.
     *
     * @return void
     */
    public function test_unexpected_rest_error(): void
    {
        $folder = $this->repository->create('Error boundary');
        $fail   = static function (): void {
            throw new TypeError('Private internal failure');
        };
        add_filter('get_term', $fail);
        try {
            $response = $this->dispatchRequest(new WP_REST_Request('GET', '/foldsnap/v1/folders/' . $folder->getId() . '/path'));
        } finally {
            remove_filter('get_term', $fail);
        }
        $this->assertSame(500, $response->get_status());
        $this->assertSame('server_error', $response->get_data()['code']);
        $this->assertSame('An unexpected error occurred.', $response->get_data()['message']);
    }
}
