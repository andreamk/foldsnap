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
use WP_Error;

final class FolderDeletionService
{
    /**
     * Set up the folder operations needed for subtree deletion.
     *
     * @param FolderRepository $repository Folder persistence.
     */
    public function __construct(
        private readonly FolderRepository $repository
    ) {
    }

    /**
     * Count subfolders and attachments with stored status inherit in the subtree.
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
     * @return int[]|WP_Error Deleted folder IDs, deepest first, or a permission error.
     */
    public function delete(int $folderId, string $mediaAction, bool $checkPermissions = true): array|WP_Error
    {
        if (! in_array($mediaAction, ['root', 'delete'], true)) {
            throw new InvalidArgumentException(esc_html__('Choose how to handle the media files.', 'foldsnap'));
        }
        // Removing a folder also clears relationships of private and trashed attachments.
        $contents = $this->getContents($folderId, true);
        $ids      = $contents['media_ids'];
        if ($checkPermissions && !AttachmentPermissions::canEdit($ids)) {
            return new WP_Error(
                'foldsnap_permission_denied',
                __('You cannot edit one or more of the selected attachments.', 'foldsnap'),
                ['status' => 403]
            );
        }

        if ('delete' === $mediaAction) {
            // Preserve the normal media deletion scope; other statuses only lose the folder relationship.
            $activeIds = array_filter($ids, static fn (int $id): bool => 'inherit' === get_post_field('post_status', $id, 'raw'));
            $deleteIds = $checkPermissions ? array_filter($activeIds, AttachmentPermissions::canDelete(...)) : $activeIds;
            foreach ($deleteIds as $id) {
                wp_delete_attachment($id, true);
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
     * @param int  $folderId    Real folder ID.
     * @param bool $allStatuses Include every attachment affected by term deletion.
     *
     * @return array{folders:list<FolderModel>,media_ids:list<int>}
     */
    private function getContents(int $folderId, bool $allStatuses = false): array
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
        $mediaByFolder = Database::getAttachmentIdsByFolderIds($folderIds, TaxonomyService::TAXONOMY_NAME, $allStatuses);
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
