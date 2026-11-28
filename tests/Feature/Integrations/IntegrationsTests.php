<?php

/**
 * Integration contracts exercised against WordPress and real plugin services.
 *
 * @package FoldSnap\Tests
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Feature\Integrations;

use FoldSnap\Core\Bootstrap;
use FoldSnap\Core\Integrations\AbilityPermission;
use FoldSnap\Core\Integrations\ApiRegistry;
use FoldSnap\Core\Integrations\CliRegistrar;
use FoldSnap\Core\Integrations\Integrations;
use FoldSnap\Services\TaxonomyService;
use FoldSnap\Services\Integrations\DownloadService;
use FoldSnap\Services\CountersRecalculator;
use FoldSnap\Services\RecalculationScheduleService;
use FoldSnap\Core\Integrations\AbstractApiGroup;
use FoldSnap\Core\Integrations\ApiSchemas;
use LogicException;
use WP_REST_Request;
use WP_Error;
use ZipArchive;
use WP_UnitTestCase;

class IntegrationsTests extends WP_UnitTestCase
{
    private ApiRegistry $registry;
    private CliRegistrar $cli;
    /** @var list<int> */
    private array $attachments = [];
    /** @var list<string> */
    private array $files = [];
    /** @var list<string> */
    private array $tokens = [];

    /** @return void */
    public function setUp(): void
    {
        parent::setUp();
        TaxonomyService::register();
        $this->registry = Integrations::createRegistry();
        $this->cli      = new CliRegistrar($this->registry);
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        delete_option(AbilityPermission::OPTION);
    }

    /** @return void */
    public function tearDown(): void
    {
        foreach ($this->tokens as $token) {
            (new DownloadService())->cleanup(hash('sha256', $token));
        }
        foreach ($this->attachments as $id) {
            wp_delete_attachment($id, true);
        }
        do_action('foldsnap_flush_attachment_counters');
        foreach ($this->files as $file) {
            if (is_file($file)) {
                wp_delete_file($file);
            }
        }
        wp_set_current_user(0);
        parent::tearDown();
    }

    /** @return void */
    public function test_cli_and_ability_share_folder_operations_with_distinct_authorization(): void
    {
        wp_set_current_user(0);
        $folder = $this->cli->execute('folder', 'create', ['Travel'], []);
        $this->assertIsArray($folder);
        $this->assertSame('Travel', $folder['name']);
        $id     = $folder['id'];
        $denied = $this->registry->execute('folder', 'info', ['folder_id' => $id]);
        $this->assertWPError($denied);
        $this->assertSame('foldsnap_permission_denied', $denied->get_error_code());
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $ability = wp_get_ability('foldsnap/folder-info');
        $this->assertNotNull($ability);
        $info = $ability->execute(['folder_id' => $id]);
        $this->assertIsArray($info);
        $this->assertSame('Travel', $info['name']);
        $this->assertSame([0, $id], array_column($info['path'], 'id'));
        $blocked = wp_get_ability('foldsnap/folder-delete')->execute(['folder_id' => $id]);
        $this->assertWPError($blocked);
        $this->assertSame('foldsnap_unsafe_disabled', $blocked->get_error_code());
        wp_set_current_user(0);
        $deleted = $this->cli->execute('folder', 'delete', [(string) $id], []);
        $this->assertSame(['deleted_ids' => [$id]], $deleted);
        $this->assertNull(get_term($id, TaxonomyService::TAXONOMY_NAME));
    }

    /** @return void */
    public function test_disabling_abilities_blocks_registered_callbacks_but_keeps_cli_available(): void
    {
        $ability = wp_get_ability('foldsnap/plugin-info');
        $this->assertNotNull($ability);
        update_option(AbilityPermission::OPTION, AbilityPermission::DISABLED);
        $blocked = $ability->execute();
        $this->assertWPError($blocked);
        $this->assertSame('foldsnap_abilities_disabled', $blocked->get_error_code());
        $this->assertSame(403, $blocked->get_error_data()['status']);
        wp_set_current_user(0);
        $info = $this->cli->execute('plugin', 'info', [], []);
        $this->assertIsArray($info);
        $this->assertSame(FOLDSNAP_VERSION, $info['version']);
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        update_option(AbilityPermission::OPTION, AbilityPermission::ENABLED);
        $this->assertIsArray($ability->execute());
    }

    /** @return void */
    public function test_folder_navigation_and_mutations_preserve_hierarchy_and_metadata(): void
    {
        $parent = $this->runCommand('folder', 'create', ['name' => 'Trips']);
        $first  = $this->runCommand('folder', 'create', ['name' => 'First', 'parent_id' => $parent['id'], 'color' => '#ff0000']);
        $second = $this->runCommand('folder', 'create', ['name' => 'Second', 'parent_id' => $parent['id']]);
        $leaf   = $this->runCommand('folder', 'create', ['name' => 'Leaf', 'parent_id' => $first['id']]);
        $info   = $this->runCommand('folder', 'info', ['folder_id' => $parent['id']]);
        $this->assertSame(2, $info['subfolder_count']);
        $this->assertSame(3, $info['total_subfolder_count']);
        $page = $this->runCommand('folder', 'list', ['parent_id' => $parent['id'], 'per_page' => 1, 'page' => 2]);
        $this->assertSame(2, $page['total']);
        $this->assertSame(2, $page['total_pages']);
        $this->assertSame($second['id'], $page['items'][0]['id']);
        $tree = $this->runCommand('folder', 'tree', ['folder_id' => $parent['id'], 'depth' => 1]);
        $this->assertTrue($tree['truncated']);
        $tree = $this->runCommand('folder', 'tree', ['folder_id' => $parent['id'], 'depth' => 3]);
        $this->assertFalse($tree['truncated']);
        $this->assertSame([$first['id'], $second['id'], $leaf['id']], array_column($tree['items'], 'id'));
        $limited = $this->runCommand('folder', 'tree', ['folder_id' => $parent['id'], 'max_nodes' => 1]);
        $this->assertCount(1, $limited['items']);
        $this->assertTrue($limited['truncated']);
        $updated = $this->runCommand('folder', 'update', ['folder_id' => $first['id'], 'name' => 'Renamed']);
        $this->assertSame('#ff0000', $updated['color']);
        $this->runCommand('folder', 'reorder', ['folder_id' => $second['id'], 'target_id' => $first['id'], 'position' => 'before']);
        $ordered = $this->runCommand('folder', 'list', ['parent_id' => $parent['id']]);
        $this->assertSame([$second['id'], $first['id']], array_column($ordered['items'], 'id'));
        $this->runCommand('folder', 'move', ['folder_id' => $first['id'], 'parent_id' => 0]);
        $search = $this->runCommand('folder', 'search', ['search' => 'Leaf', 'orderby' => 'depth']);
        $this->assertSame([0, $first['id'], $leaf['id']], array_column($search['items'][0]['path'], 'id'));
        $cycle = $this->registry->execute('folder', 'move', ['folder_id' => $first['id'], 'parent_id' => $leaf['id']], true);
        $this->assertWPError($cycle);
        $summary = $this->runCommand('folder', 'deletion-summary', ['folder_id' => $first['id']]);
        $this->assertSame(['subfolder_count' => 1, 'media_count' => 0], $summary);
        $deleted = $this->runCommand('folder', 'delete', ['folder_id' => $first['id']]);
        $this->assertSame([$leaf['id'], $first['id']], $deleted['deleted_ids']);
    }

    /** @return void */
    public function test_native_ability_rest_routes_validate_input_methods_and_permissions(): void
    {
        $request = new WP_REST_Request('POST', '/wp-abilities/v1/abilities/foldsnap/folder-create/run');
        $request->set_header('Content-Type', 'application/json');
        $request->set_body(wp_json_encode(['input' => ['name' => 'From REST']]));
        $response = rest_do_request($request);
        $this->assertSame(200, $response->get_status(), wp_json_encode($response->get_data()));
        $id  = $response->get_data()['id'];
        $get = new WP_REST_Request('GET', '/wp-abilities/v1/abilities/foldsnap/folder-info/run');
        $get->set_query_params(['input' => ['folder_id' => $id]]);
        $this->assertSame('From REST', rest_do_request($get)->get_data()['name']);
        $get->set_query_params(['input' => ['folder_id' => $id, 'cli' => true]]);
        $this->assertSame(400, rest_do_request($get)->get_status());
        $wrongMethod = new WP_REST_Request('POST', '/wp-abilities/v1/abilities/foldsnap/folder-info/run');
        $this->assertSame(405, rest_do_request($wrongMethod)->get_status());
        $delete = new WP_REST_Request('DELETE', '/wp-abilities/v1/abilities/foldsnap/folder-delete/run');
        $delete->set_query_params(['input' => ['folder_id' => $id]]);
        $this->assertSame(403, rest_do_request($delete)->get_status());
        $this->assertNotNull(get_term($id, TaxonomyService::TAXONOMY_NAME));
        update_option(AbilityPermission::OPTION, AbilityPermission::UNSAFE);
        $this->assertSame(200, rest_do_request($delete)->get_status());
        $this->assertNull(get_term($id, TaxonomyService::TAXONOMY_NAME));
        wp_set_current_user(self::factory()->user->create(['role' => 'subscriber']));
        $this->assertSame(403, rest_do_request($request)->get_status());
        $this->assertFalse(wp_has_ability('foldsnap/preferences-info'));
    }

    /** @return void */
    public function test_media_upload_move_list_update_and_delete_use_real_files_and_permissions(): void
    {
        $folder = $this->runCommand('folder', 'create', ['name' => 'Pictures']);
        $child  = $this->runCommand('folder', 'create', ['name' => 'Child', 'parent_id' => $folder['id']]);
        $media  = $this->upload($child['id']);
        $this->assertSame($child['id'], $media['folder_id']);
        $this->assertGreaterThan(0, $media['file_size']);
        $this->assertNotEmpty($media['files']);
        $this->assertArrayNotHasKey('path', $media['files'][0]);
        $direct = $this->runCommand('media', 'list', ['folder_id' => $folder['id']]);
        $this->assertSame(0, $direct['total']);
        $recursive = $this->runCommand('media', 'list', ['folder_id' => $folder['id'], 'include_subfolders' => true, 'mime_type' => 'image/png']);
        $this->assertSame([$media['id']], array_column($recursive['items'], 'id'));
        $updated = $this->runCommand('media', 'update', ['media_id' => $media['id'], 'title' => 'Changed', 'alt' => 'C:\\Photos']);
        $this->assertSame('Changed', $updated['title']);
        $this->assertSame('C:\\Photos', $updated['alt']);
        $this->runCommand('media', 'move', ['media_ids' => [$media['id']], 'folder_id' => 0]);
        $root = $this->runCommand('media', 'list', ['folder_id' => 0]);
        $this->assertContains($media['id'], array_column($root['items'], 'id'));
        wp_set_current_user(self::factory()->user->create(['role' => 'author']));
        $denied = $this->registry->execute('media', 'update', ['media_id' => $media['id'], 'title' => 'Forbidden']);
        $this->assertWPError($denied);
        $this->assertSame('Changed', get_post($media['id'])->post_title);
        update_option(AbilityPermission::OPTION, AbilityPermission::UNSAFE);
        $deniedDelete = $this->registry->execute('media', 'delete', ['media_ids' => [$media['id']]]);
        $this->assertIsArray($deniedDelete);
        $this->assertFalse($deniedDelete['items'][0]['deleted']);
        $path = get_attached_file($media['id']);
        wp_set_current_user(0);
        $deleted = $this->cli->execute('media', 'delete', [(string) $media['id']], []);
        $this->assertSame(['items' => [['id' => $media['id'], 'deleted' => true]]], $deleted);
        $this->assertFileDoesNotExist($path);
    }

    /** @return void */
    public function test_folder_delete_preserves_media_by_default_and_cli_can_delete_media_without_user(): void
    {
        $folder = $this->runCommand('folder', 'create', ['name' => 'Preserve']);
        $media  = $this->upload($folder['id']);
        $this->runCommand('folder', 'delete', ['folder_id' => $folder['id']]);
        $this->assertNotNull(get_post($media['id']));
        $this->assertSame(0, $this->runCommand('media', 'info', ['media_id' => $media['id']])['folder_id']);
        $folder = $this->runCommand('folder', 'create', ['name' => 'Remove']);
        $this->runCommand('media', 'move', ['media_ids' => [$media['id']], 'folder_id' => $folder['id']]);
        $path = get_attached_file($media['id']);
        wp_set_current_user(0);
        $deleted = $this->cli->execute('folder', 'delete', [(string) $folder['id']], ['media_action' => 'delete']);
        $this->assertSame([$folder['id']], $deleted['deleted_ids']);
        $this->assertNull(get_post($media['id']));
        $this->assertFileDoesNotExist($path);
    }

    /** @return void */
    public function test_downloads_preserve_sources_enforce_owner_and_expire_archives(): void
    {
        $folder  = $this->runCommand('folder', 'create', ['name' => 'Archive']);
        $media   = $this->upload($folder['id']);
        $summary = $this->runCommand('folder', 'download-summary', ['folder_id' => $folder['id']]);
        $this->assertSame(1, $summary['file_count']);
        $archive = $this->registry->execute('folder', 'download', ['folder_id' => $folder['id']]);
        $this->assertIsArray($archive);
        $this->assertArrayNotHasKey('path', $archive);
        $token          = basename($archive['download_url']);
        $this->tokens[] = $token;
        $service        = new DownloadService();
        $record         = $service->get($token);
        $this->assertIsArray($record);
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($record['path']));
        $this->assertNotFalse($zip->locateName('Archive/' . $media['files'][0]['filename']));
        $zip->close();
        $owner = get_current_user_id();
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $denied = $service->get($token);
        $this->assertWPError($denied);
        $this->assertSame('foldsnap_download_forbidden', $denied->get_error_code());
        wp_set_current_user($owner);
        $request = new WP_REST_Request('GET', '/foldsnap/v1/downloads/' . $token);
        $this->assertSame(200, rest_do_request($request)->get_status());
        $service->cleanup(hash('sha256', $token));
        $this->assertFileDoesNotExist($record['path']);
        $this->assertWPError($service->get($token));
        $output        = sys_get_temp_dir() . '/foldsnap-copy-' . wp_generate_uuid4() . '.png';
        $this->files[] = $output;
        wp_set_current_user(0);
        $download = $this->cli->execute('media', 'download', [(string) $media['id']], ['output' => $output]);
        $this->assertIsArray($download);
        $this->assertSame(hash_file('sha256', get_attached_file($media['id'])), hash_file('sha256', $output));
        $overwrite = $this->cli->execute('media', 'download', [(string) $media['id']], ['output' => $output]);
        $this->assertWPError($overwrite);
        $this->assertFileExists(get_attached_file($media['id']));
    }

    /** @return void */
    public function test_expired_downloads_and_deactivation_remove_archives_but_preserve_originals(): void
    {
        $folder  = $this->runCommand('folder', 'create', ['name' => 'Expiry']);
        $media   = $this->upload($folder['id']);
        $service = new DownloadService();
        $archive = $this->registry->execute('folder', 'download', ['folder_id' => $folder['id']]);
        $this->assertIsArray($archive);
        $token          = basename($archive['download_url']);
        $this->tokens[] = $token;
        $record         = $service->get($token);
        $this->assertIsArray($record);
        $record['expires_at'] = time() - 1;
        update_option('foldsnap_opt_download_' . hash('sha256', $token), $record);
        $expired = $service->get($token);
        $this->assertWPError($expired);
        $this->assertSame('foldsnap_download_expired', $expired->get_error_code());
        $this->assertFileDoesNotExist($record['path']);
        $this->assertFalse(wp_next_scheduled(DownloadService::CLEANUP_ACTION, [hash('sha256', $token)]));

        $archive  = $this->registry->execute('folder', 'download', ['folder_id' => $folder['id']]);
        $original = $this->registry->execute('media', 'download', ['media_id' => $media['id']]);
        $this->assertIsArray($archive);
        $this->assertIsArray($original);
        $archiveToken   = basename($archive['download_url']);
        $originalToken  = basename($original['download_url']);
        $this->tokens[] = $archiveToken;
        $this->tokens[] = $originalToken;
        $record         = $service->get($archiveToken);
        $this->assertIsArray($record);
        Bootstrap::deactivate(false);
        $this->assertWPError($service->get($archiveToken));
        $this->assertWPError($service->get($originalToken));
        $this->assertFileDoesNotExist($record['path']);
        $this->assertFileExists(get_attached_file($media['id']));
        $this->assertFalse(wp_next_scheduled(DownloadService::CLEANUP_ACTION, [hash('sha256', $archiveToken)]));
    }

    /** @return void */
    public function test_upload_rejects_invalid_sources_and_does_not_create_orphan_media(): void
    {
        $before = get_posts(['post_type' => 'attachment', 'post_status' => 'inherit', 'numberposts' => -1, 'fields' => 'ids']);
        foreach (
            [
                ['source_url' => 'http://127.0.0.1/private.png'],
                [
                    'filename'       => 'shell.php',
                    'content_base64' => base64_encode('<?php echo 1;'),
                ],
                [
                    'filename'       => 'photo.png',
                    'content_base64' => 'not base64!',
                ],
                [
                    'filename'       => 'photo.png',
                    'content_base64' => 'YWJj',
                    'source_url'     => 'https://example.com/photo.png',
                ],
                ['source' => '/etc/passwd'],
                [],
            ] as $input
        ) {
            $this->assertWPError($this->registry->execute('media', 'upload', $input));
        }
        $after = get_posts(['post_type' => 'attachment', 'post_status' => 'inherit', 'numberposts' => -1, 'fields' => 'ids']);
        $this->assertSame($before, $after);
    }

    /** @return void */
    public function test_remote_upload_preserves_contents_filename_and_alt_and_removes_temporary_file(): void
    {
        $contents  = file_get_contents(FOLDSNAP_PATH . '/tests/fixtures/foldsnap-media.png');
        $temporary = '';
        $url       = 'https://8.8.8.8/photo.png';
        $transport = function ($response, array $args, string $requestedUrl) use ($contents, &$temporary, $url) {
            $this->assertSame($url, $requestedUrl);
            $this->assertTrue($args['stream']);
            $this->assertSame(wp_max_upload_size() + 1, $args['limit_response_size']);
            $temporary     = $args['filename'];
            $this->files[] = $temporary;
            file_put_contents($temporary, $contents);
            return ['response' => ['code' => 200]];
        };
        add_filter('pre_http_request', $transport, 10, 3);
        try {
            $media = $this->registry->execute('media', 'upload', [
                'source_url' => $url,
                'filename'   => 'remote-photo.png',
                'alt'        => 'C:\\Photos',
            ]);
            $this->assertIsArray($media, is_wp_error($media) ? $media->get_error_message() : '');
            $this->attachments[] = $media['id'];
            $this->assertSame('remote-photo.png', $media['filename']);
            $this->assertSame($contents, file_get_contents(get_attached_file($media['id'])));
            $this->assertSame('C:\\Photos', $media['alt']);
            $this->assertNotSame('', $temporary);
            $this->assertFileDoesNotExist($temporary);
        } finally {
            remove_filter('pre_http_request', $transport, 10);
        }
    }

    /** @return void */
    public function test_remote_upload_failures_remove_partial_files_without_creating_attachments(): void
    {
        $before = get_posts(['post_type' => 'attachment', 'post_status' => 'inherit', 'numberposts' => -1, 'fields' => 'ids']);
        $limit  = static fn(): int => 128;
        add_filter('upload_size_limit', $limit);
        try {
            foreach (['oversized', 'http_error', 'transport_error'] as $failure) {
                $temporary = '';
                $transport = function ($response, array $args) use ($failure, &$temporary) {
                    $this->assertTrue($args['stream']);
                    $this->assertSame(129, $args['limit_response_size']);
                    $temporary     = $args['filename'];
                    $this->files[] = $temporary;
                    file_put_contents($temporary, 'oversized' === $failure ? str_repeat('x', 129) : 'partial download');
                    return 'transport_error' === $failure
                        ? new WP_Error('http_request_failed', 'Interrupted download')
                        : ['response' => ['code' => 'http_error' === $failure ? 503 : 200]];
                };
                add_filter('pre_http_request', $transport, 10, 2);
                try {
                    $result = $this->registry->execute('media', 'upload', ['source_url' => 'https://8.8.8.8/photo.png']);
                    $this->assertWPError($result);
                    $this->assertSame('foldsnap_invalid_argument', $result->get_error_code());
                    $this->assertSame(
                        'oversized' === $failure ? 'The file is empty or exceeds the upload limit.' : 'The upload URL could not be downloaded.',
                        $result->get_error_message()
                    );
                    $this->assertNotSame('', $temporary);
                    $this->assertFileDoesNotExist($temporary);
                    $this->assertSame($before, get_posts([
                        'post_type'   => 'attachment',
                        'post_status' => 'inherit',
                        'numberposts' => -1,
                        'fields'      => 'ids',
                    ]));
                } finally {
                    remove_filter('pre_http_request', $transport, 10);
                }
            }
        } finally {
            remove_filter('upload_size_limit', $limit);
        }
    }

    /** @return void */
    public function test_download_route_rechecks_owner_capabilities_after_token_creation(): void
    {
        $media    = $this->upload(0);
        $path     = get_attached_file($media['id']);
        $hash     = hash_file('sha256', $path);
        $download = $this->registry->execute('media', 'download', ['media_id' => $media['id']]);
        $this->assertIsArray($download);
        $token          = basename($download['download_url']);
        $this->tokens[] = $token;
        $request        = new WP_REST_Request('GET', '/foldsnap/v1/downloads/' . $token);
        $this->assertSame(200, rest_do_request($request)->get_status());
        $owner = wp_get_current_user();
        foreach (['upload_files', 'read'] as $capability) {
            $owner->add_cap($capability, false);
            try {
                $this->assertSame($owner->ID, get_current_user_id());
                if ('read' === $capability) {
                    $this->assertTrue(current_user_can('upload_files'));
                    $this->assertFalse(current_user_can('read_post', $media['id']));
                }
                $response = rest_do_request($request);
                $this->assertSame(403, $response->get_status());
                $this->assertSame('foldsnap_download_forbidden', $response->get_data()['code']);
                $this->assertFileExists($path);
                $this->assertSame($hash, hash_file('sha256', $path));
            } finally {
                $owner->remove_cap($capability);
            }
            $this->assertSame(200, rest_do_request($request)->get_status());
        }
    }

    /** @return void */
    public function test_media_listing_reuses_paths_only_within_each_read(): void
    {
        $folder = $this->runCommand('folder', 'create', ['name' => 'Shared path']);
        $this->upload($folder['id']);
        $this->upload($folder['id']);
        $this->upload($folder['id']);
        $queries = 0;
        $count   = static function (string $sql) use (&$queries): string {
            if (str_contains($sql, 'COUNT(*) AS child_count')) {
                ++$queries;
            }
            return $sql;
        };
        add_filter('query', $count);
        try {
            $single        = $this->runCommand('media', 'list', ['folder_id' => $folder['id'], 'per_page' => 1]);
            $singleQueries = $queries;
            $queries       = 0;
            $page          = $this->runCommand('media', 'list', ['folder_id' => $folder['id'], 'per_page' => 3]);
            $this->assertCount(3, $page['items']);
            $this->assertGreaterThan(0, $singleQueries);
            $this->assertSame($singleQueries, $queries);
            foreach ($page['items'] as $item) {
                $this->assertSame($single['items'][0]['path'], $item['path']);
                $this->assertSame([0, $folder['id']], array_column($item['path'], 'id'));
            }
        } finally {
            remove_filter('query', $count);
        }
        $this->runCommand('folder', 'update', ['folder_id' => $folder['id'], 'name' => 'Renamed']);
        $fresh = $this->runCommand('media', 'list', ['folder_id' => $folder['id']]);
        $this->assertSame('Renamed', $fresh['items'][0]['path'][1]['name']);
        $this->assertSame('Renamed', $this->runCommand('media', 'info', ['media_id' => $fresh['items'][0]['id']])['path'][1]['name']);
    }

    /** @return void */
    public function test_folder_search_reads_root_aggregates_once_for_all_results(): void
    {
        $first       = $this->runCommand('folder', 'create', ['name' => 'Search batch one']);
        $second      = $this->runCommand('folder', 'create', ['name' => 'Search batch two']);
        $rootQueries = 0;
        $count       = static function (string $sql) use (&$rootQueries): string {
            if (str_contains($sql, 'parent IN (0)')) {
                ++$rootQueries;
            }
            return $sql;
        };
        add_filter('query', $count);
        try {
            $result = $this->runCommand('folder', 'search', ['search' => 'Search batch']);
            $this->assertSame(2, $rootQueries);
            $this->assertSame([$first['id'], $second['id']], array_column(array_column($result['items'], 'folder'), 'id'));
            foreach ($result['items'] as $item) {
                $this->assertSame([0, $item['folder']['id']], array_column($item['path'], 'id'));
            }
        } finally {
            remove_filter('query', $count);
        }
    }

    /** @return void */
    public function test_upload_schema_requires_exactly_one_source_and_a_filename_for_base64(): void
    {
        $schema = wp_get_ability('foldsnap/media-upload')->get_input_schema();
        $this->assertArrayNotHasKey('default', $schema);
        foreach (
            [
                [],
                ['filename' => 'photo.png'],
                ['content_base64' => 'YWJj'],
                [
                    'source_url'     => 'https://example.com/photo.png',
                    'content_base64' => 'YWJj',
                ],
                [
                    'source_url'     => 'https://example.com/photo.png',
                    'content_base64' => 'YWJj',
                    'filename'       => 'photo.png',
                ],
                [
                    'content_base64' => 'YWJj',
                    'filename'       => '',
                ],
            ] as $input
        ) {
            $this->assertWPError(rest_validate_value_from_schema($input, $schema, 'input'));
        }
        foreach (
            [
                ['source_url' => 'https://example.com/photo.png'],
                [
                    'source_url' => 'https://example.com/photo.png',
                    'filename'   => 'renamed.png',
                    'folder_id'  => 0,
                ],
                [
                    'content_base64' => 'YWJj',
                    'filename'       => 'photo.png',
                    'title'          => 'Photo',
                ],
            ] as $input
        ) {
            $this->assertTrue(rest_validate_value_from_schema($input, $schema, 'input'));
        }
    }

    /** @return void */
    public function test_media_rest_errors_distinguish_absence_from_insufficient_permissions(): void
    {
        $admin   = get_current_user_id();
        $media   = $this->upload(0);
        $request = new WP_REST_Request('GET', '/wp-abilities/v1/abilities/foldsnap/media-info/run');
        $request->set_param('input', ['media_id' => $media['id']]);
        $this->assertSame(200, rest_do_request($request)->get_status());
        $restricted = self::factory()->user->create_and_get(['role' => 'subscriber']);
        $restricted->add_cap('upload_files');
        $restricted->add_cap('read', false);
        wp_set_current_user($restricted->ID);
        $this->assertTrue(current_user_can('upload_files'));
        $denied = rest_do_request($request);
        $this->assertSame(403, $denied->get_status());
        $this->assertSame('foldsnap_permission_denied', $denied->get_data()['code']);
        wp_set_current_user($admin);
        wp_delete_attachment($media['id'], true);
        $response = rest_do_request($request);
        $this->assertSame(404, $response->get_status());
        $this->assertSame('foldsnap_media_not_found', $response->get_data()['code']);
        wp_set_current_user(self::factory()->user->create(['role' => 'subscriber']));
        $this->assertSame(403, rest_do_request($request)->get_status());
    }

    /** @return void */
    public function test_discovery_explains_permissions_sensitive_actions_and_folder_scope(): void
    {
        $request  = new WP_REST_Request('GET', '/wp-abilities/v1/abilities/foldsnap/media-delete');
        $response = rest_do_request($request);
        $this->assertSame(200, $response->get_status());
        $data = $response->get_data();
        $this->assertSame('upload_files', $data['meta']['foldsnap']['required_capability']);
        $this->assertTrue($data['meta']['foldsnap']['requires_sensitive_actions']);
        $this->assertIsBool($data['meta']['foldsnap']['sensitive_actions_enabled']);
        $this->assertStringContainsString('delete_post', $data['description']);
        $this->assertStringContainsString('Media > FoldSnap', $data['description']);
        $this->assertSame('manage_options', wp_get_ability('foldsnap/settings-update')->get_meta()['foldsnap']['required_capability']);
        $schema = wp_get_ability('foldsnap/media-list')->get_input_schema();
        $this->assertStringContainsString('Omit', $schema['properties']['folder_id']['description']);
        $this->assertStringContainsString('Zero', $schema['properties']['folder_id']['description']);
        $this->assertStringContainsString('folder_id=0', $schema['properties']['include_subfolders']['description']);
    }

    /** @return void */
    public function test_cli_upload_keeps_source_and_uses_wordpress_argument_conversion(): void
    {
        $source = FOLDSNAP_PATH . '/tests/fixtures/foldsnap-media.png';
        $hash   = hash_file('sha256', $source);
        wp_set_current_user(0);
        $media = $this->cli->execute('media', 'upload', [$source], ['title' => 'CLI upload']);
        $this->assertIsArray($media);
        $this->attachments[] = $media['id'];
        $this->assertSame('CLI upload', $media['title']);
        $this->assertSame($hash, hash_file('sha256', $source));
        $page = $this->cli->execute('folder', 'list', [], ['page' => '1.9']);
        $this->assertIsArray($page);
        $this->assertSame(1, $page['page']);
        $this->assertWPError($this->cli->execute('folder', 'info', ['-1'], []));
        $this->assertWPError($this->cli->execute('media', 'move', [(string) $media['id'] . ',oops', '0'], []));
        $this->assertWPError($this->cli->execute('folder', 'list', [], ['per_page' => '201']));
    }

    /** @return void */
    public function test_settings_and_recalculation_report_real_site_state_and_reject_unsafe_flag_writes(): void
    {
        $info = $this->runCommand('plugin', 'info');
        $this->assertSame(FOLDSNAP_VERSION, $info['version']);
        $this->assertSame(get_bloginfo('version'), $info['wordpress_version']);
        $this->assertIsInt($info['media_count']);
        $this->assertIsInt($info['folder_count']);
        $blocked = $this->registry->execute('settings', 'update', ['frequency' => 'daily']);
        $this->assertWPError($blocked);
        $this->assertSame('foldsnap_unsafe_disabled', $blocked->get_error_code());
        $this->assertWPError($this->registry->execute('settings', 'update', ['abilities_mode' => 'unsafe'], true));
        wp_set_current_user(0);
        $updated = $this->cli->execute('settings', 'update', [], ['frequency' => 'daily', 'time' => '14:30']);
        $this->assertIsArray($updated);
        $this->assertSame('daily', get_option(RecalculationScheduleService::OPTION)['frequency']);
        $this->assertGreaterThan(0, $updated['next_run']);
        $this->assertWPError($this->cli->execute('settings', 'update', [], ['time' => '25:00']));
        $status = $this->cli->execute('maintenance', 'status', [], []);
        $this->assertIsArray($status);
        $result = $this->cli->execute('maintenance', 'recalculate', [], ['reset' => true, 'wait' => true, 'limit' => '1']);
        $this->assertIsArray($result);
        $this->assertTrue($result['done']);
        $this->assertSame('1', get_option(CountersRecalculator::OPT_STORAGE_INITIALIZED));
        $this->assertSame('idle', $this->cli->execute('maintenance', 'status', [], [])['phase']);
    }

    /** @return void */
    public function test_a_group_can_expose_multiple_methods_without_models_or_operation_objects(): void
    {
        $group  = new class extends AbstractApiGroup {
            /** @return string */
            public function getName(): string
            {
                return 'example';
            }
            /** @return array<string,mixed> */
            public function getCommands(): array
            {
                return [
                    'ping' => [
                        'method'      => 'ping',
                        'description' => 'Ping',
                        'input'       => ApiSchemas::object(),
                        'output'      => ApiSchemas::object(['ok' => ['type' => 'boolean']], ['ok']),
                        'readonly'    => true,
                    ],
                ];
            }
            /**
             * @param array<string,mixed> $input Input.
             *
             * @return array<string,mixed>
             */
            public function ping(array $input): array
            {
                return ['ok' => true];
            }
        };
        $filter = static fn(array $groups): array => array_merge($groups, [$group]);
        add_filter('foldsnap_api_groups', $filter);
        try {
            $registry = Integrations::createRegistry();
            $this->assertSame(['ok' => true], $registry->execute('example', 'ping', []));
            $this->assertSame(['ok' => true], (new CliRegistrar($registry))->execute('example', 'ping', [], []));
            $duplicate = new ApiRegistry([$group]);
            $this->expectException(LogicException::class);
            $duplicate->all();
        } finally {
            remove_filter('foldsnap_api_groups', $filter);
        }
    }

    /**
     * @param string              $group   Group name.
     * @param string              $command Command name.
     * @param array<string,mixed> $input   Input data.
     *
     * @return array<string,mixed>
     */
    private function runCommand(string $group, string $command, array $input = []): array
    {
        $result = $this->registry->execute($group, $command, $input, true);
        $this->assertIsArray($result, is_wp_error($result) ? $result->get_error_message() : '');
        return $result;
    }

    /**
     * @param int $folder Folder ID.
     *
     * @return array<string,mixed>
     */
    private function upload(int $folder): array
    {
        $result = $this->registry->execute('media', 'upload', [
            'folder_id'      => $folder,
            'filename'       => 'integration.png',
            'content_base64' => base64_encode(file_get_contents(FOLDSNAP_PATH . '/tests/fixtures/foldsnap-media.png')),
        ]);
        $this->assertIsArray($result, is_wp_error($result) ? $result->get_error_message() : '');
        $this->attachments[] = $result['id'];
        do_action('foldsnap_flush_attachment_counters');
        return $result;
    }
}
