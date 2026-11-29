<?php

/**
 * Resolve stable source identities to existing or newly created FoldSnap folders.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Services\TpImport;

use FoldSnap\Services\FolderRepository;
use FoldSnap\Services\TaxonomyService;
use RuntimeException;
use WP_Term;

final class FolderResolver
{
    public const META_SOURCE = 'foldsnap_folder_import_source';

    /**
     * Use the folder repository to match imported folders to destinations.
     *
     * @param FolderRepository $folders Destination persistence and naming rules.
     */
    public function __construct(private readonly FolderRepository $folders)
    {
    }

    /**
     * Resolve identity first, then the normalized name under the resolved parent.
     *
     * @param string       $source   Stable adapter key.
     * @param SourceFolder $folder   Source folder.
     * @param int          $parentId Resolved destination parent.
     *
     * @return array{id:int,created:bool}
     */
    public function resolve(string $source, SourceFolder $folder, int $parentId): array
    {
        $identity = $source . ':' . $folder->id;
        // Stable provenance is intentionally queried by metadata, not by display name.
        $terms = get_terms([
            'taxonomy'   => TaxonomyService::TAXONOMY_NAME,
            'hide_empty' => false,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
            'meta_key'   => self::META_SOURCE,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
            'meta_value' => $identity,
            'number'     => 1,
        ]);
        if (is_wp_error($terms)) {
            throw new RuntimeException(esc_html__('Imported folder identities could not be read.', 'foldsnap'));
        }
        if (is_array($terms) && isset($terms[0]) && $terms[0] instanceof WP_Term) {
            return [
                'id'      => $terms[0]->term_id,
                'created' => false,
            ];
        }

        $destination   = $this->folders->findByName($folder->name, $parentId);
        $created       = null === $destination;
        $destination ??= $this->folders->create($folder->name, $parentId, '', $folder->position);
        $result        = add_term_meta($destination->getId(), self::META_SOURCE, $identity);
        if (false === $result || is_wp_error($result)) {
            throw new RuntimeException(esc_html__('The imported folder identity could not be saved. Retry the import.', 'foldsnap'));
        }
        return [
            'id'      => $destination->getId(),
            'created' => $created,
        ];
    }
}
