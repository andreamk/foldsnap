<?php

/**
 * Folder operations shared by Abilities and WP-CLI.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Integrations;

use FoldSnap\Core\Integrations\AbstractApiGroup;
use FoldSnap\Core\Integrations\ApiSchemas;
use FoldSnap\Utils\Sanitize;
use FoldSnap\Models\FolderModel;
use FoldSnap\Services\FolderArchiveService;
use FoldSnap\Services\FolderDeletionService;
use FoldSnap\Services\FolderRepository;
use FoldSnap\Services\Integrations\DownloadService;
use FoldSnap\Services\TaxonomyService;
use InvalidArgumentException;
use WP_Error;

/** @phpstan-import-type ApiCommand from AbstractApiGroup */
final class FolderApi extends AbstractApiGroup
{
    /**
     * Set up folder operations, deletion and archive delivery for integration callers.
     *
     * @param FolderRepository      $folders   Folder persistence.
     * @param FolderDeletionService $deletion  Recursive deletion.
     * @param FolderArchiveService  $archives  Archive generation.
     * @param DownloadService       $downloads Transfer handling.
     */
    public function __construct(
        private readonly FolderRepository $folders,
        private readonly FolderDeletionService $deletion,
        private readonly FolderArchiveService $archives,
        private readonly DownloadService $downloads
    ) {
    }

    /**
     * Identify the folder command group in the registry.
     *
     * @return string
     */
    public function getName(): string
    {
        return 'folder';
    }

