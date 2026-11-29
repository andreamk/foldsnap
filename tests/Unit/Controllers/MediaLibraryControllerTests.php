<?php

/**
 * Tests for MediaLibraryController
 *
 * @package FoldSnap\Tests\Unit\Controllers
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Unit\Controllers;

use FoldSnap\Controllers\EntryPoints\MediaLibraryController;
use FoldSnap\Services\TaxonomyService;
use FoldSnap\Services\UserPreferencesService;
use WP_UnitTestCase;
use WP_Scripts;
use WP_Styles;

class MediaLibraryControllerTests extends WP_UnitTestCase
{
    private MediaLibraryController $controller;
    private WP_Scripts $previousScripts;
    private WP_Styles $previousStyles;
    private int $previousMediaActions;

    /**
     * Set up test environment
     *
     * @return void
     */
    public function setUp(): void
    {
        parent::setUp();

        global $wp_scripts, $wp_styles, $wp_actions;
        $this->previousScripts      = wp_scripts();
        $this->previousStyles       = wp_styles();
        $this->previousMediaActions = did_action('wp_enqueue_media');
        $wp_scripts                 = new WP_Scripts();
        $wp_styles                  = new WP_Styles();
        unset($wp_actions['wp_enqueue_media']);

        $userId = self::factory()->user->create(['role' => 'administrator']);
        wp_set_current_user($userId);

        TaxonomyService::register();
        $this->controller = MediaLibraryController::getInstance();
    }

    /**
     * Clean up superglobals after each test
     *
     * @return void
     */
    public function tearDown(): void
    {
        unset($_GET['mode'], $_GET['foldsnap_folder_id'], $_GET['foldsnap_all_media']);
        unset($_REQUEST['query'], $_GET['query']);
        global $wp_scripts, $wp_styles, $wp_actions;
        $wp_scripts                     = $this->previousScripts;
        $wp_styles                      = $this->previousStyles;
        $wp_actions['wp_enqueue_media'] = $this->previousMediaActions;
        parent::tearDown();
    }

    /**
     * Test getInstance returns singleton
     *
     * @return void
     */
    public function test_getInstance_returns_singleton(): void
    {
        $this->assertSame(
            MediaLibraryController::getInstance(),
            MediaLibraryController::getInstance()
        );
    }

    /**
     * Test assets are not enqueued on non-upload screens
     *
     * @return void
     */
    public function test_unrelated_screen_assets(): void
    {
        set_current_screen('dashboard');

        $this->controller->enqueueAssets();

        $this->assertFalse(wp_script_is('foldsnap-admin', 'enqueued'));
        $this->assertFalse(wp_style_is('foldsnap-admin', 'enqueued'));
    }

    /**
     * General Settings requests native media for the site icon.
     *
     * @return void
     */
    public function test_settings_media_assets(): void
    {
        set_current_screen('options-general');
        wp_enqueue_media();

        $this->assertTrue(wp_script_is('foldsnap-admin', 'enqueued'));
        $this->assertTrue(wp_style_is('foldsnap-admin', 'enqueued'));
        $scripts = wp_scripts()->get_data('foldsnap-admin', 'before');
        $this->assertIsArray($scripts);
        $this->assertStringContainsString('"modalEnabled":true', implode("\n", $scripts));
        $this->assertStringContainsString('"isMediaLibrary":false', implode("\n", $scripts));
    }

    /**
     * All core hosts share the media-enqueue contract, not a screen allowlist.
     *
     * @dataProvider nativeMediaScreens
     *
     * @param string $screenId Native media host.
     *
     * @return void
     */
    public function test_native_media_assets(string $screenId): void
    {
        set_current_screen($screenId);
        wp_enqueue_media();
        $this->controller->enqueueAssets();

        $this->assertTrue(wp_script_is('foldsnap-admin', 'enqueued'));
        $this->assertTrue(wp_script_is('foldsnap-dragdrop', 'enqueued'));
        $scripts = wp_scripts()->get_data('foldsnap-admin', 'before');
        $this->assertIsArray($scripts);
        $bootData = implode("\n", $scripts);
        $this->assertSame(1, substr_count($bootData, 'var foldsnap_data ='), $bootData);
        $this->assertStringContainsString('"modalEnabled":true', $bootData);
        $this->assertStringContainsString('"isUploadPage":false', $bootData);
    }

    /**
     * List admin screens that use the native WordPress media modal.
     *
     * @return array<string,array{string}>
     */
    public static function nativeMediaScreens(): array
    {
        return [
            'site editor'       => ['site-editor'],
            'widgets'           => ['widgets'],
            'customizer'        => ['customize'],
            'custom background' => ['appearance_page_custom-background'],
            'custom header'     => ['appearance_page_custom-header'],
            'settings host'     => ['settings_page_media-host'],
        ];
    }

    /**
     * Native media screens load folder assets only for users with upload access.
     *
     * @return void
     */
    public function test_media_asset_permissions(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'subscriber']));
        set_current_screen('options-general');
        wp_enqueue_media();
        $this->controller->enqueueAssets();

        $this->assertFalse(wp_script_is('foldsnap-admin', 'enqueued'));
        $this->assertFalse(wp_style_is('foldsnap-admin', 'enqueued'));
    }

    /**
     * Test enqueueAssets enqueues script and injects the data blob on upload screen
     *
     * @return void
     */
    public function test_upload_scripts(): void
    {
        set_current_screen('upload');

        $this->controller->enqueueAssets();

        $this->assertTrue(wp_script_is('foldsnap-admin', 'enqueued'));

        /** @var \WP_Scripts $wp_scripts */
        global $wp_scripts;
        $beforeScripts = $wp_scripts->get_data('foldsnap-admin', 'before');

        $this->assertIsArray($beforeScripts);
        $joined = implode("\n", $beforeScripts);
        $this->assertStringContainsString('foldsnap_data', $joined);
        $this->assertStringContainsString('restUrl', $joined);
        $this->assertStringContainsString('mediaLibraryUrl', $joined);
        $this->assertStringContainsString('preferences', $joined);
        $this->assertStringContainsString('sidebarWidthMin', $joined);
        $this->assertStringContainsString('sidebarWidthMax', $joined);
        $this->assertStringContainsString('uploadFolderNonce', $joined);
        $this->assertStringContainsString('folderDownloadUrl', $joined);
        $this->assertStringContainsString('folderDownloadNonce', $joined);
        $this->assertStringContainsString('isMediaLibrary', $joined);
    }

    /**
     * Test assets are available on post edit screens for the wp.media modal.
     *
     * @return void
     */
    public function test_editor_scripts(): void
    {
        set_current_screen('post');

        $this->controller->enqueueAssets();

        $this->assertTrue(wp_script_is('foldsnap-admin', 'enqueued'));

        $this->assertTrue(wp_script_is('media-views', 'enqueued'));
        $this->assertTrue(wp_script_is('foldsnap-dragdrop', 'enqueued'));
        $this->assertTrue(wp_style_is('foldsnap-admin', 'enqueued'));
    }

    /**
     * Test enqueueAssets enqueues drag-drop bridge script on upload screen
     *
     * @return void
     */
    public function test_upload_dragdrop(): void
    {
        set_current_screen('upload');

        $this->controller->enqueueAssets();

        $this->assertTrue(wp_script_is('foldsnap-admin', 'enqueued'));

        $this->assertTrue(wp_script_is('foldsnap-dragdrop', 'enqueued'));
    }

    /**
     * Test enqueueAssets enqueues styles on upload screen
     *
     * @return void
     */
    public function test_upload_styles(): void
    {
        set_current_screen('upload');

        $this->controller->enqueueAssets();

        $this->assertTrue(wp_script_is('foldsnap-admin', 'enqueued'));

        $this->assertTrue(wp_style_is('wp-components', 'enqueued'));
        $this->assertTrue(wp_style_is('foldsnap-admin', 'enqueued'));
    }

    // ── getMediaMode ──────────────────────────────────────────────────

    /**
     * Test getMediaMode returns 'grid' by default
     *
     * @return void
     */
    public function test_default_media_mode(): void
    {
        $this->assertSame('grid', MediaLibraryController::getMediaMode());
    }

    /**
     * Test getMediaMode returns URL mode parameter when set to 'list'
     *
     * @return void
     */
    public function test_list_mode_override(): void
    {
        $_GET['mode'] = 'list';
        $this->assertSame('list', MediaLibraryController::getMediaMode());
    }

    /**
     * Test getMediaMode returns URL mode parameter when set to 'grid'
     *
     * @return void
     */
    public function test_grid_mode_override(): void
    {
        $_GET['mode'] = 'grid';
        $this->assertSame('grid', MediaLibraryController::getMediaMode());
    }

    /**
     * Test getMediaMode ignores invalid URL mode values
     *
     * @return void
     */
    public function test_invalid_media_mode(): void
    {
        $_GET['mode'] = 'invalid';
        $this->assertSame('grid', MediaLibraryController::getMediaMode());
    }

    /**
     * Test getMediaMode falls back to user option when no URL parameter
     *
     * @return void
     */
    public function test_saved_media_mode(): void
    {
        update_user_option(get_current_user_id(), 'media_library_mode', 'list');
        $this->assertSame('list', MediaLibraryController::getMediaMode());
    }

    /**
     * Test getMediaMode URL parameter takes priority over user option
     *
     * @return void
     */
    public function test_media_mode_precedence(): void
    {
        update_user_option(get_current_user_id(), 'media_library_mode', 'list');
        $_GET['mode'] = 'grid';
        $this->assertSame('grid', MediaLibraryController::getMediaMode());
    }

    // ── filterAttachmentsByFolder ─────────────────────────────────────

    /**
     * Test filterAttachmentsByFolder does not modify query when no folder is set
     *
     * @return void
     */
    public function test_unfiltered_grid(): void
    {
        $query  = ['post_type' => 'attachment'];
        $result = $this->controller->filterAttachmentsByFolder($query);

        $this->assertArrayNotHasKey('tax_query', $result);
    }

    /**
     * Test filterAttachmentsByFolder adds tax_query for root folder (id=0)
     *
     * @return void
     */
    public function test_grid_root_filter(): void
    {
        // SanitizeInput::INPUT_REQUEST reads from array_merge($_GET, $_POST)
        $_GET['query'] = ['foldsnap_folder_id' => '0'];

        $query  = ['post_type' => 'attachment'];
        $result = $this->controller->filterAttachmentsByFolder($query);

        $this->assertArrayHasKey('tax_query', $result);
        $this->assertSame('NOT EXISTS', $result['tax_query'][0]['operator']);
    }

    /**
     * Test filterAttachmentsByFolder adds tax_query for specific folder
     *
     * @return void
     */
    public function test_grid_folder_filter(): void
    {
        $_GET['query'] = ['foldsnap_folder_id' => '5'];

        $query  = ['post_type' => 'attachment'];
        $result = $this->controller->filterAttachmentsByFolder($query);

        $this->assertArrayHasKey('tax_query', $result);
        $this->assertSame('term_id', $result['tax_query'][0]['field']);
        $this->assertSame(5, $result['tax_query'][0]['terms']);
    }

    // ── filterListModeByFolder ────────────────────────────────────────

    /**
     * Test filterListModeByFolder does nothing in grid mode
     *
     * @return void
     */
    public function test_list_filter_in_grid(): void
    {
        $_GET['mode']               = 'grid';
        $_GET['foldsnap_folder_id'] = '3';

        set_current_screen('upload');

        $query = new \WP_Query();
        $query->set('post_type', 'attachment');

        $this->controller->filterListModeByFolder($query);

        $this->assertEmpty($query->get('tax_query'));
    }

    /**
     * Test filterListModeByFolder does nothing for non-attachment queries
     *
     * @return void
     */
    public function test_non_attachment_list(): void
    {
        $_GET['mode']               = 'list';
        $_GET['foldsnap_folder_id'] = '3';

        set_current_screen('upload');

        $query = new \WP_Query();
        $query->set('post_type', 'post');

        $this->controller->filterListModeByFolder($query);

        $this->assertEmpty($query->get('tax_query'));
    }

    /**
     * Test filterListModeByFolder sets tax_query for specific folder in list mode
     *
     * @return void
     */
    public function test_folder_list_filter(): void
    {
        $_GET['mode']               = 'list';
        $_GET['foldsnap_folder_id'] = '5';

        set_current_screen('upload');

        global $wp_the_query;
        $savedQuery   = $wp_the_query;
        $wp_the_query = new \WP_Query();
        $wp_the_query->set('post_type', 'attachment');

        $this->controller->filterListModeByFolder($wp_the_query);

        /** @var array<int, array<string, mixed>> $taxQuery */
        $taxQuery = $wp_the_query->get('tax_query');
        $this->assertIsArray($taxQuery);
        $this->assertSame('term_id', $taxQuery[0]['field']);
        $this->assertSame(5, $taxQuery[0]['terms']);
        $this->assertFalse($taxQuery[0]['include_children']);

        $wp_the_query = $savedQuery;
    }

    /**
     * Test filterListModeByFolder sets tax_query for root (unassigned) in list mode
     *
     * @return void
     */
    public function test_root_list_filter(): void
    {
        $_GET['mode']               = 'list';
        $_GET['foldsnap_folder_id'] = '0';

        set_current_screen('upload');

        global $wp_the_query;
        $savedQuery   = $wp_the_query;
        $wp_the_query = new \WP_Query();
        $wp_the_query->set('post_type', 'attachment');

        $this->controller->filterListModeByFolder($wp_the_query);

        /** @var array<int, array<string, mixed>> $taxQuery */
        $taxQuery = $wp_the_query->get('tax_query');
        $this->assertIsArray($taxQuery);
        $this->assertSame('NOT EXISTS', $taxQuery[0]['operator']);

        $wp_the_query = $savedQuery;
    }
    /**
     * A direct list visit must agree with the persisted sidebar selection.
     *
     * @return void
     */
    public function test_saved_list_selection(): void
    {
        $folderId    = self::factory()->term->create(['taxonomy' => TaxonomyService::TAXONOMY_NAME]);
        $preferences = new UserPreferencesService();
        $preferences->set(get_current_user_id(), 'selectedFolderId', $folderId);
        $_GET['mode'] = 'list';
        set_current_screen('upload');
        global $wp_the_query;
        $savedQuery = $wp_the_query;
        try {
            $wp_the_query = new \WP_Query();
            $wp_the_query->set('post_type', 'attachment');
            $this->controller->filterListModeByFolder($wp_the_query);
            $this->assertSame(TaxonomyService::buildFolderTaxQuery($folderId), $wp_the_query->get('tax_query'));

            $wp_the_query->set('tax_query', []);
            $_GET['foldsnap_all_media'] = 'true';
            $this->controller->filterListModeByFolder($wp_the_query);
            $this->assertEmpty($wp_the_query->get('tax_query'));

            unset($_GET['foldsnap_all_media']);
            $preferences->set(get_current_user_id(), 'allMedia', true);
            $this->controller->filterListModeByFolder($wp_the_query);
            $this->assertEmpty($wp_the_query->get('tax_query'));

            $_GET['foldsnap_folder_id'] = (string) $folderId;
            $this->controller->filterListModeByFolder($wp_the_query);
            $this->assertSame(TaxonomyService::buildFolderTaxQuery($folderId), $wp_the_query->get('tax_query'));

            unset($_GET['foldsnap_folder_id']);
            $preferences->set(get_current_user_id(), 'allMedia', false);
            wp_delete_term($folderId, TaxonomyService::TAXONOMY_NAME);
            $this->controller->filterListModeByFolder($wp_the_query);
            $this->assertSame(TaxonomyService::buildFolderTaxQuery(0), $wp_the_query->get('tax_query'));
        } finally {
            $wp_the_query = $savedQuery;
        }
    }

    /**
     * The standalone upload page needs folder selection and upload binding.
     *
     * @return void
     */
    public function test_standalone_uploader(): void
    {
        set_current_screen('media');
        $this->controller->enqueueAssets();
        $this->assertTrue(wp_script_is('foldsnap-admin', 'enqueued'));
        $scripts = wp_scripts()->get_data('foldsnap-admin', 'before');
        $this->assertIsArray($scripts);
        $this->assertStringContainsString('"isUploadPage":true', implode("\n", $scripts));
    }
}
