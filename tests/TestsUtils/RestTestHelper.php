<?php

/**
 * Start an isolated REST server with fresh controller registration state.
 *
 * @package FoldSnap\Tests\TestsUtils
 */

declare(strict_types=1);

namespace FoldSnap\Tests\TestsUtils;

use FoldSnap\Controllers\REST\RestFolderMutationsController;
use FoldSnap\Controllers\REST\RestFoldersController;
use FoldSnap\Controllers\REST\RestMediaReplaceController;
use FoldSnap\Controllers\REST\RestMediaZipImportController;
use FoldSnap\Controllers\REST\RestUserPreferencesController;
use FoldSnap\Controllers\REST\RestTpImportController;
use WP_REST_Server;

final class RestTestHelper
{
    /**
     * Rebuild the REST server and register FoldSnap routes for the test.
     *
     * @return void
     */
    public static function resetServer(): void
    {
        $controllers = [
            RestFoldersController::class,
            RestFolderMutationsController::class,
            RestMediaReplaceController::class,
            RestMediaZipImportController::class,
            RestUserPreferencesController::class,
            RestTpImportController::class,
        ];
        foreach ($controllers as $class) {
            ReflectionTestHelper::resetControllerRegistration($class);
        }

        /** @var WP_REST_Server $wp_rest_server */
        global $wp_rest_server;
        $wp_rest_server = new WP_REST_Server();
        do_action('rest_api_init');
    }
}
