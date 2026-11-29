<?php

/**
 * Stream authenticated integration downloads through WordPress REST.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Controllers\REST;

use FoldSnap\Core\Integrations\AbilityPermission;
use FoldSnap\Services\Integrations\DownloadService;
use WP_Error;
use WP_HTTP_Response;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

final class RestIntegrationDownloadsController
{
    /**
     * Use the download service to resolve and serve integration tokens.
     *
     * @param DownloadService $downloads User-bound download storage.
     */
    public function __construct(private readonly DownloadService $downloads)
    {
    }

    /**
     * Expose the authenticated download route when abilities are enabled.
     *
     * @return void
     */
    public function register(): void
    {
        if (!AbilityPermission::isEnabled()) {
            return;
        }
        register_rest_route('foldsnap/v1', '/downloads/(?P<token>[a-f0-9]{64})', [
            'methods'             => WP_REST_Server::READABLE,
            'permission_callback' => [
                $this,
                'checkPermission',
            ],
            'callback'            => [
                $this,
                'download',
            ],
            'args'                => [
                'token' => [
                    'type'     => 'string',
                    'required' => true,
                ],
            ],
        ]);
        add_filter('rest_pre_serve_request', [$this, 'serve'], 10, 4);
    }

    /**
     * Check that the caller can redeem the download token.
     *
     * @param WP_REST_Request<array{token:string}> $request Request.
     *
     * @return bool|WP_Error
     */
    public function checkPermission(WP_REST_Request $request): bool|WP_Error
    {
        $record = $this->downloads->get($request['token'] ?? '');
        return is_wp_error($record) ? $record : true;
    }

    /**
     * Serve the file associated with an authorized token.
     *
     * @param WP_REST_Request<array{token:string}> $request Request.
     *
     * @return WP_REST_Response|WP_Error
     */
    public function download(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $record = $this->downloads->get($request['token'] ?? '');
        if (is_wp_error($record)) {
            return $record;
        }
        return new WP_REST_Response(['download' => $request['token']], 200, ['Cache-Control' => 'private, no-store']);
    }

    /**
     * Stream only successful responses from this controller.
     *
     * @param bool                                 $served  Already served.
     * @param WP_HTTP_Response                     $result  REST response.
     * @param WP_REST_Request<array{token:string}> $request Request.
     * @param WP_REST_Server                       $server  REST server.
     *
     * @return bool
     */
    public function serve(bool $served, WP_HTTP_Response $result, WP_REST_Request $request, WP_REST_Server $server): bool
    {
        if ($served || 200 !== $result->get_status() || 1 !== preg_match('#\A/foldsnap/v1/downloads/[a-f0-9]{64}\z#', $request->get_route())) {
            return $served;
        }
        $record = $this->downloads->get($request['token'] ?? '');
        if (is_wp_error($record)) {
            status_header(404);
            return true;
        }
        // WP_Filesystem cannot stream a file without loading it entirely into memory.
        $stream = fopen($record['path'], 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        if (false === $stream) {
            status_header(500);
            return true;
        }
        $server->send_header('Content-Type', $record['mime_type']);
        $server->send_header('Content-Length', (string) $record['size']);
        $server->send_header('Content-Disposition', 'attachment; filename="' . str_replace(['"', '\\'], '', $record['filename']) . '"');
        $server->send_header('X-Content-Type-Options', 'nosniff');
        fpassthru($stream);
        fclose($stream); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        return true;
    }
}
