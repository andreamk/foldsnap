<?php

/**
 * Authorization for the physical replacement of an attachment.
 *
 * @package FoldSnap\Tests\Feature\Controllers
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Feature\Controllers;

use FoldSnap\Tests\TestsUtils\RestTestHelper;
use WP_REST_Request;
use WP_UnitTestCase;

class RestMediaReplaceControllerTests extends WP_UnitTestCase
{
    /**
     * An author can only replace their own media and must supply a genuine upload.
     *
     * @return void
     */
    public function test_replace_permissions(): void
    {
        RestTestHelper::resetServer();
        $author = self::factory()->user->create(['role' => 'author']);
        $id     = self::factory()->attachment->create(['post_author' => $author]);
        $route  = '/foldsnap/v1/media/' . $id . '/replace';
        foreach (['subscriber', 'author'] as $role) {
            wp_set_current_user(self::factory()->user->create(['role' => $role]));
            $this->assertSame(403, rest_do_request(new WP_REST_Request('POST', $route))->get_status());
        }
        wp_set_current_user($author);
        $this->assertSame(400, rest_do_request(new WP_REST_Request('POST', $route))->get_status());
    }

    /**
     * A readable server fixture is not a multipart HTTP upload.
     *
     * @return void
     */
    public function test_reject_local_file(): void
    {
        RestTestHelper::resetServer();
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $original = FOLDSNAP_PATH . '/tests/assets/foldsnap-media.png';
        $source   = FOLDSNAP_PATH . '/tests/assets/foldsnap-variants.png';
        $id       = self::factory()->attachment->create_upload_object($original);
        try {
            $request = new WP_REST_Request('POST', '/foldsnap/v1/media/' . $id . '/replace');
            $request->set_file_params([
                'file' => [
                    'name'     => 'new.png',
                    'tmp_name' => $source,
                    'error'    => UPLOAD_ERR_OK,
                    'size'     => filesize($source),
                    'type'     => 'image/png',
                ],
            ]);
            $this->assertSame(400, rest_do_request($request)->get_status());
            $this->assertFileEquals($original, get_attached_file($id));
        } finally {
            wp_delete_attachment($id, true);
            do_action('foldsnap_flush_attachment_counters');
        }
    }
}
