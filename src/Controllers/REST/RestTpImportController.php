<?php

/**
 * Administration endpoint for resumable third-party imports.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Controllers\REST;

use FoldSnap\Core\Controllers\AbstractRestController;
use FoldSnap\Services\TpImport\TpImportService;
use FoldSnap\Utils\Sanitize;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

final class RestTpImportController extends AbstractRestController
{
    /**
     * Initialize the stateless endpoint controller.
     */
    protected function __construct()
    {
    }

    /**
     * Register the endpoint for importing folders from another plugin.
     *
     * @return void
     */
    public function registerRoutes(): void
    {
        register_rest_route(self::REST_NAMESPACE, '/tp-import', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [
                $this,
                'processChunk',
            ],
            'permission_callback' => [
                $this,
                'checkPermission',
            ],
            'args'                => [
                'source' => [
                    'type'     => 'string',
                    'required' => true,
                ],
                'limit'  => [
                    'type'    => 'integer',
                    'default' => 200,
                    'minimum' => 1,
                    'maximum' => 200,
                ],
                'run_id' => [
                    'type'      => 'string',
                    'default'   => '',
                    'maxLength' => 36,
                ],
            ],
        ]);
    }

    /**
     * WordPress REST cookie authentication verifies the REST nonce.
     *
     * @return bool
     */
    public function checkPermission(): bool
    {
        return current_user_can('manage_options');
    }

    /**
     * Import the next batch of folders and media assignments.
     *
     * @param WP_REST_Request $request Source selection and continuation identity.
     *
     * @return WP_REST_Response|WP_Error
     */
    public function processChunk(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        try {
            return new WP_REST_Response(TpImportService::create()->processChunk(
                Sanitize::str($request->get_param('source')),
                Sanitize::toInt($request->get_param('limit')),
                Sanitize::str($request->get_param('run_id'))
            ));
        } catch (InvalidArgumentException $error) {
            return new WP_Error('foldsnap_import_invalid', $error->getMessage(), ['status' => 400]);
        } catch (RuntimeException $error) {
            return new WP_Error('foldsnap_import_failed', $error->getMessage(), ['status' => 409 === $error->getCode() ? 409 : 500]);
        } catch (Throwable $error) {
            return new WP_Error('foldsnap_import_failed', __('Import failed. Retry to resume from saved progress.', 'foldsnap'), ['status' => 500]);
        }
    }
}
