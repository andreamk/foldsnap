<?php

/**
 * Recursive folder deletion with an explicit media policy.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Services;

use FoldSnap\Models\FolderModel;
use InvalidArgumentException;

final class FolderDeletionService
{
    /**
     * @param FolderRepository $repository Folder persistence.
     */
    public function __construct(
        private readonly FolderRepository $repository
    ) {
    }

    /**
     * Count the complete subtree using the same scope as deletion.
     *
     * @param int $folderId Real folder ID.
     *
     * @return array{subfolder_count:int,media_count:int}
     */
    public function getSummary(int $folderId): array
    {
        $contents = $this->getContents($folderId);
        return [
            'subfolder_count' => count($contents['folders']) - 1,
            'media_count'     => count($contents['media_ids']),
        ];
    }

    /**
     * Delete the complete subtree, processing its media before any folder.
     *
     * @param int    $folderId         Real folder ID.
     * @param string $mediaAction      root or delete.
     * @param bool   $checkPermissions Check individual media permissions; false only for trusted CLI calls.
     *
     * @return int[] Deleted folder IDs, deepest first.
     */
    public function delete(int $folderId, string $mediaAction, bool $checkPermissions = true): array
    {
        if (! in_array($mediaAction, ['root', 'delete'], true)) {
            throw new InvalidArgumentException(esc_html__('Choose how to handle the media files.', 'foldsnap'));
        }
        $contents = $this->getContents($folderId);

        if ('delete' === $mediaAction) {
            foreach ($contents['media_ids'] as $mediaId) {
                if (!$checkPermissions || current_user_can('delete_post', $mediaId)) {
                    wp_delete_attachment($mediaId, true);
                }
            }
            // Apply queued deltas while the original ancestor chains still exist.
            do_action('foldsnap_flush_attachment_counters');
        }

        $deletedIds = [];
        // Removing leaves first avoids WordPress promoting surviving children.
        // Each removal releases its media to Root and adjusts the ancestor totals.
        foreach (array_reverse($contents['folders']) as $folder) {
            if (! $this->repository->delete($folder->getId())) {
                throw new InvalidArgumentException(esc_html__(
                    'Some folders could not be deleted. Reload the Media Library before trying again.',
                    'foldsnap'
                ));
            }
            $deletedIds[] = $folder->getId();
        }
        return $deletedIds;
    }

    /**
     * Load all descendants in parent-first order and their direct media.
     *
     * @param int $folderId Real folder ID.
     *
     * @return array{folders:list<FolderModel>,media_ids:list<int>}
     */
    private function getContents(int $folderId): array
    {
        $folder = $this->repository->getById($folderId);
        if ($folderId <= 0 || null === $folder) {
            throw new InvalidArgumentException(esc_html__('Select an existing folder to delete.', 'foldsnap'));
        }
        $descendants = $this->repository->getDescendants($folderId);
        $children    = [];
        foreach ($descendants as $descendant) {
            $children[$descendant->getParentId()][] = $descendant;
        }
        $folders = [$folder];
        for ($index = 0; $index < count($folders); ++$index) {
            foreach ($children[$folders[$index]->getId()] ?? [] as $child) {
                $folders[] = $child;
            }
        }
        $folderIds     = array_map(static fn (FolderModel $item): int => $item->getId(), $folders);
        $mediaByFolder = Database::getAttachmentIdsByFolderIds($folderIds, TaxonomyService::TAXONOMY_NAME);
        $mediaIds      = [];
        foreach ($mediaByFolder as $ids) {
            $mediaIds = array_merge($mediaIds, $ids);
        }
        return [
            'folders'   => $folders,
            'media_ids' => array_values(array_unique($mediaIds)),
        ];
    }
}
