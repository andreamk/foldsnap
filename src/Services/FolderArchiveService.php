<?php

/**
 * Recursive folder archive builder.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Services;

use FoldSnap\Models\FolderModel;
use InvalidArgumentException;
use Phar;
use PharData;
use RuntimeException;
use Throwable;
use ZipArchive;

/** @phpstan-type ArchiveEntries array{files:array<int,array{source:string,archive:string,size:int}>,skipped:int,media_ids:list<int>} */
final class FolderArchiveService
{
    public const MODE_ORIGINALS = 'originals';
    public const MODE_ALL       = 'all';
    private readonly AttachmentStorageService $storage;

    /**
     * Set up folder traversal and attachment file lookup for archives.
     *
     * @param FolderRepository              $repository Folder repository.
     * @param AttachmentStorageService|null $storage    Physical manifest service.
     */
    public function __construct(
        private readonly FolderRepository $repository,
        ?AttachmentStorageService $storage = null
    ) {
        $this->storage = $storage ?? new AttachmentStorageService();
    }

    /**
     * Build a recursive ZIP archive for one real folder.
     *
     * Empty folders are retained. Missing or unreadable attachment files are
     * skipped because an attachment can legitimately be offloaded remotely.
     *
     * @param int    $folderId          Folder term ID.
     * @param string $mode              originals or all physical files.
     * @param bool   $includeSubfolders Whether to include descendants.
     * @param bool   $checkPermissions  Check read_post except for trusted CLI calls.
     *
     * @return array{path:string, download_name:string, file_count:int, skipped_count:int, media_ids:list<int>}
     *
     * @throws InvalidArgumentException When the folder is Root or does not exist.
     * @throws RuntimeException When no ZIP implementation is available or archive creation fails.
     */
    public function createArchive(int $folderId, string $mode = self::MODE_ORIGINALS, bool $includeSubfolders = true, bool $checkPermissions = true): array
    {
        require_once ABSPATH . 'wp-admin/includes/file.php';

        $prepared = $this->prepareArchive($folderId, $mode, $includeSubfolders, $checkPermissions);
        $root     = $prepared['root'];
        $paths    = $prepared['paths'];
        $entries  = $prepared['entries'];

        $downloadBase = sanitize_file_name($root->getName());
        if ('' === $downloadBase) {
            $downloadBase = 'folder-' . $root->getId();
        }
        $downloadName = $downloadBase . ('all' === $mode ? '-all-files' : '-originals') . '.zip';
        $archivePath  = wp_tempnam($downloadName);
        if (! is_string($archivePath) || '' === $archivePath) {
            throw new RuntimeException('Unable to allocate a temporary archive file.');
        }

        try {
            if (class_exists(ZipArchive::class)) {
                $this->writeWithZipArchive($archivePath, $paths, $entries['files']);
            } elseif (class_exists(PharData::class)) {
                $this->writeWithPharData($archivePath, $paths, $entries['files']);
            } else {
                throw new RuntimeException('No ZIP implementation is available on this server.');
            }
        } catch (Throwable) {
            if (file_exists($archivePath)) {
                wp_delete_file($archivePath);
            }
            throw new RuntimeException('Unable to create the folder archive.');
        }

        return [
            'media_ids'     => $entries['media_ids'],
            'path'          => $archivePath,
            'download_name' => $downloadName,
            'file_count'    => count($entries['files']),
            'skipped_count' => $entries['skipped'],
        ];
    }

    /**
     * Preview the same readable files used to build the ZIP, without creating it.
     *
     * @param int    $folderId          Folder term ID.
     * @param string $mode              Archive content mode.
     * @param bool   $includeSubfolders Whether to include descendants.
     * @param bool   $checkPermissions  Check read_post except for trusted CLI calls.
     *
     * @return array{file_count:int, total_size:int, skipped_count:int}
     */
    public function getDownloadSummary(int $folderId, string $mode = self::MODE_ORIGINALS, bool $includeSubfolders = true, bool $checkPermissions = true): array
    {
        $prepared = $this->prepareArchive($folderId, $mode, $includeSubfolders, $checkPermissions);
        $entries  = $prepared['entries'];
        return [
            'file_count'    => count($entries['files']),
            'total_size'    => array_sum(array_column($entries['files'], 'size')),
            'skipped_count' => $entries['skipped'],
        ];
    }