    /**
     * Describe the inputs, outputs and permissions of the folder commands.
     *
     * @return array<string,ApiCommand>
     */
    public function getCommands(): array
    {
        $id      = ['folder_id' => ApiSchemas::id()];
        $realId  = ['folder_id' => ApiSchemas::id(1)];
        $text    = ['type' => 'string'];
        $folder  = ApiSchemas::folder();
        $info    = ApiSchemas::folder([
            'path'                  => [
                'type'  => 'array',
                'items' => ApiSchemas::breadcrumb(),
            ],
            'subfolder_count'       => ApiSchemas::id(),
            'total_subfolder_count' => ApiSchemas::id(),
        ]);
        $archive = $realId + [
            'mode'               => [
                'type'    => 'string',
                'enum'    => [
                    'originals',
                    'all',
                ],
                'default' => 'originals',
            ],
            'include_subfolders' => [
                'type'    => 'boolean',
                'default' => true,
            ],
        ];
        $summary = ApiSchemas::object([
            'file_count'    => ApiSchemas::id(),
            'total_size'    => ApiSchemas::id(),
            'skipped_count' => ApiSchemas::id(),
        ], ['file_count', 'total_size', 'skipped_count']);
        return [
            'info'             => [
                'method'      => 'info',
                'description' => __('Read folder metadata, path and direct and recursive statistics.', 'foldsnap'),
                'input'       => ApiSchemas::object($id, ['folder_id']),
                'output'      => $info,
                'positional'  => ['folder_id'],
                'readonly'    => true,
            ],
            'list'             => [
                'method'      => 'listFolders',
                'description' => __('List the direct child folders of a parent.', 'foldsnap'),
                'input'       => ApiSchemas::object(['parent_id' => ApiSchemas::id() + ['default' => 0]] + ApiSchemas::pagination()),
                'output'      => ApiSchemas::page($folder),
                'readonly'    => true,
            ],
            'search'           => [
                'method'      => 'search',
                'description' => __('Find folders by name and return their paths.', 'foldsnap'),
                'input'       => ApiSchemas::object([
                    'search'  => $text + ['minLength' => 1],
                    'orderby' => $text + [
                        'enum'    => [
                            'name',
                            'depth',
                        ],
                        'default' => 'name',
                    ],
                ] + ApiSchemas::pagination(50), ['search']),
                'output'      => ApiSchemas::page(ApiSchemas::object([
                    'folder' => $folder,
                    'path'   => [
                        'type'  => 'array',
                        'items' => ApiSchemas::breadcrumb(),
                    ],
                ], ['folder', 'path'])),
                'positional'  => ['search'],
                'readonly'    => true,
            ],
            'tree'             => [
                'method'      => 'tree',
                'description' => __('Read a bounded folder tree with parent IDs on each node.', 'foldsnap'),
                'input'       => ApiSchemas::object($id + [
                    'depth'     => [
                        'type'    => 'integer',
                        'minimum' => 1,
                        'maximum' => 100,
                        'default' => 3,
                    ],
                    'max_nodes' => [
                        'type'    => 'integer',
                        'minimum' => 1,
                        'maximum' => 1000,
                        'default' => 500,
                    ],
                ], ['folder_id']),
                'output'      => ApiSchemas::object([
                    'root'      => $folder,
                    'items'     => [
                        'type'  => 'array',
                        'items' => $folder,
                    ],
                    'truncated' => ['type' => 'boolean'],
                ], ['root', 'items', 'truncated']),
                'positional'  => ['folder_id'],
                'readonly'    => true,
            ],
            'create'           => [
                'method'      => 'create',
                'description' => __('Create a folder under the chosen parent.', 'foldsnap'),
                'input'       => ApiSchemas::object([
                    'name'      => $text + ['minLength' => 1],
                    'parent_id' => ApiSchemas::id() + ['default' => 0],
                    'color'     => $text + ['default' => ''],
                ], ['name']),
                'output'      => $folder,
                'positional'  => ['name'],
            ],
            'update'           => [
                'method'      => 'update',
                'description' => __('Change a folder name or color; omitted fields are preserved.', 'foldsnap'),
                'input'       => ApiSchemas::object($realId + ['name' => $text + ['minLength' => 1], 'color' => $text], ['folder_id']),
                'output'      => $folder,
                'positional'  => ['folder_id'],
            ],
            'move'             => [
                'method'      => 'move',
                'description' => __('Move a folder and its subtree under another parent; zero means the top level.', 'foldsnap'),
                'input'       => ApiSchemas::object($realId + ['parent_id' => ApiSchemas::id()], ['folder_id', 'parent_id']),
                'output'      => $folder,
                'positional'  => [
                    'folder_id',
                    'parent_id',
                ],
                'idempotent'  => true,
            ],
            'reorder'          => [
                'method'      => 'reorder',
                'description' => __('Place a folder before or after a sibling.', 'foldsnap'),
                'input'       => ApiSchemas::object($realId + [
                    'target_id' => ApiSchemas::id(1),
                    'position'  => $text + [
                        'enum'    => [
                            'before',
                            'after',
                        ],
                        'default' => 'before',
                    ],
                ], ['folder_id', 'target_id']),
                'output'      => $folder,
                'positional'  => [
                    'folder_id',
                    'target_id',
                ],
            ],
            'deletion-summary' => [
                'method'      => 'deletionSummary',
                'description' => __('Preview the descendant folder and media counts affected by deletion.', 'foldsnap'),
                'input'       => ApiSchemas::object($realId, ['folder_id']),
                'output'      => ApiSchemas::object(
                    [
                        'subfolder_count' => ApiSchemas::id(),
                        'media_count'     => ApiSchemas::id(),
                    ],
                    [
                        'subfolder_count',
                        'media_count',
                    ]
                ),
                'positional'  => ['folder_id'],
                'readonly'    => true,
            ],
            'delete'           => [
                'method'                 => 'delete',
                'description'            => __('Delete a folder subtree; preserve media in Root or permanently delete permitted media.', 'foldsnap'),
                'input'                  => ApiSchemas::object(
                    $realId + [
                        'media_action' => $text + [
                            'enum'    => [
                                'root',
                                'delete',
                            ],
                            'default' => 'root',
                        ],
                    ],
                    ['folder_id']
                ),
                'output'                 => ApiSchemas::object(['deleted_ids' => ['type' => 'array', 'items' => ApiSchemas::id(1)]], ['deleted_ids']),
                'positional'             => ['folder_id'],
                'destructive'            => true,
                'idempotent'             => true,
                'permission_description' => __(
                    'Requires edit_post for every affected attachment. Permanent deletion also requires delete_post for each file deleted.',
                    'foldsnap'
                ),
            ],
            'download-summary' => [
                'permission_description' => __('Only attachments the caller can read are included.', 'foldsnap'),
                'method'                 => 'downloadSummary',
                'description'            => __('Preview the readable files and bytes in a folder archive.', 'foldsnap'),
                'input'                  => ApiSchemas::object($archive, ['folder_id']),
                'output'                 => $summary,
                'positional'             => ['folder_id'],
                'readonly'               => true,
            ],
            'download'         => [
                'permission_description' => __('Only attachments the caller can read are included.', 'foldsnap'),
                'method'                 => 'download',
                'description'            => __('Build a folder ZIP and return a temporary authenticated download URL.', 'foldsnap'),
                'input'                  => ApiSchemas::object($archive, ['folder_id']),
                'cli_input'              => ApiSchemas::object($archive + ['output' => $text + ['minLength' => 1]], ['folder_id', 'output']),
                'output'                 => ApiSchemas::download(),
                'positional'             => ['folder_id'],
            ],
        ];
    }

