<?php

/**
 * Tests for AttachmentEditController.
 *
 * @package FoldSnap\Tests\Unit\Controllers
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Unit\Controllers;

use FoldSnap\Controllers\EntryPoints\AttachmentEditController;
use FoldSnap\Services\FolderCounterService;
use FoldSnap\Services\FolderRepository;
use FoldSnap\Services\TaxonomyService;
use WP_Post;
use WP_UnitTestCase;

class AttachmentEditControllerTests extends WP_UnitTestCase
{
    private FolderRepository $repository;
    private AttachmentEditController $controller;
    private string $file = '';

    /**
     * Set up test fixtures.
     *
     * @return void
     */
    public function setUp(): void
    {
        parent::setUp();
        TaxonomyService::register();
        $this->repository = new FolderRepository(new FolderCounterService());
        $this->controller = AttachmentEditController::getInstance();
    }

    /**
     * Remove physical fixtures.
     *
     * @return void
     */
    public function tearDown(): void
    {
        if ('' !== $this->file) {
            wp_delete_file($this->file);
        }
        parent::tearDown();
    }

    /**
     * Test assigned attachments render a linked root-to-folder path.
     *
     * @return void
     */
    public function test_renderFolderPath_renders_assigned_breadcrumb(): void
    {
        $parent = $this->repository->create('Photos');
        $child  = $this->repository->create('Trips', $parent->getId());
        $postId = self::factory()->attachment->create();
        wp_set_object_terms($postId, $child->getId(), TaxonomyService::TAXONOMY_NAME);

        $post = get_post($postId);
        $this->assertInstanceOf(WP_Post::class, $post);

        ob_start();
        $this->controller->renderFolderPath($post);
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('Folder:', $html);
        $this->assertStringNotContainsString('dashicons-category', $html);
        $this->assertStringNotContainsString('screen-reader-text', $html);
        $this->assertStringContainsString('Root', $html);
        $this->assertStringContainsString('Photos', $html);
        $this->assertStringContainsString('Trips', $html);
        $this->assertStringContainsString('foldsnap_folder_id=' . $child->getId(), $html);
    }

    /**
     * Test native attachment fields include physical file details.
     *
     * @return void
     */
    public function test_addStorageDetails_renders_manifest_and_complete_metrics(): void
    {

        $postId = self::factory()->attachment->create();
        $path   = wp_tempnam('foldsnap-details.jpg');
        if (! is_string($path)) {
            $this->fail('Unable to create attachment fixture.');
        }
        file_put_contents($path, 'physical-file');
        $this->file = $path;
        update_attached_file($postId, $path);
        $post = get_post($postId);
        $this->assertInstanceOf(WP_Post::class, $post);

        $fields = $this->controller->addStorageDetails([], $post);
        $html   = (string) $fields['compat']['meta'];

        $this->assertStringNotContainsString('Original file', $html);
        $this->assertStringContainsString('Total size', $html);
        $this->assertStringNotContainsString('FoldSnap storage', $html);
        $this->assertStringNotContainsString('foldsnap-move-media', $html);
        $this->assertStringNotContainsString(wp_basename($path), $html);
    }

    /**
     * Test unassigned attachments render Root.
     *
     * @return void
     */
    public function test_renderFolderPath_renders_root_for_unassigned_attachment(): void
    {
        $postId = self::factory()->attachment->create();
        $post   = get_post($postId);
        $this->assertInstanceOf(WP_Post::class, $post);

        ob_start();
        $this->controller->renderFolderPath($post);
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('Folder:', $html);
        $this->assertStringNotContainsString('dashicons-category', $html);
        $this->assertStringNotContainsString('screen-reader-text', $html);
        $this->assertStringContainsString('Root', $html);
        $this->assertStringContainsString('foldsnap_folder_id=0', $html);
    }
}
