<?php

/**
 * Authenticated recursive folder archive download.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Controllers\EntryPoints;

use FoldSnap\Core\Controllers\AbstractController;
use FoldSnap\Services\FolderArchiveService;
use FoldSnap\Services\FolderCounterService;
use FoldSnap\Services\FolderRepository;
use FoldSnap\Utils\SanitizeInput;
use FoldSnap\Utils\Log;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class FolderDownloadController extends AbstractController
{
    public const ACTION       = 'foldsnap_download_folder';
    public const NONCE_ACTION = 'foldsnap_download_folder';

    private readonly FolderArchiveService $archives;

    /**
     * Initialize the archive builder.
     */
    protected function __construct()
    {
        $repository     = new FolderRepository(new FolderCounterService());
        $this->archives = new FolderArchiveService($repository);
    }

    /**
     * Register the authenticated admin-post handler.
     *
     * @return void
     */
    protected function registerHooks(): void
    {
        add_action('admin_post_' . self::ACTION, [$this, 'download']);
    }

    /**
     * Validate the request, build the archive, and stream it to the browser.
     *
     * @return void
     */
    public function download(): void
    {
        if (! current_user_can('upload_files')) {
            wp_die(
                esc_html__('You are not allowed to download this folder.', 'foldsnap'),
                esc_html__('Folder download failed', 'foldsnap'),
                ['response' => 403]
            );
        }

        $nonce = SanitizeInput::nonce(INPUT_GET, '_wpnonce');
        if (! wp_verify_nonce($nonce, self::NONCE_ACTION)) {
            wp_die(
                esc_html__('The folder download link has expired. Reload the page and try again.', 'foldsnap'),
                esc_html__('Folder download failed', 'foldsnap'),
                ['response' => 403]
            );
        }

        $folderId          = SanitizeInput::toInt(INPUT_GET, 'folder_id', 0);
        $mode              = SanitizeInput::str(INPUT_GET, 'mode');
        $includeSubfolders = SanitizeInput::toBool(INPUT_GET, 'include_subfolders', true);
        if ('' === $mode) {
            $mode = FolderArchiveService::MODE_ORIGINALS;
        }

        try {
            $archive = $this->archives->createArchive($folderId, $mode, $includeSubfolders);
        } catch (InvalidArgumentException $error) {
            wp_die(
                esc_html($error->getMessage()),
                esc_html__('Folder download failed', 'foldsnap'),
                ['response' => 404]
            );
        } catch (RuntimeException $error) {
            wp_die(
                esc_html($error->getMessage()),
                esc_html__('Folder download failed', 'foldsnap'),
                ['response' => 500]
            );
        } catch (Throwable $error) {
            Log::exception($error, 'Folder download failed');
            wp_die(
                esc_html__('An unexpected error occurred.', 'foldsnap'),
                esc_html__('Folder download failed', 'foldsnap'),
                ['response' => 500]
            );
        }

        $path = $archive['path'];
        if (! is_file($path) || ! is_readable($path)) {
            wp_die(
                esc_html__('The folder archive could not be read.', 'foldsnap'),
                esc_html__('Folder download failed', 'foldsnap'),
                ['response' => 500]
            );
        }

        register_shutdown_function(
            static function () use ($path): void {
                if (file_exists($path)) {
                    wp_delete_file($path);
                }
            }
        );

        $downloadName = $archive['download_name'];
        $headerName   = str_replace(['"', '\\'], '', $downloadName);
        nocache_headers();
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $headerName . '"; filename*=UTF-8\'\'' . rawurlencode($downloadName));
        header('Content-Length: ' . (string) filesize($path));
        header('X-Content-Type-Options: nosniff');

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        // WP_Filesystem has no streaming-read API; get_contents() would load the full ZIP in memory.
        $stream = fopen($path, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        if (false === $stream) {
            wp_delete_file($path);
            wp_die(
                esc_html__('The folder archive could not be opened.', 'foldsnap'),
                esc_html__('Folder download failed', 'foldsnap'),
                ['response' => 500]
            );
        }

        fpassthru($stream);
        fclose($stream); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        wp_delete_file($path);
        exit;
    }
}
