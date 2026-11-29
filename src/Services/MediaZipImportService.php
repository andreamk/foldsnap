<?php

/**
 * Import ZIP entries as WordPress attachments in a FoldSnap folder tree.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Services;

use Exception;
use FoldSnap\Services\Integrations\UploadService;
use FoldSnap\Utils\Sanitize;
use InvalidArgumentException;
use RuntimeException;
use ZipArchive;

/**
 * @phpstan-type ArchiveEntry array{name:string,filename:?string,folders:list<string>,size:int,crc:int}
 */
final class MediaZipImportService
{
    public const FILE_LIMIT_OPTION = 'foldsnap_opt_zip_file_limit';

    private const DEFAULT_FILE_LIMIT = 200;

    private const MAX_FOLDERS       = 100;
    private const MAX_DEPTH         = 20;
    private const ASSIGN_BATCH_SIZE = 20;

    /**
     * Set up folder creation, media assignment and WordPress uploads for ZIP imports.
     *
     * @param FolderRepository             $folders     Folder persistence.
     * @param MediaFolderAssignmentService $assignments Media membership.
     * @param UploadService                $uploads     WordPress media pipeline.
     */
    public function __construct(
        private readonly FolderRepository $folders,
        private readonly MediaFolderAssignmentService $assignments,
        private readonly UploadService $uploads
    ) {
    }

    /**
     * Read the site's maximum file count per ZIP, falling back to the plugin default.
     *
     * @return int
     */
    public static function getFileLimit(): int
    {
        $limit = Sanitize::toInt(get_option(self::FILE_LIMIT_OPTION));
        return $limit > 0 ? $limit : self::DEFAULT_FILE_LIMIT;
    }

    /**
     * Validate the archive before changing the library. Keep successful entries if another fails.
     *
     * @param string $path     Temporary path of the uploaded ZIP.
     * @param int    $folderId Destination folder, or zero for Root.
     *
     * @return array{imported:int,folders_created:int,skipped:list<string>,folder_ids:list<int>,changed_parent_ids:list<int>}
     */
    public function import(string $path, int $folderId): array
    {
        if ($folderId < 0 || ($folderId > 0 && null === $this->folders->getById($folderId))) {
            throw new InvalidArgumentException(esc_html__('The destination folder no longer exists.', 'foldsnap'));
        }
        $archive = new ZipArchive();
        if (true !== $archive->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS)) {
            throw new InvalidArgumentException(esc_html__('The file could not be opened as a valid ZIP archive.', 'foldsnap'));
        }

