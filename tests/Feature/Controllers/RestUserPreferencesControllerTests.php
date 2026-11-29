<?php

/**
 * Tests for RestUserPreferencesController
 *
 * @package FoldSnap\Tests\Feature\Controllers
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Feature\Controllers;

use FoldSnap\Services\UserPreferencesService;
use FoldSnap\Tests\TestsUtils\RestTestHelper;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

class RestUserPreferencesControllerTests extends WP_UnitTestCase
{
    /**
     * Set up test environment
     *
     * @return void
     */
    public function setUp(): void
    {
        parent::setUp();


        $userId = self::factory()->user->create(['role' => 'administrator']);
        wp_set_current_user($userId);

        RestTestHelper::resetServer();
    }

    /**
     * Test unauthorized user gets 401 on GET /preferences
     *
     * @return void
     */
    public function test_anonymous_read(): void
    {
        wp_set_current_user(0);

        $response = $this->dispatchRequest(new WP_REST_Request('GET', '/foldsnap/v1/preferences'));

        $this->assertSame(401, $response->get_status());
    }

    /**
     * Test subscriber (no upload_files capability) gets 403 on PUT
     *
     * @return void
     */
    public function test_subscriber_write(): void
    {
        $subscriberId = self::factory()->user->create(['role' => 'subscriber']);
        wp_set_current_user($subscriberId);

        $request = new WP_REST_Request('PUT', '/foldsnap/v1/preferences/allMedia');
        $request->set_param('value', true);
        $response = $this->dispatchRequest($request);

        $this->assertSame(403, $response->get_status());
    }

    /**
     * Test GET returns declared defaults when the user has nothing stored
     *
     * @return void
     */
    public function test_preference_defaults(): void
    {
        $response = $this->dispatchRequest(new WP_REST_Request('GET', '/foldsnap/v1/preferences'));
        $data     = $response->get_data();

        $this->assertSame(200, $response->get_status());
        $this->assertArrayHasKey('preferences', $data);
        $this->assertSame([0], $data['preferences']['expandedFolders']);
        $this->assertFalse($data['preferences']['allMedia']);
    }

    /**
     * Test GET reads back the values written by a previous PUT
     *
     * @return void
     */
    public function test_saved_values(): void
    {
        $put = new WP_REST_Request('PUT', '/foldsnap/v1/preferences/expandedFolders');
        $put->set_param('value', [4, 5, 6]);
        $this->dispatchRequest($put);

        $response = $this->dispatchRequest(new WP_REST_Request('GET', '/foldsnap/v1/preferences'));
        $data     = $response->get_data();

        $this->assertSame([4, 5, 6], $data['preferences']['expandedFolders']);
    }

    /**
     * Test PUT response carries the type-coerced value back
     *
     * @return void
     */
    public function test_sanitized_response(): void
    {
        $request = new WP_REST_Request('PUT', '/foldsnap/v1/preferences/expandedFolders');
        $request->set_param('value', [1, 'abc', 5, -2]);
        $response = $this->dispatchRequest($request);
        $data     = $response->get_data();

        $this->assertSame(200, $response->get_status());
        $this->assertSame('expandedFolders', $data['key']);
        $this->assertSame([1, 5], $data['value']);
    }

    /**
     * Test PUT then GET sees the persisted value
     *
     * @return void
     */
    public function test_preference_roundtrip(): void
    {
        $put = new WP_REST_Request('PUT', '/foldsnap/v1/preferences/allMedia');
        $put->set_param('value', true);
        $this->dispatchRequest($put);

        $response = $this->dispatchRequest(new WP_REST_Request('GET', '/foldsnap/v1/preferences'));
        $data     = $response->get_data();

        $this->assertTrue($data['preferences']['allMedia']);
    }

    /**
     * Test PUT on an unknown key returns 400 with the dedicated error code
     *
     * @return void
     */
    public function test_unknown_key(): void
    {
        $request = new WP_REST_Request('PUT', '/foldsnap/v1/preferences/unknownKey');
        $request->set_param('value', 'whatever');
        $response = $this->dispatchRequest($request);

        $this->assertSame(400, $response->get_status());
        $data = $response->get_data();
        $this->assertSame('foldsnap_unknown_preference', $data['code']);
    }

    /**
     * An unrecognized boolean is sanitized to false.
     *
     * @return void
     */
    public function test_unrecognized_boolean(): void
    {
        $request = new WP_REST_Request('PUT', '/foldsnap/v1/preferences/allMedia');
        $request->set_param('value', 'definitelyNotABool');
        $response = $this->dispatchRequest($request);

        $this->assertSame(200, $response->get_status());
        $data = $response->get_data();
        $this->assertFalse($data['value']);
    }

    /**
     * Verify that omitting the value returns HTTP 400 and preserves the saved preference.
     *
     * @return void
     */
    public function test_missing_value(): void
    {
        $request  = new WP_REST_Request('PUT', '/foldsnap/v1/preferences/showMediaCount');
        $response = $this->dispatchRequest($request);
        $this->assertSame(400, $response->get_status());
        $this->assertSame('foldsnap_invalid_preference_value', $response->get_data()['code']);

        $read = $this->dispatchRequest(new WP_REST_Request('GET', '/foldsnap/v1/preferences'));
        $this->assertTrue($read->get_data()['preferences']['showMediaCount']);
    }

    /**
     * Test PUT on int_array with a non-array value returns 400
     *
     * @return void
     */
    public function test_invalid_folder_list(): void
    {
        $request = new WP_REST_Request('PUT', '/foldsnap/v1/preferences/expandedFolders');
        $request->set_param('value', 'not an array');
        $response = $this->dispatchRequest($request);

        $this->assertSame(400, $response->get_status());
        $data = $response->get_data();
        $this->assertSame('foldsnap_invalid_preference_value', $data['code']);
    }

    /**
     * Test PUT on int sidebarWidth within range round-trips unchanged
     *
     * @return void
     */
    public function test_valid_sidebar_width(): void
    {
        $request = new WP_REST_Request('PUT', '/foldsnap/v1/preferences/sidebarWidth');
        $request->set_param('value', 400);
        $response = $this->dispatchRequest($request);
        $data     = $response->get_data();

        $this->assertSame(200, $response->get_status());
        $this->assertSame(400, $data['value']);
    }

    /**
     * Test PUT on int sidebarWidth below min is clamped to min
     *
     * @return void
     */
    public function test_minimum_sidebar_width(): void
    {
        $request = new WP_REST_Request('PUT', '/foldsnap/v1/preferences/sidebarWidth');
        $request->set_param('value', 50);
        $response = $this->dispatchRequest($request);
        $data     = $response->get_data();

        $this->assertSame(200, $response->get_status());
        $this->assertSame(UserPreferencesService::SIDEBAR_WIDTH_MIN, $data['value']);
    }

    /**
     * Test PUT on int sidebarWidth above max is clamped to max
     *
     * @return void
     */
    public function test_maximum_sidebar_width(): void
    {
        $request = new WP_REST_Request('PUT', '/foldsnap/v1/preferences/sidebarWidth');
        $request->set_param('value', 9999);
        $response = $this->dispatchRequest($request);
        $data     = $response->get_data();

        $this->assertSame(200, $response->get_status());
        $this->assertSame(UserPreferencesService::SIDEBAR_WIDTH_MAX, $data['value']);
    }

    /**
     * A non-numeric width is sanitized and clamped.
     *
     * @return void
     */
    public function test_non_numeric_width(): void
    {
        $request = new WP_REST_Request('PUT', '/foldsnap/v1/preferences/sidebarWidth');
        $request->set_param('value', 'wide');
        $response = $this->dispatchRequest($request);

        $this->assertSame(200, $response->get_status());
        $data = $response->get_data();
        $this->assertSame(UserPreferencesService::SIDEBAR_WIDTH_MIN, $data['value']);
    }

    /**
     * Test PUT on selectedFolderId with 0 (Root) is preserved
     *
     * @return void
     */
    public function test_root_selection(): void
    {
        $request = new WP_REST_Request('PUT', '/foldsnap/v1/preferences/selectedFolderId');
        $request->set_param('value', 0);
        $response = $this->dispatchRequest($request);
        $data     = $response->get_data();

        $this->assertSame(200, $response->get_status());
        $this->assertSame(0, $data['value']);
    }

    /**
     * Test PUT on selectedFolderId with a negative value is clamped to 0
     *
     * @return void
     */
    public function test_negative_folder_selection(): void
    {
        $request = new WP_REST_Request('PUT', '/foldsnap/v1/preferences/selectedFolderId');
        $request->set_param('value', -5);
        $response = $this->dispatchRequest($request);
        $data     = $response->get_data();

        $this->assertSame(200, $response->get_status());
        $this->assertSame(0, $data['value']);
    }

    /**
     * Test that two users see independent preferences via the REST endpoint
     *
     * @return void
     */
    public function test_user_isolation(): void
    {
        $put = new WP_REST_Request('PUT', '/foldsnap/v1/preferences/expandedFolders');
        $put->set_param('value', [42]);
        $this->dispatchRequest($put);

        $otherUserId = self::factory()->user->create(['role' => 'administrator']);
        wp_set_current_user($otherUserId);

        $response = $this->dispatchRequest(new WP_REST_Request('GET', '/foldsnap/v1/preferences'));
        $data     = $response->get_data();

        $this->assertSame([0], $data['preferences']['expandedFolders']);
    }

    /**
     * Dispatch a REST request via the global server
     *
     * @param WP_REST_Request $request REST request object
     *
     * @return WP_REST_Response
     */
    private function dispatchRequest(WP_REST_Request $request): WP_REST_Response
    {
        return rest_do_request($request);
    }
}
