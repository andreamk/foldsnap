<?php

/**
 * Read Premio Folders media taxonomy even when it is not registered.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\TpSupport\Folders;

use FoldSnap\Core\TpSupport\AbstractTpImportAdapter;
use FoldSnap\Services\TpImport\SourceFolder;
use FoldSnap\Utils\Sanitize;
use wpdb;

final class FoldersImportAdapter extends AbstractTpImportAdapter
{
    private const TAXONOMY = 'media_folder';

    /**
     * Return the import source key for Folders.
     *
     * @return string
     */
    public function getKey(): string
    {
        return 'folders';
    }

    /**
     * Return the name shown for Folders in the import settings.
     *
     * @return string
     */
    public function getLabel(): string
    {
        return 'Folders';
    }

    /**
     * Identify the database columns needed to read Folders folders and assignments.
     *
     * @return array<string,list<string>>
     */
    protected function getRequiredColumns(): array
    {
        /** @var wpdb $wpdb */
        global $wpdb;
        return [
            $wpdb->terms              => [
                'term_id',
                'name',
            ],
            $wpdb->term_taxonomy      => [
                'term_id',
                'term_taxonomy_id',
                'taxonomy',
                'parent',
            ],
            $wpdb->term_relationships => [
                'object_id',
                'term_taxonomy_id',
            ],
            $wpdb->termmeta           => [
                'term_id',
                'meta_key',
                'meta_value',
            ],
        ];
    }

    /**
     * Core tables alone do not identify a Folders source.
     *
     * @return bool
     */
    public function isAvailable(): bool
    {
        /** @var wpdb $wpdb */
        global $wpdb;
        return parent::isAvailable() && [] !== $this->readRows(
            'SELECT term_id FROM %i WHERE taxonomy = %s LIMIT 1',
            $wpdb->term_taxonomy,
            self::TAXONOMY
        );
    }

    /**
     * Read the folder hierarchy from Folders.
     *
     * @return iterable<SourceFolder>
     */
    public function getFolders(): iterable
    {
        /** @var wpdb $wpdb */
        global $wpdb;
        $rows = $this->readRows(
            'SELECT t.term_id AS id, t.name, tt.parent FROM %i AS t INNER JOIN %i AS tt ON tt.term_id = t.term_id
             WHERE tt.taxonomy = %s ORDER BY t.term_id',
            $wpdb->terms,
            $wpdb->term_taxonomy,
            self::TAXONOMY
        );
        update_termmeta_cache(array_map(static fn(array $row): int => Sanitize::toInt($row['id']), $rows));
        foreach ($rows as $row) {
            $id = Sanitize::toInt($row['id']);
            yield new SourceFolder(
                $id,
                Sanitize::toInt($row['parent']),
                wp_specialchars_decode(Sanitize::str($row['name']), ENT_QUOTES),
                Sanitize::toInt(get_term_meta($id, 'wcp_custom_order', true))
            );
        }
    }

    /**
     * Read the next page of attachment IDs assigned to a Folders folder.
     *
     * @param int $sourceFolderId Source term ID, not term-taxonomy ID.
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
            'SELECT DISTINCT tr.object_id AS id FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
             WHERE tt.taxonomy = %s AND tt.term_id = %d AND tr.object_id > %d ORDER BY tr.object_id LIMIT %d',
            $wpdb->term_relationships,
            $wpdb->term_taxonomy,
            self::TAXONOMY,
            $sourceFolderId,
            $afterId,
            max(1, min(200, $limit))
        );
    }
}
