<?php

/**
 * Import validated upload sources through WordPress's media pipeline.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Services\Integrations;

use FoldSnap\Services\MediaReplacementService;
use InvalidArgumentException;
use RuntimeException;

final class UploadService
{
    /**
     * Import a remote, encoded or CLI-local file. The source file is never moved.
     *
     * @param string|null          $url       Remote HTTP(S) URL.
     * @param string|null          $base64    Encoded file contents.
     * @param string|null          $filename  Filename for encoded contents.
     * @param string|null          $local     Trusted CLI-local source.
     * @param array<string,string> $metadata  Post metadata for a new attachment.
     * @param int|null             $replaceId Replace this attachment instead of creating one.
     *
     * @return int Attachment ID.
     */
    public function upload(
        ?string $url,
        ?string $base64,
        ?string $filename,
        ?string $local,
        array $metadata,
        ?int $replaceId = null
    ): int {
        if (1 !== count(array_filter([$url, $base64, $local], static fn(?string $value): bool => null !== $value))) {
            throw new InvalidArgumentException(esc_html__('Provide exactly one upload source.', 'foldsnap'));
        }
        require_once ABSPATH . 'wp-admin/includes/file.php';

        $limit = wp_max_upload_size();
        if ($limit < 1) {
            throw new InvalidArgumentException(esc_html__('Uploads are disabled on this site.', 'foldsnap'));
        }
        $path = wp_tempnam('foldsnap-upload');
        if (false === $path) {
            throw new RuntimeException('Unable to create an upload temporary file.');
        }
        try {
            if (null !== $url) {
                if (!wp_http_validate_url($url)) {
                    throw new InvalidArgumentException(esc_html__('Provide a publicly reachable HTTP or HTTPS upload URL.', 'foldsnap'));
                }
                $response = wp_safe_remote_get($url, [
                    'timeout'             => 30,
                    'stream'              => true,
                    'filename'            => $path,
                    'limit_response_size' => $limit + 1,
                ]);
                if (is_wp_error($response) || 200 !== wp_remote_retrieve_response_code($response)) {
                    throw new InvalidArgumentException(esc_html__('The upload URL could not be downloaded.', 'foldsnap'));
                }
                $urlPath    = wp_parse_url($url, PHP_URL_PATH);
                $filename ??= is_string($urlPath) ? rawurldecode(wp_basename($urlPath)) : '';
            } elseif (null !== $local) {
                if (!is_file($local) || !is_readable($local) || filesize($local) > $limit) {
                    throw new InvalidArgumentException(esc_html__('The upload file is unreadable or exceeds the upload limit.', 'foldsnap'));
                }
                if (!DownloadService::filesystem()->copy($local, $path, true)) {
                    throw new RuntimeException('Unable to copy upload source.');
                }
                $filename = wp_basename($local);
            } elseif (null !== $base64) {
                if (null === $filename || '' === $filename || strlen($base64) > 4 * (int) ceil($limit / 3)) {
                    throw new InvalidArgumentException(esc_html__('Provide a filename and contents within the upload limit.', 'foldsnap'));
                }
                // Decode an upload payload, then validate it through WordPress's media pipeline; never execute it.
                $contents = base64_decode($base64, true); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
                if (false === $contents || !DownloadService::filesystem()->put_contents($path, $contents, 0600)) {
                    throw new InvalidArgumentException(esc_html__('Invalid base64 upload contents.', 'foldsnap'));
                }
                unset($contents);
            }
            clearstatcache(true, $path);
            $size = filesize($path);
            if (false === $size || $size < 1 || $size > wp_max_upload_size()) {
                throw new InvalidArgumentException(esc_html__('The file is empty or exceeds the upload limit.', 'foldsnap'));
            }
            if (null !== $replaceId) {
                (new MediaReplacementService())->replace($replaceId, $path, sanitize_file_name($filename ?? ''));
                return $replaceId;
            }
            return $this->sideload($path, $filename ?? '', $metadata);
        } finally {
            if (is_file($path)) {
                wp_delete_file($path);
            }
        }
    }

    /**
     * Import a disposable, local temporary file through WordPress.
     *
     * @param string               $path     Temporary file, consumed on success.
     * @param string               $filename Original filename.
     * @param array<string,string> $metadata Post metadata.
     *
     * @return int Created attachment ID.
     */
    public function sideload(string $path, string $filename, array $metadata = []): int
    {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $filename = sanitize_file_name($filename);
        if ('' === $filename || !wp_check_filetype($filename, get_allowed_mime_types())['type']) {
            throw new InvalidArgumentException(esc_html__('This upload file type is not allowed.', 'foldsnap'));
        }
        $postData = [];
        foreach (['title' => 'post_title', 'caption' => 'post_excerpt', 'description' => 'post_content'] as $field => $postField) {
            if (isset($metadata[$field])) {
                $postData[$postField] = sanitize_textarea_field($metadata[$field]);
            }
        }
        $file = [
            'name'     => $filename,
            'tmp_name' => $path,
            'type'     => '',
        ];
        $id   = media_handle_sideload($file, 0, null, wp_slash($postData));
        if (is_wp_error($id)) {
            throw new InvalidArgumentException(esc_html($id->get_error_message()));
        }
        if (isset($metadata['alt'])) {
            update_post_meta($id, '_wp_attachment_image_alt', wp_slash(sanitize_text_field($metadata['alt'])));
        }
        return $id;
    }
}
