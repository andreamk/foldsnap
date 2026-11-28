<?php

/**
 * Tests for the Media Library's ZIP import endpoint.
 *
 * @package FoldSnap\Tests\Feature\Controllers
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Feature\Controllers;

use FoldSnap\Tests\TestsUtils\RestTestHelper;
use WP_REST_Request;
use WP_UnitTestCase;
use ZipArchive;

class RestMediaZipImportControllerTests extends WP_UnitTestCase
{
    /**
     * Register fresh REST routes.
     *
     * @return void
     */
    public function setUp(): void
    {
        parent::setUp();
        RestTestHelper::resetServer();
    }

    /**
     * Reject users without the media upload capability.
     *
     * @return void
     */
    public function test_subscriber_cannot_import_an_archive(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'subscriber']));
        $response = rest_do_request(new WP_REST_Request('POST', '/foldsnap/v1/media/import-zip'));
        $this->assertSame(403, $response->get_status());
    }

    /**
     * A user with upload access must still send an archive.
     *
     * @return void
     */
    public function test_author_requires_a_multipart_upload(): void
    {
        if (!class_exists(ZipArchive::class)) {
            $this->markTestSkipped('The PHP ZIP extension is required.');
        }
        wp_set_current_user(self::factory()->user->create(['role' => 'author']));
        $response = rest_do_request(new WP_REST_Request('POST', '/foldsnap/v1/media/import-zip'));
        $this->assertSame(400, $response->get_status());
        $this->assertSame('invalid_argument', $response->get_data()['code']);
    }
}
