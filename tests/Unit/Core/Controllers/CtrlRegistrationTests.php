<?php

/**
 * Tests for selecting controllers only when their request surface is used.
 *
 * @package FoldSnap\Tests\Unit\Core\Controllers
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Unit\Core\Controllers;

use FoldSnap\Controllers\EntryPoints\AttachmentEditController;
use FoldSnap\Controllers\Pages\MainPageController;
use FoldSnap\Controllers\EntryPoints\MediaLibraryController;
use FoldSnap\Core\Controllers\Ctrl;
use FoldSnap\Tests\TestsUtils\ReflectionTestHelper;
use WP_UnitTestCase;

class CtrlRegistrationTests extends WP_UnitTestCase
{
    /**
     * Reset the controller state left by registration tests.
     *
     * @return void
     */
    public function tearDown(): void
    {
        unset($_GET['query']);
        parent::tearDown();
    }

    /**
     * Lazy registration must affect the first native AJAX query.
     *
     * @return void
     */
    public function test_first_attachment_query(): void
    {
        ReflectionTestHelper::resetControllerRegistration(MediaLibraryController::class);
        $controller = MediaLibraryController::getInstance();
        $this->assertFalse(has_filter('ajax_query_attachments_args', [$controller, 'filterAttachmentsByFolder']));

        $_GET['query'] = ['foldsnap_folder_id' => '0'];
        $query         = apply_filters('ajax_query_attachments_args', ['post_type' => 'attachment']);

        $this->assertSame('NOT EXISTS', $query['tax_query'][0]['operator']);
        $this->assertSame(10, has_filter('ajax_query_attachments_args', [$controller, 'filterAttachmentsByFolder']));
    }

    /**
     * Reading the menu registry leaves screen controllers unregistered.
     *
     * @return void
     */
    public function test_lazy_menu_registration(): void
    {
        ReflectionTestHelper::resetControllerRegistration(MainPageController::class);
        $controller = MainPageController::getInstance();
        remove_action('foldsnap_render_page_content_foldsnap', [$controller, 'renderContent']);

        $this->assertContains($controller, Ctrl::getMenuPages());
        $this->assertFalse(has_action('foldsnap_render_page_content_foldsnap', [$controller, 'renderContent']));
    }

    /**
     * The media controller loads only on supported screens.
     *
     * @return void
     */
    public function test_media_screen_selection(): void
    {
        ReflectionTestHelper::resetControllerRegistration(MediaLibraryController::class);
        $controller = MediaLibraryController::getInstance();

        set_current_screen('dashboard');
        $this->assertFalse(has_filter('ajax_query_attachments_args', [$controller, 'filterAttachmentsByFolder']));

        set_current_screen('upload');
        $this->assertSame(10, has_filter('ajax_query_attachments_args', [$controller, 'filterAttachmentsByFolder']));
    }

    /**
     * The first attachment-fields request includes storage details.
     *
     * @return void
     */
    public function test_first_attachment_fields(): void
    {
        ReflectionTestHelper::resetControllerRegistration(AttachmentEditController::class);
        $attachmentId = self::factory()->attachment->create();
        $post         = get_post($attachmentId);
        apply_filters('attachment_fields_to_edit', [], $post);
        $response = apply_filters('wp_prepare_attachment_for_js', [], $post);

        $this->assertStringContainsString('Total size', $response['compat']['meta']);
        $this->assertSame(
            10,
            has_filter('wp_prepare_attachment_for_js', [AttachmentEditController::getInstance(), 'addStorageDetails'])
        );
    }
}
