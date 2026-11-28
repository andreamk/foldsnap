<?php

/**
 * Tests for folder download request authorization.
 *
 * @package FoldSnap\Tests\Feature\Controllers
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Feature\Controllers;

use FoldSnap\Controllers\EntryPoints\FolderDownloadController;
use RuntimeException;
use TypeError;
use FoldSnap\Services\FolderRepository;
use FoldSnap\Services\FolderCounterService;
use FoldSnap\Services\TaxonomyService;
use WP_UnitTestCase;

class FolderDownloadControllerTests extends WP_UnitTestCase
{
    private FolderDownloadController $controller;

    /**
     * Set up controller and wp_die interception.
     *
     * @return void
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->controller = FolderDownloadController::getInstance();
        add_filter('wp_die_handler', [$this, 'getDieHandler']);
    }

    /**
     * Restore request globals and filters.
     *
     * @return void
     */
    public function tearDown(): void
    {
        $_GET = [];
        remove_filter('wp_die_handler', [$this, 'getDieHandler']);
        parent::tearDown();
    }

    /**
     * Test users without upload permission are rejected before archive work.
     *
     * @return void
     */
    public function test_user_without_upload_capability_cannot_download(): void
    {
        $subscriberId = self::factory()->user->create(['role' => 'subscriber']);
        wp_set_current_user($subscriberId);

        try {
            $this->controller->download();
            $this->fail('Expected folder download to be rejected.');
        } catch (RuntimeException $error) {
            $this->assertSame(403, $error->getCode());
            $this->assertStringContainsString('not allowed', $error->getMessage());
        }
    }

    /**
     * Test an upload-capable user still needs the download nonce.
     *
     * @return void
     */
    public function test_upload_capable_user_cannot_download_with_invalid_nonce(): void
    {
        $administratorId = self::factory()->user->create(['role' => 'administrator']);
        wp_set_current_user($administratorId);
        $_GET = [
            'folder_id' => '42',
            '_wpnonce'  => 'invalid',
        ];

        try {
            $this->controller->download();
            $this->fail('Expected invalid download nonce to be rejected.');
        } catch (RuntimeException $error) {
            $this->assertSame(403, $error->getCode());
            $this->assertStringContainsString('expired', $error->getMessage());
        }
    }

    /**
     * Return a wp_die callback that exposes the response to assertions.
     *
     * @return callable
     */
    public function getDieHandler(): callable
    {
        return static function ($message, $title, $args): void {
            $response = is_array($args) && isset($args['response'])
                ? (int) $args['response']
                : 500;
            throw new RuntimeException(wp_strip_all_tags((string) $message), $response);
        };
    }
    /** @return void */
    public function test_archive_type_error_returns_generic_download_failure(): void
    {
        TaxonomyService::register();
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $folder = (new FolderRepository(new FolderCounterService()))->create('Error boundary');
        $_GET   = [
            'folder_id' => (string) $folder->getId(),
            '_wpnonce'  => wp_create_nonce(FolderDownloadController::NONCE_ACTION),
        ];
        $fail   = static function (): void {
            throw new TypeError('Private archive failure');
        };
        add_filter('get_term', $fail);
        try {
            $this->controller->download();
            $this->fail('Expected a controlled download failure.');
        } catch (RuntimeException $error) {
            $this->assertSame(500, $error->getCode());
            $this->assertSame('An unexpected error occurred.', $error->getMessage());
        } finally {
            remove_filter('get_term', $fail);
        }
    }
}
