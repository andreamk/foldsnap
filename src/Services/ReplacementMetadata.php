<?php

/**
 * Generate replacement variants before touching the live attachment.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Services;

use FoldSnap\Services\Integrations\DownloadService;
use InvalidArgumentException;
use RuntimeException;

final class ReplacementMetadata
{
    private static ?int $stagingId = null;

    /**
     * Core reports a new upload when generating thumbnails, even for an existing attachment.
     *
     * @param int $id Attachment ID.
     *
     * @return bool
     */
    public static function isStaging(int $id): bool
    {
        return self::$stagingId === $id;
    }

    /**
     * Keep Core's incremental thumbnail metadata and scaled paths out of the database.
     *
     * @param int    $id   Attachment ID.
     * @param string $path Staged source.
     * @param string $mime Validated MIME type.
     *
     * @return array<mixed>
     */
    public static function generate(int $id, string $path, string $mime): array
    {
        require_once ABSPATH . 'wp-admin/includes/image.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';

        // Read audio/video tags without inserting a second attachment for embedded artwork.
        if (str_starts_with($mime, 'audio/') || str_starts_with($mime, 'video/')) {
            $data = str_starts_with($mime, 'audio/') ? wp_read_audio_metadata($path) : wp_read_video_metadata($path);
            if (!is_array($data)) {
                throw new InvalidArgumentException(esc_html__('The media file could not be read.', 'foldsnap'));
            }
            if (isset($data['image']) && is_array($data['image'])) {
                unset($data['image']['data']);
            }
            $data['filesize'] = wp_filesize($path);
            return $data;
        }

        $defer           = static function (mixed $check, int $postId, string $key) use ($id): mixed {
            return $postId === $id && in_array($key, ['_wp_attached_file', '_wp_attachment_metadata'], true) ? true : $check;
        };
        self::$stagingId = $id;
        add_filter('update_post_metadata', $defer, 10, 3);
        try {
            $metadata = wp_generate_attachment_metadata($id, $path);
        } finally {
            remove_filter('update_post_metadata', $defer);
            self::$stagingId = null;
        }
        if (str_starts_with($mime, 'image/') && empty($metadata['width'])) {
            throw new InvalidArgumentException(esc_html__('WordPress could not process the replacement image.', 'foldsnap'));
        }
        return $metadata;
    }

    /**
     * Published posts may link directly to a resized image whose filename includes its old dimensions.
     *
     * @param int          $id       Attachment ID.
     * @param string       $full     Staged full-size image.
     * @param string       $mime     Image format.
     * @param array<mixed> $metadata Generated image metadata.
     *
     * @return array<mixed>
     */
    public static function retainSizeUrls(int $id, string $full, string $mime, array $metadata): array
    {
        $old = wp_get_attachment_metadata($id, true);
        if (!is_array($old) || !is_array($old['sizes'] ?? null) || !is_array($metadata['sizes'] ?? null)) {
            return $metadata;
        }
        $directory = dirname($full);
        $fs        = DownloadService::filesystem();
        foreach ($old['sizes'] as $key => $previous) {
            if (!is_array($previous) || !is_string($previous['file'] ?? null)) {
                continue;
            }
            $name = $previous['file'];
            if (wp_basename($name) !== $name || file_exists($directory . '/' . $name) || wp_check_filetype($name)['type'] !== $mime) {
                continue;
            }
            $size = $metadata['sizes'][$key] ?? null;
            if (is_array($size) && is_string($size['file'] ?? null) && ($size['mime-type'] ?? null) === $mime) {
                $source = $directory . '/' . wp_basename($size['file']);
            } elseif (
                null === $size && isset($metadata['width'], $metadata['height']) && isset($previous['width'], $previous['height'])
                && $metadata['width'] <= $previous['width'] && $metadata['height'] <= $previous['height']
            ) {
                // A smaller upload needs no resize. Keep the old link working without upscaling it.
                $source = $full;
                $size   = [
                    'width'     => $metadata['width'],
                    'height'    => $metadata['height'],
                    'mime-type' => $mime,
                    'filesize'  => wp_filesize($full),
                ];
            } elseif (
                null === $size && is_int($previous['width'] ?? null) && is_int($previous['height'] ?? null)
                && $previous['width'] > 0 && $previous['height'] > 0
            ) {
                // A retired theme size can still be embedded in published content.
                $editor = wp_get_image_editor($full);
                if (is_wp_error($editor) || is_wp_error($editor->resize($previous['width'], $previous['height']))) {
                    continue;
                }
                $resized = $editor->save($directory . '/' . $name, $mime);
                if (!is_wp_error($resized) && $name === $resized['file'] && $mime === $resized['mime-type']) {
                    unset($resized['path']);
                    $metadata['sizes'][$key] = $resized;
                }
                continue;
            } else {
                continue;
            }
            if (!is_file($source) || !$fs->copy($source, $directory . '/' . $name, false, 0644)) {
                throw new RuntimeException('Cannot stage the published image size.');
            }
            $size['file']            = $name;
            $metadata['sizes'][$key] = $size;
        }
        return $metadata;
    }
}
