<?php

/**
 * Resolve and persist attachment-owned physical storage metrics.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Services;

use FoldSnap\Utils\Sanitize;

final class AttachmentStorageService
{
    public const META_ORIGINAL_SIZE   = '_foldsnap_filesize';
    public const META_DISK_SIZE       = '_foldsnap_disk_filesize';
    public const META_DISK_FILE_COUNT = '_foldsnap_disk_file_count';

    /**
     * Discover every WordPress-managed local file owned by an attachment.
     *
     * @param int               $attachmentId Attachment post ID.
     * @param array<mixed>|null $metadata     Metadata being generated, or null to read persisted metadata.
     *
     * @return array{
     *   attachment_id:int,
     *   original:array{filename:string,path:string,size:int,exists:bool}|null,
     *   original_size:int,
     *   disk_file_count:int,
     *   disk_size:int,
     *   files:array<int,array{key:string,label:string,filename:string,path:string,size:int,exists:bool,width:int,height:int,is_original:bool}>
     * }
     */
    public function getSnapshot(int $attachmentId, ?array $metadata = null): array
    {
        if (null === $metadata) {
            $storedMetadata = wp_get_attachment_metadata($attachmentId);
            $metadata       = is_array($storedMetadata) ? $storedMetadata : [];
        }
        $backups = get_post_meta($attachmentId, '_wp_attachment_backup_sizes', true);
        if (! is_array($backups)) {
            $backups = [];
        }

        $attachedPath = get_attached_file($attachmentId, true);
        $attachedPath = is_string($attachedPath) ? $attachedPath : '';
        $directory    = $this->resolveDirectory($attachedPath, $metadata);

        $originalFilename = $this->readString($metadata, 'original_image');
        if ('' === $originalFilename) {
            $originalFilename = $this->readNestedString($backups, 'full-orig', 'file');
        }
        if ('' === $originalFilename && '' !== $attachedPath) {
            $originalFilename = wp_basename($attachedPath);
        }

        /** @var array<int,array{key:string,label:string,path:string,width:int,height:int,is_original:bool}> $candidates */
        $candidates = [];
        if ('' !== $originalFilename) {
            $candidates[] = [
                'key'         => 'original',
                'label'       => __('Original', 'foldsnap'),
                'path'        => $this->resolvePath($directory, $originalFilename),
                'width'       => 0,
                'height'      => 0,
                'is_original' => true,
            ];
        }
        if ('' !== $attachedPath) {
            $candidates[] = [
                'key'         => 'full',
                'label'       => __('Full size', 'foldsnap'),
                'path'        => $attachedPath,
                'width'       => $this->readInt($metadata, 'width'),
                'height'      => $this->readInt($metadata, 'height'),
                'is_original' => '' === $originalFilename,
            ];
        }

        $sizes = isset($metadata['sizes']) && is_array($metadata['sizes']) ? $metadata['sizes'] : [];
        foreach ($sizes as $key => $size) {
            if (! is_string($key) || ! is_array($size)) {
                continue;
            }
            $filename = $this->readString($size, 'file');
            if ('' === $filename) {
                continue;
            }
            $candidates[] = [
                'key'         => 'size:' . $key,
                'label'       => $this->formatLabel($key),
                'path'        => $this->resolvePath($directory, $filename),
                'width'       => $this->readInt($size, 'width'),
                'height'      => $this->readInt($size, 'height'),
                'is_original' => false,
            ];
        }

        foreach ($backups as $key => $backup) {
            if (! is_string($key) || ! is_array($backup)) {
                continue;
            }
            $filename = $this->readString($backup, 'file');
            if ('' === $filename) {
                continue;
            }
            $candidates[] = [
                'key'         => 'backup:' . $key,
                'label'       => sprintf(
                    /* translators: %s: WordPress image backup key. */
                    __('Editor backup: %s', 'foldsnap'),
                    $this->formatLabel($key)
                ),
                'path'        => $this->resolvePath($directory, $filename),
                'width'       => $this->readInt($backup, 'width'),
                'height'      => $this->readInt($backup, 'height'),
                'is_original' => false,
            ];
        }

        /** @var array<string,bool> $seen */
        $seen = [];
        /** @var array<int,array{key:string,label:string,filename:string,path:string,size:int,exists:bool,width:int,height:int,is_original:bool}> $files */
        $files         = [];
        $original      = null;
        $diskSize      = 0;
        $diskFileCount = 0;

        foreach ($candidates as $candidate) {
            $normalized = $this->normalizePath($candidate['path']);
            if (isset($seen[$normalized])) {
                continue;
            }
            $seen[$normalized] = true;
            $exists            = is_file($candidate['path']) && is_readable($candidate['path']);
            $size              = $exists ? filesize($candidate['path']) : 0;
            $size              = is_int($size) ? max(0, $size) : 0;
            $file              = [
                'key'         => $candidate['key'],
                'label'       => $candidate['label'],
                'filename'    => wp_basename($candidate['path']),
                'path'        => $candidate['path'],
                'size'        => $size,
                'exists'      => $exists,
                'width'       => $candidate['width'],
                'height'      => $candidate['height'],
                'is_original' => $candidate['is_original'],
            ];
            $files[]           = $file;

            if ($candidate['is_original'] && null === $original) {
                $original = [
                    'filename' => $file['filename'],
                    'path'     => $file['path'],
                    'size'     => $file['size'],
                    'exists'   => $file['exists'],
                ];
            }
            if ($exists) {
                ++$diskFileCount;
                $diskSize += $size;
            }
        }

        return [
            'attachment_id'   => $attachmentId,
            'original'        => $original,
            'original_size'   => null !== $original ? $original['size'] : 0,
            'disk_file_count' => $diskFileCount,
            'disk_size'       => $diskSize,
            'files'           => $files,
        ];
    }

    /**
     * Persist one computed snapshot for incremental counter reads.
     *
     * @param int               $attachmentId Attachment ID.
     * @param array<mixed>|null $metadata     Metadata being generated, or null to read persisted metadata.
     *
     * @return array{original_size:int,disk_file_count:int,disk_size:int}
     */
    public function refreshStoredMetrics(int $attachmentId, ?array $metadata = null): array
    {
        $snapshot = $this->getSnapshot($attachmentId, $metadata);
        update_post_meta($attachmentId, self::META_ORIGINAL_SIZE, (string) $snapshot['original_size']);
        update_post_meta($attachmentId, self::META_DISK_FILE_COUNT, (string) $snapshot['disk_file_count']);
        update_post_meta($attachmentId, self::META_DISK_SIZE, (string) $snapshot['disk_size']);

        return [
            'original_size'   => $snapshot['original_size'],
            'disk_file_count' => $snapshot['disk_file_count'],
            'disk_size'       => $snapshot['disk_size'],
        ];
    }

    /**
     * Find the base directory for an attachment's files.
     *
     * @param string       $attachedPath Current attached path.
     * @param array<mixed> $metadata     Attachment metadata.
     *
     * @return string
     */
    private function resolveDirectory(string $attachedPath, array $metadata): string
    {
        if ('' !== $attachedPath) {
            return dirname($attachedPath);
        }

        $relative = $this->readString($metadata, 'file');
        $uploads  = wp_get_upload_dir();
        $baseDir  = isset($uploads['basedir']) && is_string($uploads['basedir']) ? $uploads['basedir'] : '';
        return '' !== $relative ? trailingslashit($baseDir) . dirname($relative) : $baseDir;
    }

    /**
     * Resolve an attachment filename within its storage directory.
     *
     * @param string $directory Base attachment directory.
     * @param string $filename  Metadata filename.
     *
     * @return string
     */
    private function resolvePath(string $directory, string $filename): string
    {
        return trailingslashit($directory) . wp_basename($filename);
    }

    /**
     * Normalize path separators and resolve the real path when available.
     *
     * @param string $path File path.
     *
     * @return string
     */
    private function normalizePath(string $path): string
    {
        $real = realpath($path);
        return wp_normalize_path(false !== $real ? $real : $path);
    }

    /**
     * Read a string field from attachment metadata.
     *
     * @param array<mixed> $values Source values.
     * @param string       $key    Key.
     *
     * @return string
     */
    private function readString(array $values, string $key): string
    {
        return isset($values[$key]) && is_string($values[$key]) ? $values[$key] : '';
    }

    /**
     * Read a nonnegative integer field from attachment metadata.
     *
     * @param array<mixed> $values Source values.
     * @param string       $key    Key.
     *
     * @return int
     */
    private function readInt(array $values, string $key): int
    {
        return isset($values[$key]) ? max(0, Sanitize::toInt($values[$key])) : 0;
    }

    /**
     * Read a string from a nested metadata record.
     *
     * @param array<mixed> $values Source values.
     * @param string       $first  First key.
     * @param string       $second Second key.
     *
     * @return string
     */
    private function readNestedString(array $values, string $first, string $second): string
    {
        return isset($values[$first]) && is_array($values[$first])
            ? $this->readString($values[$first], $second)
            : '';
    }

    /**
     * Convert a storage key into a display label.
     *
     * @param string $key Metadata size key.
     *
     * @return string
     */
    private function formatLabel(string $key): string
    {
        return ucwords(str_replace(['-', '_'], ' ', $key));
    }
}