    /**
     * Select the archive contents for both preview and download.
     *
     * @param int    $folderId          Folder term ID.
     * @param string $mode              Archive content mode.
     * @param bool   $includeSubfolders Whether to include descendants.
     * @param bool   $checkPermissions  Check read_post except for trusted CLI calls.
     *
     * @return array{root:FolderModel, paths:array<int,string>, entries:ArchiveEntries}
     */
    private function prepareArchive(int $folderId, string $mode, bool $includeSubfolders, bool $checkPermissions): array
    {
        if (! in_array($mode, [self::MODE_ORIGINALS, self::MODE_ALL], true)) {
            throw new InvalidArgumentException('Unknown folder archive mode.');
        }
        if ($folderId <= FolderModel::ROOT_ID) {
            throw new InvalidArgumentException('Root cannot be downloaded as a folder archive.');
        }

        $root = $this->repository->getById($folderId);
        if (null === $root || $root->isRoot()) {
            throw new InvalidArgumentException('Folder not found.');
        }

        $folders = $includeSubfolders ? array_merge([$root], $this->repository->getDescendants($folderId)) : [$root];
        $paths   = $this->buildFolderPaths($root, $folders);
        $media   = Database::getAttachmentIdsByFolderIds(array_keys($paths), TaxonomyService::TAXONOMY_NAME);
        if ($checkPermissions) {
            foreach ($media as $id => $attachments) {
                $media[$id] = array_filter($attachments, AttachmentPermissions::canRead(...));
            }
        }
        $entries = $this->buildFileEntries($paths, $media, $mode);

        return [
            'root'    => $root,
            'paths'   => $paths,
            'entries' => $entries,
        ];
    }

    /**
     * Build deterministic archive paths for the target and its descendants.
     *
     * @param FolderModel   $root    Archive root folder.
     * @param FolderModel[] $folders Root plus descendants.
     *
     * @return array<int, string> Folder ID to archive path.
     */
    private function buildFolderPaths(FolderModel $root, array $folders): array
    {
        /** @var array<int, FolderModel[]> $childrenByParent */
        $childrenByParent = [];
        foreach ($folders as $folder) {
            if ($folder->getId() === $root->getId()) {
                continue;
            }
            $childrenByParent[$folder->getParentId()][] = $folder;
        }

        foreach ($childrenByParent as &$children) {
            usort(
                $children,
                static function (FolderModel $left, FolderModel $right): int {
                    $position = $left->getPosition() <=> $right->getPosition();
                    return 0 !== $position
                        ? $position
                        : strcasecmp($left->getName(), $right->getName());
                }
            );
        }
        unset($children);

        /** @var array<int, string> $paths */
        $paths = [];
        /** @var array<string, bool> $usedPaths */
        $usedPaths = [];
        $this->appendFolderPath($root, '', $childrenByParent, $paths, $usedPaths);
        return $paths;
    }

    /**
     * Append one folder branch to the path map.
     *
     * @param FolderModel               $folder           Current folder.
     * @param string                    $parentPath       Parent archive path.
     * @param array<int, FolderModel[]> $childrenByParent Children map.
     * @param array<int, string>        $paths            Output path map.
     * @param array<string, bool>       $usedPaths        Case-insensitive used paths.
     *
     * @return void
     */
    private function appendFolderPath(
        FolderModel $folder,
        string $parentPath,
        array $childrenByParent,
        array &$paths,
        array &$usedPaths
    ): void {
        $segment  = $this->sanitizePathSegment($folder->getName(), 'folder-' . $folder->getId());
        $basePath = '' === $parentPath ? $segment : $parentPath . '/' . $segment;
        $path     = $basePath;
        $number   = 2;
        while (isset($usedPaths[mb_strtolower($path)])) {
            $path = $basePath . '-' . $number;
            ++$number;
        }
        $usedPaths[mb_strtolower($path)] = true;
        $paths[$folder->getId()]         = $path;

        foreach ($childrenByParent[$folder->getId()] ?? [] as $child) {
            $this->appendFolderPath($child, $path, $childrenByParent, $paths, $usedPaths);
        }
    }

