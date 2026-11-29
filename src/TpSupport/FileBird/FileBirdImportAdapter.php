<?php

/**
 * Read FileBird's custom folder and relationship tables.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\TpSupport\FileBird;

use FoldSnap\Core\TpSupport\AbstractTpImportAdapter;
use FoldSnap\Services\TpImport\SourceFolder;
use FoldSnap\Utils\Sanitize;
use wpdb;

final class FileBirdImportAdapter extends AbstractTpImportAdapter
{
    /**
     * Return the import source key for FileBird.
     *
     * @return string
     */
    public function getKey(): string
    {
        return 'filebird';
    }

    /**
     * Return the name shown for FileBird in the import settings.
     *
     * @return string
     */
    public function getLabel(): string
    {
        return 'FileBird';
    }

    /**
     * Describe how per-user folders affect the import.
     *
     * @return string
     */
    public function getImportNotes(): string
    {
        return __('FileBird imports the shared tree, or your own tree when per-user folders are enabled.', 'foldsnap');
    }

    /**
     * Identify the database columns needed to read FileBird folders and assignments.
     *
     * @return array<string,list<string>>
     */
    protected function getRequiredColumns(): array
    {
        /** @var wpdb $wpdb */
        global $wpdb;
        return [
            $wpdb->prefix . 'fbv'                   => [
                'id',
                'name',
                'parent',
                'ord',
                'created_by',
            ],
            $wpdb->prefix . 'fbv_attachment_folder' => [
                'folder_id',
                'attachment_id',
            ],
        ];
    }

    /**
     * Preserve FileBird's shared/current-user tree selection without its hooks.
     *
     * @return iterable<SourceFolder>
     */
    public function getFolders(): iterable
    {
        /** @var wpdb $wpdb */
        global $wpdb;
        $owner = '1' === get_option('njt_fbv_folder_per_user', '0') ? get_current_user_id() : 0;
        $rows  = $this->readRows(
            'SELECT id, name, parent, ord FROM %i WHERE created_by = %d ORDER BY ord, id',
            $wpdb->prefix . 'fbv',
            $owner
        );
        foreach ($rows as $row) {
            yield new SourceFolder(
                Sanitize::toInt($row['id']),
                Sanitize::toInt($row['parent']),
                Sanitize::str($row['name']),
                Sanitize::toInt($row['ord'])
            );
        }
    }

    /**
     * Read the next page of attachment IDs assigned to a FileBird folder.
     *
     * @param int $sourceFolderId Source folder identity.
     * @param int $afterId        Exclusive attachment ID cursor.
     * @param int $limit          Maximum page size.
     *
     * @return list<int>
     */
    public function getAttachmentIds(int $sourceFolderId, int $afterId, int $limit): array
    {
        /** @var wpdb $wpdb */
        global $wpdb;
        return $this->readIds(
            'SELECT DISTINCT attachment_id AS id FROM %i WHERE folder_id = %d AND attachment_id > %d ORDER BY attachment_id LIMIT %d',
            $wpdb->prefix . 'fbv_attachment_folder',
            $sourceFolderId,
            $afterId,
            max(1, min(200, $limit))
        );
    }
}