        try {
            $entries = $this->readEntries($archive);
            return $this->importEntries($archive, $entries, $folderId);
        } finally {
            $archive->close();
        }
    }

    /**
     * Check the complete archive for unsafe paths, special entries and import limits before importing.
     *
     * @param ZipArchive $archive Open archive.
     *
     * @return list<ArchiveEntry>
     */
    private function readEntries(ZipArchive $archive): array
    {
        $fileLimit = self::getFileLimit();
        $files     = 0;

        $entries = $names = $directories = [];
        for ($index = 0; $index < $archive->numFiles; ++$index) {
            $stat = $archive->statIndex($index);
            if (false === $stat || $stat['size'] < 0 || 0 !== $stat['encryption_method']) {
                throw new InvalidArgumentException(esc_html__('The ZIP archive contains an unreadable or encrypted entry.', 'foldsnap'));
            }

            $name        = $stat['name'];
            $isDirectory = str_ends_with($name, '/');
            $segments    = explode('/', $isDirectory ? substr($name, 0, -1) : $name);
            if (
                isset($names[$name]) || strlen($name) > 1024 || 1 === preg_match('/[\x00-\x1f\x7f]|^[a-z]:/i', $name)
                || str_contains($name, '\\') || in_array('', $segments, true) || in_array('.', $segments, true)
                || in_array('..', $segments, true) || !$this->isRegularEntry($archive, $index, $isDirectory)
            ) {
                throw new InvalidArgumentException(esc_html__('The ZIP archive contains an unsafe file or folder path.', 'foldsnap'));
            }
            $names[$name] = true;
            if ('__MACOSX' === $segments[0] || array_filter($segments, static fn (string $segment): bool => str_starts_with($segment, '.'))) {
                continue;
            }

            if (!$isDirectory && ++$files > $fileLimit) {
                throw new InvalidArgumentException(esc_html(sprintf(
                    /* translators: %d: Maximum number of files allowed in one ZIP import. */
                    _n('The ZIP archive can contain at most %d file.', 'The ZIP archive can contain at most %d files.', $fileLimit, 'foldsnap'),
                    $fileLimit
                )));
            }
            $filename  = $isDirectory ? null : array_pop($segments);
            $directory = '';
            foreach ($segments as $segment) {
                $directory              .= '/' . $segment;
                $directories[$directory] = true;
            }
            if (count($segments) > self::MAX_DEPTH || count($directories) > self::MAX_FOLDERS) {
                throw new InvalidArgumentException(esc_html__('The ZIP archive contains too many folders or levels of nesting.', 'foldsnap'));
            }
            $entries[] = [
                'name'     => $name,
                'filename' => $filename,
                'folders'  => $segments,
                'size'     => $stat['size'],
                'crc'      => $stat['crc'],
            ];
        }

        if ([] === $entries) {
            throw new InvalidArgumentException(esc_html__('The ZIP archive contains no files or folders to import.', 'foldsnap'));
        }
        return $entries;
    }

    /**
     * Unix ZIP attributes distinguish regular files and directories from links and special files.
     *
     * @param ZipArchive $archive     Open archive.
     * @param int        $index       Entry index.
     * @param bool       $isDirectory Whether its path ends in a directory separator.
     *
     * @return bool
     */
    private function isRegularEntry(ZipArchive $archive, int $index, bool $isDirectory): bool
    {
        $system = $attributes = 0;
        if (!$archive->getExternalAttributesIndex($index, $system, $attributes) || !is_int($attributes)) {
            return false;
        }
        if (ZipArchive::OPSYS_UNIX !== $system) {
            return true;
        }
        $type = ($attributes >> 16) & 0170000;
        return 0 === $type || ($isDirectory ? 0040000 : 0100000) === $type;
    }

    /**
     * Create each missing folder once and process each file through the media pipeline.
     *
     * @param ZipArchive         $archive  Open archive.
     * @param list<ArchiveEntry> $entries  Validated entries.
     * @param int                $folderId Destination term ID.
     *
     * @return array{imported:int,folders_created:int,skipped:list<string>,folder_ids:list<int>,changed_parent_ids:list<int>}
     */
    private function importEntries(ZipArchive $archive, array $entries, int $folderId): array
    {
        $imported      = $created = 0;
        $skipped       = $changedParents = [];
        $folderIds     = ['' => $folderId];
        $allowedMimes  = get_allowed_mime_types();
        $filesByFolder = [];
        $batchSize     = 0;

        foreach ($entries as $entry) {
            $filename = $entry['filename'];
            if (
                null !== $filename && (
                $entry['size'] < 1
                || !wp_check_filetype(sanitize_file_name($filename), $allowedMimes)['type']
                || (is_multisite() && !get_site_option('upload_space_check_disabled') && $entry['size'] > get_upload_space_available())
                )
            ) {
                $skipped[] = $entry['name'];
                continue;
            }

            try {
                $destination = $folderId;
                $directory   = '';
                foreach ($entry['folders'] as $segment) {
                    $directory .= '/' . $segment;
                    if (!isset($folderIds[$directory])) {
                        $resolved = $this->folders->findOrCreateByName($segment, $destination);
                        if ($resolved['created']) {
                            $changedParents[$destination] = true;
                            ++$created;
                        }
                        $folderIds[$directory] = $resolved['folder']->getId();
                    }
                    $destination = $folderIds[$directory];
                }

                if (null !== $filename) {
                    $attachmentId = $this->importFile($archive, $entry, $filename);
                    $filesByFolder[$destination][$attachmentId] = $entry['name'];
                    ++$batchSize;
                }
            } catch (Exception $error) {
                $skipped[] = $entry['name'];
            }

            if (self::ASSIGN_BATCH_SIZE === $batchSize) {
                $imported     += $this->assignImports($filesByFolder, $skipped);
                $filesByFolder = [];
                $batchSize     = 0;
            }
        }
        $imported += $this->assignImports($filesByFolder, $skipped);

        do_action('foldsnap_flush_attachment_counters');
        return [
            'imported'           => $imported,
            'folders_created'    => $created,
            'skipped'            => $skipped,
            'folder_ids'         => array_values(array_unique(array_merge([0], FolderTreeNavigator::ancestorIds($folderId), $folderIds))),
            'changed_parent_ids' => array_keys($changedParents),
        ];
    }

    /**
     * Assign each folder's batch together, retrying individually on failure.
     *
     * @param array<int,array<int,string>> $filesByFolder Folder IDs mapped to attachment IDs and entry names.
     * @param list<string>                 $skipped       Entry names to append assignment failures to.
     *
     * @return int Number of assigned attachments.
     */
    private function assignImports(array $filesByFolder, array &$skipped): int
    {
        $imported = 0;
        foreach ($filesByFolder as $destination => $files) {
            try {
                $this->assignments->assign($destination, array_keys($files));
                $imported += count($files);
            } catch (Exception) {
                foreach ($files as $attachmentId => $name) {
                    try {
                        $this->assignments->assign($destination, [$attachmentId]);
                        ++$imported;
                    } catch (Exception) {
                        wp_delete_attachment($attachmentId, true);
                        $skipped[] = $name;
                    }
                }
            }
        }
        return $imported;
    }

    /**
     * Stream one entry into a temporary filename that is independent of its archive path.
     *
     * @param ZipArchive   $archive  Open archive.
     * @param ArchiveEntry $entry    Validated file entry.
     * @param string       $filename Original name without directory parts.
     *
     * @return int Created attachment ID.
     */
    private function importFile(ZipArchive $archive, array $entry, string $filename): int
    {
        $path = wp_tempnam('foldsnap-zip-entry');
        if (false === $path) {
            throw new RuntimeException('Unable to create a temporary file for ZIP import.');
        }
        try {
            $source = $archive->getStream($entry['name']);
            if (false === $source) {
                throw new RuntimeException('Unable to read the ZIP entry.');
            }
            try {
                // WP_Filesystem cannot write a stream with a byte limit.
                $target = fopen($path, 'wb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
                if (false === $target) {
                    throw new RuntimeException('Unable to open the ZIP import temporary file.');
                }
                try {
                    $written = stream_copy_to_stream($source, $target, $entry['size'] + 1);
                } finally {
                    fclose($target); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                }
            } finally {
                fclose($source); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
            }
            if ($entry['size'] !== $written || sprintf('%08x', $entry['crc']) !== hash_file('crc32b', $path)) {
                throw new RuntimeException('The ZIP entry did not match its recorded size or checksum.');
            }

            return $this->uploads->sideload($path, $filename);
        } finally {
            if (is_file($path)) {
                wp_delete_file($path);
            }
        }
    }
}