    /**
     * Resolve local attachment files to unique paths inside the archive.
     *
     * @param array<int, string> $folderPaths   Folder archive paths.
     * @param array<int, int[]>  $mediaByFolder Attachment IDs by direct folder.
     * @param string             $mode          Archive mode.
     *
     * @return ArchiveEntries
     */
    private function buildFileEntries(array $folderPaths, array $mediaByFolder, string $mode): array
    {
        /** @var array<int, array{source:string, archive:string, size:int}> $files */
        $files    = [];
        $skipped  = 0;
        $included = [];
        /** @var array<string, bool> $usedPaths */
        $usedPaths = [];

        foreach ($folderPaths as $folderId => $folderPath) {
            foreach (array_chunk($mediaByFolder[$folderId] ?? [], 200) as $attachmentIds) {
                update_meta_cache('post', $attachmentIds);
                foreach ($attachmentIds as $attachmentId) {
                    $snapshot = $this->storage->getSnapshot($attachmentId);
                    $selected = self::MODE_ALL === $mode
                        ? $snapshot['files']
                        : (null === $snapshot['original'] ? [] : [$snapshot['original']]);
                    if (empty($selected)) {
                        ++$skipped;
                        continue;
                    }

                    foreach ($selected as $file) {
                        if (! $file['exists'] || ! is_file($file['path']) || ! is_readable($file['path'])) {
                            ++$skipped;
                            continue;
                        }
                        $filename                = $this->sanitizePathSegment(
                            $file['filename'],
                            'media-' . $attachmentId
                        );
                        $archive                 = $this->uniqueArchivePath($folderPath, $filename, $usedPaths);
                        $included[$attachmentId] = true;
                        $files[]                 = [
                            'source'  => $file['path'],
                            'archive' => $archive,
                            'size'    => $file['size'],
                        ];
                    }
                }
            }
        }

        return [
            'media_ids' => array_keys($included),
            'files'     => $files,
            'skipped'   => $skipped,
        ];
    }

    /**
     * Make a safe ZIP path segment.
     *
     * @param string $value    Source segment.
     * @param string $fallback Fallback segment.
     *
     * @return string
     */
    private function sanitizePathSegment(string $value, string $fallback): string
    {
        $segment = (string) preg_replace('/[\\x00-\\x1F\\x7F\\\\\/:*?"<>|]+/u', '-', trim($value));
        $segment = trim($segment, ". \t\n\r\0\x0B");
        return '' === $segment ? $fallback : $segment;
    }

    /**
     * Resolve duplicate filenames within one archive directory.
     *
     * @param string              $folderPath Folder archive path.
     * @param string              $filename   Sanitized filename.
     * @param array<string, bool> $usedPaths  Case-insensitive used-path set.
     *
     * @return string Unique archive path.
     */
    private function uniqueArchivePath(string $folderPath, string $filename, array &$usedPaths): string
    {
        $extension = pathinfo($filename, PATHINFO_EXTENSION);
        $stem      = pathinfo($filename, PATHINFO_FILENAME);
        $suffix    = '' === $extension ? '' : '.' . $extension;
        $candidate = $folderPath . '/' . $filename;
        $number    = 2;

        while (isset($usedPaths[mb_strtolower($candidate)])) {
            $candidate = $folderPath . '/' . $stem . '-' . $number . $suffix;
            ++$number;
        }

        $usedPaths[mb_strtolower($candidate)] = true;
        return $candidate;
    }

    /**
     * Write archive entries with ext-zip.
     *
     * @param string                                                     $path        Temporary archive path.
     * @param array<int, string>                                         $directories Directory paths.
     * @param array<int, array{source:string, archive:string, size:int}> $files       File entries.
     *
     * @return void
     */
    private function writeWithZipArchive(string $path, array $directories, array $files): void
    {
        $archive = new ZipArchive();
        $opened  = $archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        if (true !== $opened) {
            throw new RuntimeException('Unable to open the ZIP archive.');
        }

        foreach ($directories as $directory) {
            if (! $archive->addEmptyDir($directory)) {
                $archive->close();
                throw new RuntimeException('Unable to add a folder to the ZIP archive.');
            }
        }
        foreach ($files as $file) {
            if (! $archive->addFile($file['source'], $file['archive'])) {
                $archive->close();
                throw new RuntimeException('Unable to add a media file to the ZIP archive.');
            }
        }
        if (! $archive->close()) {
            throw new RuntimeException('Unable to finalize the ZIP archive.');
        }
    }

    /**
     * Write archive entries with the core Phar fallback.
     *
     * @param string                                                     $path        Temporary archive path.
     * @param array<int, string>                                         $directories Directory paths.
     * @param array<int, array{source:string, archive:string, size:int}> $files       File entries.
     *
     * @return void
     */
    private function writeWithPharData(string $path, array $directories, array $files): void
    {
        if (file_exists($path)) {
            wp_delete_file($path);
        }
        $archive = new PharData($path, 0, null, Phar::ZIP);
        foreach ($directories as $directory) {
            $archive->addEmptyDir($directory);
        }
        foreach ($files as $file) {
            $archive->addFile($file['source'], $file['archive']);
        }
        unset($archive);
    }
}