    /**
     * Describe a folder and its position in the hierarchy.
     *
     * @param array<string,mixed> $input Input values.
     *
     * @return array<string,mixed>
     */
    public function info(array $input): array
    {
        $id     = Sanitize::toInt($input['folder_id'] ?? null);
        $folder = $this->requireFolder($id);
        $all    = get_terms(['taxonomy' => TaxonomyService::TAXONOMY_NAME, 'hide_empty' => false, 'child_of' => $id, 'fields' => 'ids']);
        if (is_wp_error($all)) {
            throw new InvalidArgumentException(esc_html($all->get_error_message()));
        }
        return $folder->toArray() + [
            'path'                  => $this->path($id),
            'subfolder_count'       => count($this->folders->getByParents([$id])[$id]),
            'total_subfolder_count' => count($all),
        ];
    }

    /**
     * Return one page of children under the selected parent.
     *
     * @param array<string,mixed> $input Input values.
     *
     * @return array<string,mixed>
     */
    public function listFolders(array $input): array
    {
        $parent = Sanitize::toInt($input['parent_id'] ?? null);
        $this->requireFolder($parent);
        $items = $this->folders->getByParents([$parent])[$parent];
        $page  = Sanitize::toInt($input['page'] ?? null);
        $limit = Sanitize::toInt($input['per_page'] ?? null);
        return [
            'items'       => array_map(static fn(FolderModel $folder): array => $folder->toArray(), array_slice($items, ($page - 1) * $limit, $limit)),
            'page'        => $page,
            'per_page'    => $limit,
            'total'       => count($items),
            'total_pages' => (int) ceil(count($items) / $limit),
        ];
    }

    /**
     * Find folders by name and return the requested page.
     *
     * @param array<string,mixed> $input Input values.
     *
     * @return array<string,mixed>
     */
    public function search(array $input): array
    {
        $page    = Sanitize::toInt($input['page'] ?? null);
        $limit   = min(100, Sanitize::toInt($input['per_page'] ?? null));
        $byDepth = 'depth' === Sanitize::str($input['orderby'] ?? null);
        $result  = $this->folders->search(Sanitize::str($input['search'] ?? null), $page, $limit, $byDepth);
        $root    = $this->folders->getById(FolderModel::ROOT_ID);
        return [
            'items'       => array_map(fn(FolderModel $folder): array => [
                'folder' => $folder->toArray(),
                'path'   => $this->path($folder->getId(), $root),
            ], $result['folders']),
            'page'        => $page,
            'per_page'    => $limit,
            'total'       => $result['total'],
            'total_pages' => $result['total_pages'],
        ];
    }

    /**
     * Traverse the selected subtree within the requested depth and node limits.
     *
     * @param array<string,mixed> $input Input values.
     *
     * @return array<string,mixed>
     */
    public function tree(array $input): array
    {
        $root      = $this->requireFolder(Sanitize::toInt($input['folder_id'] ?? null));
        $depth     = Sanitize::toInt($input['depth'] ?? null);
        $limit     = Sanitize::toInt($input['max_nodes'] ?? null);
        $queue     = [
            [
                $root->getId(),
                0,
            ],
        ];
        $items     = [];
        $truncated = false;
        for ($index = 0; $index < count($queue); ++$index) {
            [
                $parent,
                $level,
            ]         = $queue[$index];
            $children = $this->folders->getByParents([$parent])[$parent];
            foreach ($children as $folder) {
                if (count($items) >= $limit) {
                    $truncated = true;
                    break 2;
                }
                $items[] = $folder->toArray();
                if ($level + 1 < $depth) {
                    $queue[] = [
                        $folder->getId(),
                        $level + 1,
                    ];
                } elseif ($folder->hasChildren()) {
                    $truncated = true;
                }
            }
        }
        return [
            'root'      => $root->toArray(),
            'items'     => $items,
            'truncated' => $truncated,
        ];
    }

    /**
     * Create a folder under the requested parent.
     *
     * @param array<string,mixed> $input Input values.
     *
     * @return array<string,mixed>
     */
    public function create(array $input): array
    {
        return $this->folders->create(
            Sanitize::str($input['name'] ?? null),
            Sanitize::toInt($input['parent_id'] ?? null),
            Sanitize::str($input['color'] ?? null)
        )->toArray();
    }

