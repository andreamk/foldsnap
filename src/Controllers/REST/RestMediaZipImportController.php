<?php

/**
 * Accept a ZIP archive from the Media Library uploader.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Controllers\REST;

use FoldSnap\Core\Controllers\AbstractRestController;
use FoldSnap\Services\FolderCounterService;
use FoldSnap\Services\FolderRepository;
use FoldSnap\Services\Integrations\UploadService;
use FoldSnap\Services\MediaFolderAssignmentService;
use FoldSnap\Services\MediaZipImportService;
use FoldSnap\Utils\Sanitize;
use InvalidArgumentException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use ZipArchive;

final class RestMediaZipImportController extends AbstractRestController
{
    use TraitRestRequestUtils;
    use TraitRestFolderPresenter;

    /**
     * Initialize the stateless controller.
     */
    protected function __construct()
    {
    }

    /**
     * Register the endpoint. WordPress verifies the REST nonce for cookie authentication.
     *
     * @return void
     */
    public function registerRoutes(): void
    {
        register_rest_route(self::REST_NAMESPACE, '/media/import-zip', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [
                $this,
                'importZip',
            ],
            'permission_callback' => static fn (): bool => current_user_can('upload_files'),
            'args'                => [
                'folder_id' => [
                    'type'    => 'integer',
                    'minimum' => 0,
                    'default' => 0,
                ],
            ],
        ]);
    }

    /**
     * Import an uploaded ZIP into the selected folder and return the affected folders.
     *
     * @param WP_REST_Request $request Multipart archive upload and destination folder ID.
     *
     * @return WP_REST_Response|WP_Error
     */
    public function importZip(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        if (!class_exists(ZipArchive::class)) {
            return new WP_Error('foldsnap_zip_unavailable', __('ZIP import requires the PHP ZIP extension.', 'foldsnap'), ['status' => 501]);
        }

        return $this->handleRestRequest(function () use ($request): WP_REST_Response {
            $file = $request->get_file_params()['archive'] ?? null;
            if (
                !is_array($file) || UPLOAD_ERR_OK !== ($file['error'] ?? null)
                || !is_string($file['name'] ?? null) || !str_ends_with(strtolower($file['name']), '.zip')
                || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])
            ) {
                throw new InvalidArgumentException(esc_html__('Choose a ZIP archive within the upload size limit.', 'foldsnap'));
            }
            $size = filesize($file['tmp_name']);
            if (false === $size || $size < 1 || $size > wp_max_upload_size()) {
                throw new InvalidArgumentException(esc_html__('The ZIP archive is empty or exceeds the upload limit.', 'foldsnap'));
            }

            require_once ABSPATH . 'wp-admin/includes/file.php';
            $counters = new FolderCounterService();
            $folders  = new FolderRepository($counters);
            $importer = new MediaZipImportService($folders, new MediaFolderAssignmentService($folders, $counters), new UploadService());
            $result   = $importer->import($file['tmp_name'], Sanitize::toInt($request->get_param('folder_id')));

            return new WP_REST_Response([
                'imported'           => $result['imported'],
                'folders_created'    => $result['folders_created'],
                'skipped'            => $result['skipped'],
                'changed_parent_ids' => $result['changed_parent_ids'],
                'folders'            => $this->decorateFolders($folders->getByIds($result['folder_ids'])),
            ]);
        });
    }
}
