<?php

/**
 * Replace an attachment in place, keeping its post, links and folder assignment.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Services;

use FoldSnap\Services\Integrations\DownloadService;
use FoldSnap\Utils\Sanitize;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class MediaReplacementService
{
    /**
     * Prepare uploads in isolation and swap files only after generation succeeds.
     *
     * @param int    $id       Attachment ID.
     * @param string $source   Temporary upload path.
     * @param string $filename Client filename.
     *
     * @return void
     */
    public function replace(int $id, string $source, string $filename): void
    {
        if ('trash' === get_post_field('post_status', $id, 'raw')) {
            throw new InvalidArgumentException(esc_html__('Restore this attachment from the trash before replacing it.', 'foldsnap'));
        }
        $target = get_attached_file($id, true);
        $mime   = get_post_mime_type($id);
        $base   = realpath(wp_get_upload_dir()['basedir']);
        if (
            !is_string($target) || !is_string($mime) || false === $base || !is_file($target)
            || is_link($target) || !str_starts_with(wp_normalize_path((string) realpath($target)), trailingslashit(wp_normalize_path($base)))
        ) {
            throw new InvalidArgumentException(esc_html__('Only local files in the uploads directory can be replaced.', 'foldsnap'));
        }

        $size = filesize($source);
        if (false === $size || $size < 1 || $size > wp_max_upload_size()) {
            throw new InvalidArgumentException(esc_html__('The file is empty or exceeds the upload size limit.', 'foldsnap'));
        }
        $types = get_allowed_mime_types();
        $check = wp_check_filetype_and_ext($source, $filename, $types);
        if (
            wp_check_filetype($target, $types)['type'] !== $mime || wp_check_filetype($filename, $types)['type'] !== $mime
            || $check['type'] !== $mime || (str_starts_with($mime, 'image/') && wp_get_image_mime($source) !== $mime)
        ) {
            throw new InvalidArgumentException(esc_html__('Choose a file in the same format as the original.', 'foldsnap'));
        }

        $fs        = DownloadService::filesystem();
        $directory = dirname($target);
        $work      = $directory . '/.foldsnap-' . wp_generate_uuid4();
        $lock      = 'foldsnap_opt_replacing_' . $id;
        $started   = Sanitize::toInt(get_option($lock));
        if ($started > 0 && $started < time() - HOUR_IN_SECONDS) {
            delete_option($lock);
        }
        if (!add_option($lock, time(), '', false)) {
            throw new InvalidArgumentException(esc_html__('Another replacement is in progress for this file.', 'foldsnap'));
        }
        try {
            if (!$fs->mkdir($work, 0700) || !$fs->mkdir($work . '/previous', 0700)) {
                throw new RuntimeException('Cannot prepare the temporary media directory.');
            }
            $staged = $work . '/' . wp_basename($target);
            if (!$fs->copy($source, $staged, false, 0644) || filesize($staged) !== $size) {
                throw new RuntimeException('Cannot stage the replacement file.');
            }

            $metadata = ReplacementMetadata::generate($id, $staged, $mime);
            $files    = [wp_basename($target) => $staged];
            if (isset($metadata['file']) && is_string($metadata['file'])) {
                $files[wp_basename($target)] = $work . '/' . wp_basename($metadata['file']);
                $metadata['file']            = get_post_meta($id, '_wp_attached_file', true);
                $full                        = $files[wp_basename($target)];
                if (wp_get_image_mime($full) !== $mime) {
                    throw new InvalidArgumentException(esc_html__('WordPress changed the image format during processing.', 'foldsnap'));
                }
                $original = (new AttachmentStorageService())->getSnapshot($id)['original']['path'] ?? $target;
                if ($original !== $target) {
                    $name = wp_basename($original);
                    if (wp_check_filetype($name, $types)['type'] !== $mime || !$fs->copy($staged, $work . '/' . $name, false, 0644)) {
                        throw new RuntimeException('Cannot preserve the original image URL.');
                    }
                    $files[$name]               = $work . '/' . $name;
                    $metadata['original_image'] = $name;
                } elseif ($full !== $staged) {
                    $name                       = wp_unique_filename(
                        $directory,
                        pathinfo($target, PATHINFO_FILENAME) . '-original.' . pathinfo($target, PATHINFO_EXTENSION)
                    );
                    $files[$name]               = $staged;
                    $metadata['original_image'] = $name;
                }
            }
            if (str_starts_with($mime, 'image/')) {
                $metadata = ReplacementMetadata::retainSizeUrls($id, $full ?? $staged, $mime, $metadata);
            }
            if (isset($metadata['sizes']) && is_array($metadata['sizes'])) {
                foreach ($metadata['sizes'] as $variant) {
                    if (!is_array($variant) || !is_string($variant['file'] ?? null) || wp_basename($variant['file']) !== $variant['file']) {
                        throw new RuntimeException('Invalid image size metadata.');
                    }
                    $files[$variant['file']] = $work . '/' . $variant['file'];
                }
            }
            $this->install($id, $directory, $work, $files, $metadata);
        } finally {
            if (is_dir($work) && (!is_dir($work . '/previous') || [] === $fs->dirlist($work . '/previous'))) {
                $fs->delete($work, true);
            }
            delete_option($lock);
        }
    }

    /**
     * Keep originals until every file and the new metadata are in place.
     *
     * @param int                  $id        Attachment ID.
     * @param string               $directory Live uploads directory.
     * @param string               $work      Temporary directory.
     * @param array<string,string> $files     Staged files by destination basename.
     * @param array<mixed>         $metadata  Generated attachment metadata.
     *
     * @return void
     */
    private function install(int $id, string $directory, string $work, array $files, array $metadata): void
    {
        $fs       = DownloadService::filesystem();
        $snapshot = (new AttachmentStorageService())->getSnapshot($id);
        $previous = get_post_meta($id, '_wp_attachment_metadata', true);
        $backups  = get_post_meta($id, '_wp_attachment_backup_sizes', true);
        // Never discard a published image size that could not be staged under its old name.
        if (wp_attachment_is_image($id)) {
            foreach ($snapshot['files'] as $file) {
                if ($file['exists'] && str_starts_with($file['key'], 'size:') && !isset($files[$file['filename']])) {
                    throw new InvalidArgumentException(
                        esc_html__('A previous image size could not be preserved. The original files are unchanged.', 'foldsnap')
                    );
                }
            }
        }
        $saved     = [];
        $installed = [];
        $lifecycle = new AttachmentLifecycleService(new FolderCounterService());
        try {
            foreach ($snapshot['files'] as $file) {
                $path = $file['path'];
                if (!$file['exists']) {
                    continue;
                }
                $backup = $work . '/previous/' . $file['filename'];
                if (dirname($path) !== $directory || is_link($path) || !$fs->move($path, $backup)) {
                    throw new RuntimeException('Cannot back up the previous attachment files.');
                }
                $saved[$path] = $backup;
            }
            foreach ($files as $name => $source) {
                $path = $directory . '/' . $name;
                if (!is_file($source) || is_link($source) || is_link($path) || !$fs->move($source, $path)) {
                    throw new RuntimeException('Cannot install a media replacement file.');
                }
                $installed[] = $path;
            }

            clearstatcache();
            delete_post_meta($id, '_wp_attachment_backup_sizes');
            wp_update_attachment_metadata($id, $metadata);
            $stored = get_post_meta($id, '_wp_attachment_metadata', true);
            if (!is_array($stored) || metadata_exists('post', $id, '_wp_attachment_backup_sizes')) {
                throw new RuntimeException('Cannot save the replacement metadata.');
            }
            // Filters may add top-level fields. Every generated value, including all sizes, must survive.
            foreach ($metadata as $key => $value) {
                if (!array_key_exists($key, $stored) || $stored[$key] !== $value) {
                    throw new RuntimeException('Cannot save the replacement metadata.');
                }
            }
            $lifecycle->onMetadataGenerated($stored, $id, 'update');
            clean_post_cache($id);
        } catch (Throwable $error) {
            foreach ($installed as $path) {
                wp_delete_file($path);
            }
            $restored = true;
            foreach ($saved as $path => $backup) {
                if (!$fs->move($backup, $path)) {
                    $restored = false;
                }
            }
            clearstatcache();
            foreach (['_wp_attachment_metadata' => $previous, '_wp_attachment_backup_sizes' => $backups] as $key => $value) {
                if (is_array($value)) {
                    update_post_meta($id, $key, wp_slash($value));
                } else {
                    delete_post_meta($id, $key);
                }
            }
            $lifecycle->onMetadataGenerated($previous, $id, 'update');
            if (!$restored) {
                throw new RuntimeException('Cannot restore a media file. The backup was retained.');
            }
            throw $error;
        }
        foreach ($saved as $backup) {
            wp_delete_file($backup);
        }
    }
}