    /**
     * Change a folder's name or color.
     *
     * @param array<string,mixed> $input Input values.
     *
     * @return array<string,mixed>
     */
    public function update(array $input): array
    {
        if (!isset($input['name']) && !isset($input['color'])) {
            throw new InvalidArgumentException(esc_html__('Pass a name or color to update.', 'foldsnap'));
        }
        return $this->folders->update(
            Sanitize::toInt($input['folder_id'] ?? null),
            isset($input['name']) ? Sanitize::str($input['name'] ?? null) : null,
            null,
            isset($input['color']) ? Sanitize::str($input['color'] ?? null) : null
        )->toArray();
    }

    /**
     * Move a folder to a different parent.
     *
     * @param array<string,mixed> $input Input values.
     *
     * @return array<string,mixed>
     */
    public function move(array $input): array
    {
        return $this->folders->update(Sanitize::toInt($input['folder_id'] ?? null), null, Sanitize::toInt($input['parent_id'] ?? null))->toArray();
    }

    /**
     * Position a folder relative to a sibling.
     *
     * @param array<string,mixed> $input Input values.
     *
     * @return array<string,mixed>
     */
    public function reorder(array $input): array
    {
        return $this->folders->reorder(
            Sanitize::toInt($input['folder_id'] ?? null),
            Sanitize::toInt($input['target_id'] ?? null),
            Sanitize::str($input['position'] ?? null)
        )->toArray();
    }

    /**
     * Preview the contents affected by folder deletion.
     *
     * @param array<string,mixed> $input Input values.
     *
     * @return array<string,mixed>
     */
    public function deletionSummary(array $input): array
    {
        return $this->deletion->getSummary(Sanitize::toInt($input['folder_id'] ?? null));
    }

    /**
     * Delete the selected subtree using the requested media policy.
     *
     * @param array<string,mixed> $input Input values.
     * @param bool                $cli   Trusted shell context.
     *
     * @return array<string,mixed>|WP_Error
     */
    public function delete(array $input, bool $cli = false): array|WP_Error
    {
        $id = Sanitize::toInt($input['folder_id'] ?? null);
        if (null === $this->folders->getById($id)) {
            return ['deleted_ids' => []];
        }
        $deleted = $this->deletion->delete($id, Sanitize::str($input['media_action'] ?? null), !$cli);
        return is_wp_error($deleted) ? $deleted : ['deleted_ids' => $deleted];
    }

    /**
     * Preview the files and bytes included in a folder archive.
     *
     * @param array<string,mixed> $input Input values.
     * @param bool                $cli   Trusted shell context.
     *
     * @return array<string,mixed>
     */
    public function downloadSummary(array $input, bool $cli = false): array
    {
        return $this->archives->getDownloadSummary(
            Sanitize::toInt($input['folder_id'] ?? null),
            Sanitize::str($input['mode'] ?? null),
            Sanitize::toBool($input['include_subfolders'] ?? null),
            !$cli
        );
    }

    /**
     * Prepare a folder archive for the requesting client.
     *
     * @param array<string,mixed> $input Input values.
     * @param bool                $cli   Trusted shell context.
     *
     * @return array<string,mixed>
     */
    public function download(array $input, bool $cli = false): array
    {
        $archive = $this->archives->createArchive(
            Sanitize::toInt($input['folder_id'] ?? null),
            Sanitize::str($input['mode'] ?? null),
            Sanitize::toBool($input['include_subfolders'] ?? null),
            !$cli
        );
        return $this->downloads->deliver(
            $archive['path'],
            $archive['download_name'],
            'application/zip',
            true,
            $cli ? Sanitize::str($input['output'] ?? null) : null,
            archiveMediaIds: $archive['media_ids']
        ) + [
            'file_count'    => $archive['file_count'],
            'skipped_count' => $archive['skipped_count'],
        ];
    }

    /**
     * Resolve the requested folder or report a missing ID.
     *
     * @param int $id Folder ID.
     *
     * @return FolderModel
     */
    private function requireFolder(int $id): FolderModel
    {
        return $this->folders->getById($id) ?? throw new InvalidArgumentException(esc_html__('Folder not found.', 'foldsnap'));
    }

    /**
     * Build the breadcrumb for the requested folder.
     *
     * @param int              $id   Folder ID.
     * @param FolderModel|null $root Root shared by a collection read.
     *
     * @return list<array{id:int,name:string,is_root:bool}>
     */
    private function path(int $id, ?FolderModel $root = null): array
    {
        return array_map(static fn(FolderModel $folder): array => [
            'id'      => $folder->getId(),
            'name'    => $folder->getName(),
            'is_root' => $folder->isRoot(),
        ], array_values($this->folders->getPath($id, $root)));
    }
}
