<?php

/**
 * Replace a single local attachment from the Media Library.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Controllers\REST;

use FoldSnap\Core\Controllers\AbstractRestController;
use FoldSnap\Services\MediaReplacementService;
use FoldSnap\Utils\Sanitize;
use InvalidArgumentException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

final class RestMediaReplaceController extends AbstractRestController
{
    use TraitRestRequestUtils;

    /**
     * Initialize the stateless controller.
     */
    protected function __construct()
    {
    }

    /**
     * Register the upload route. WordPress authenticates cookie requests using the REST nonce.
     *
     * @return void
     */
    public function registerRoutes(): void
    {
        register_rest_route(self::REST_NAMESPACE, '/media/(?P<id>[\d]+)/replace', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [
                $this,
                'replace',
            ],
            'permission_callback' => static function (WP_REST_Request $request): bool {
                $id = Sanitize::toInt($request->get_url_params()['id'] ?? null);
                return $id > 0 && 'attachment' === get_post_type($id) && current_user_can('upload_files') && current_user_can('edit_post', $id);
            },
        ]);
    }

    /**
     * Receive only real PHP file uploads.
     *
     * @param WP_REST_Request $request Multipart file and attachment ID.
     *
     * @return WP_REST_Response|WP_Error
     */
    public function replace(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return $this->handleRestRequest(static function () use ($request): WP_REST_Response {
            $file = $request->get_file_params()['file'] ?? null;
            if (
                !is_array($file) || UPLOAD_ERR_OK !== ($file['error'] ?? null)
                || !is_string($file['name'] ?? null) || !is_string($file['tmp_name'] ?? null)
                || !is_uploaded_file($file['tmp_name'])
            ) {
                throw new InvalidArgumentException(esc_html__('Choose a file within the upload size limit.', 'foldsnap'));
            }
            $id = Sanitize::toInt($request->get_url_params()['id'] ?? null);
            (new MediaReplacementService())->replace($id, $file['tmp_name'], sanitize_file_name($file['name']));
            return new WP_REST_Response(['id' => $id]);
        });
    }
}
