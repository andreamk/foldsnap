<?php

/**
 * Read Real Media Library hierarchy and original attachment relationships.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\TpSupport\RealMediaLibrary;

use FoldSnap\Core\TpSupport\AbstractTpImportAdapter;
use FoldSnap\Services\TpImport\SourceFolder;
use FoldSnap\Utils\Sanitize;
use wpdb;

final class RealMediaLibraryImportAdapter extends AbstractTpImportAdapter
{
    /**
     * Return the import source key for Real Media Library.
     *
     * @return string
     */
    public function getKey(): string
    {
        return 'real-media-library';
    }

    /**
     * Return the name shown for Real Media Library in the import settings.
     *
     * @return string
     */
    public function getLabel(): string
    {
        return 'Real Media Library';
    }

    /**
     * Explain how shortcuts, collections and galleries are imported.
     *
     * @return string
     */
    public function getImportNotes(): string
    {
        return __('Shortcuts, which show the same file in additional folders, are not imported. Only original media assignments are imported.', 'foldsnap')
            . ' ' . __('Collections and galleries become ordinary folders.', 'foldsnap');
    }

    /**
     * Identify the database columns needed to read Real Media Library folders and assignments.
     *
     * @return array<string,list<string>>
     */
    protected function getRequiredColumns(): array
    {
        /** @var wpdb $wpdb */
        global $wpdb;
        return [
            $wpdb->prefix . 'realmedialibrary'       => [
                'id',
                'name',
                'parent',
                'ord',
            ],
            $wpdb->prefix . 'realmedialibrary_posts' => [
                'attachment',
                'fid',
                'isShortcut',
            ],
        ];
    }

    /**
     * Collections and galleries become ordinary folders, retaining their hierarchy.
     *
     * @return iterable<SourceFolder>
     */
    public function getFolders(): iterable
    {
        /** @var wpdb $wpdb */
        global $wpdb;
        $rows = $this->readRows('SELECT id, name, parent, ord FROM %i ORDER BY ord, id', $wpdb->prefix . 'realmedialibrary');
        foreach ($rows as $row) {
            $parent = Sanitize::toInt($row['parent']);
            yield new SourceFolder(
                Sanitize::toInt($row['id']),
                -1 === $parent ? 0 : $parent,
                Sanitize::str($row['name']),
                Sanitize::toInt($row['ord'])
            );
        }
    }

    /**
     * Shortcuts depend on Real Media Library and are not original media assignments.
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
            'SELECT DISTINCT attachment AS id FROM %i WHERE fid = %d AND isShortcut = 0 AND attachment > %d ORDER BY attachment LIMIT %d',
            $wpdb->prefix . 'realmedialibrary_posts',
            $sourceFolderId,
            $afterId,
            max(1, min(200, $limit))
        );
    }
}
