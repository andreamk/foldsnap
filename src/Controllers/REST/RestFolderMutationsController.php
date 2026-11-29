<?php

/**
 * REST controller for folder write operations.
 *
 * Owns create / update / delete on folders plus media assignment, returning
 * a uniform mutation envelope. Registers its routes through the shared REST lifecycle.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Controllers\REST;

use FoldSnap\Services\AttachmentPermissions;
use FoldSnap\Core\Controllers\AbstractRestController;
use FoldSnap\Models\FolderModel;
use FoldSnap\Services\FolderCounterService;
use FoldSnap\Services\FolderDeletionService;
use FoldSnap\Services\FolderRepository;
use FoldSnap\Services\MediaFolderAssignmentService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * @phpstan-import-type FolderArray from FolderModel
 *
 * @phpstan-type MutationEnvelope array{
 *     folder: FolderArray,
 *     paths: array<array<FolderArray>>,
 *     affected_parents: array<int, array{id: int, has_children: bool}>,
 *     root: FolderArray|null
 * }
 */
final class RestFolderMutationsController extends AbstractRestController
{
    use TraitRestRequestUtils;
    use TraitRestFolderPresenter;

    private FolderRepository $repository;
    private MediaFolderAssignmentService $assignments;

    /**
     * Initialize folder mutation dependencies.
     */
    protected function __construct()
    {
        $counters          = new FolderCounterService();
        $this->repository  = new FolderRepository($counters);
        $this->assignments = new MediaFolderAssignmentService($this->repository, $counters);
    }

    /**
     * Register folder mutation routes.
     *
     * @return void
     */
    public function registerRoutes(): void
    {
        register_rest_route(
            self::REST_NAMESPACE,
            '/folders',
            [
                [
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => [
                        $this,
                        'createFolder',
                    ],
                    'permission_callback' => [
                        $this,
                        'checkPermission',
                    ],
                    'args'                => [
                        'name'      => [
                            'required'          => true,
                            'type'              => 'string',
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                        'parent_id' => [
                            'type'              => 'integer',
                            'default'           => 0,
                            'sanitize_callback' => 'absint',
                        ],
                        'color'     => [
                            'type'              => 'string',
                            'default'           => '',
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                        'position'  => [
                            'type'              => 'integer',
                            'default'           => 0,
                            'sanitize_callback' => 'absint',
                        ],
                    ],
                ],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/folders/(?P<id>\d+)',
            [
                [
                    'methods'             => WP_REST_Server::EDITABLE,
                    'callback'            => [
                        $this,
                        'updateFolder',
                    ],
                    'permission_callback' => [
                        $this,
                        'checkPermission',
                    ],
                    'args'                => [
                        'id'        => [
                            'required'          => true,
                            'type'              => 'integer',
                            'sanitize_callback' => 'absint',
                        ],
                        'name'      => [
                            'type'              => 'string',
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                        'parent_id' => [
                            'type'              => 'integer',
                            'sanitize_callback' => 'absint',
                        ],
                        'color'     => [
                            'type'              => 'string',
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                        'position'  => [
                            'type'              => 'integer',
                            'sanitize_callback' => 'absint',
                        ],
                    ],
                ],
                [
                    'methods'             => WP_REST_Server::DELETABLE,
                    'callback'            => [
                        $this,
                        'deleteFolder',
                    ],
                    'permission_callback' => [
                        $this,
                        'checkPermission',
                    ],
                    'args'                => [
                        'media_action' => [
                            'type'    => 'string',
                            'enum'    => [
                                'root',
                                'delete',
                            ],
                            'default' => 'root',
                        ],
                        'id'           => [
                            'required'          => true,
                            'type'              => 'integer',
                            'sanitize_callback' => 'absint',
                        ],
                    ],
                ],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/folders/(?P<id>\d+)/order',
            [
                'methods'             => WP_REST_Server::EDITABLE,
                'callback'            => [
                    $this,
                    'reorderFolder',
                ],
                'permission_callback' => [
                    $this,
                    'checkPermission',
                ],
                'args'                => [
                    'id'        => [
                        'required'          => true,
                        'type'              => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                    'position'  => [
                        'type'    => 'string',
                        'enum'    => [
                            'before',
                            'after',
                        ],
                        'default' => 'before',
                    ],
                    'target_id' => [
                        'required'          => true,
                        'type'              => 'integer',
                        'sanitize_callback' => 'absint',
                    ],
                ],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/folders/(?P<id>\d+)/media',
            [
                [
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => [
                        $this,
                        'assignMedia',
                    ],
                    'permission_callback' => [
                        $this,
                        'checkMediaPermission',
                    ],
                    'args'                => [
                        'id'        => [
                            'required'          => true,
                            'type'              => 'integer',
                            'sanitize_callback' => 'absint',
                        ],
                        'media_ids' => [
                            'required' => true,
                            'type'     => 'array',
                            'items'    => ['type' => 'integer'],
                        ],
                    ],
                ],
                [
                    'methods'             => WP_REST_Server::DELETABLE,
                    'callback'            => [
                        $this,
                        'removeMedia',
                    ],
                    'permission_callback' => [
                        $this,
                        'checkMediaPermission',
                    ],
                    'args'                => [
                        'id'        => [
                            'required'          => true,
                            'type'              => 'integer',
                            'sanitize_callback' => 'absint',
                        ],
                        'media_ids' => [
                            'required' => true,
                            'type'     => 'array',
                            'items'    => ['type' => 'integer'],
                        ],
                    ],
                ],
            ]
        );
    }

    /**
     * Require upload permission for folder mutations.
     *
     * @return bool
     */
    public function checkPermission(): bool
    {
        return current_user_can('upload_files');
    }

    /**
     * Authorize the entire batch before changing any folder assignment.
     *
     * @param WP_REST_Request $request REST request.
     *
     * @return bool
     */
    public function checkMediaPermission(WP_REST_Request $request): bool
    {
        return $this->checkPermission() && AttachmentPermissions::canEdit($this->parseMediaIds($request));
    }

    /**
     * POST /foldsnap/v1/folders
     *
     * @param WP_REST_Request $request REST request object
     *
     * @return WP_REST_Response|WP_Error
     */
    public function createFolder(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        /** @var string */
        $name = $request['name'];
        /** @var int */
        $parentId = $request['parent_id'];
        /** @var string */
        $color = $request['color'];
        /** @var int */
        $position = $request['position'];

        if ('' === $name) {
            return new WP_Error('missing_name', __('Folder name is required.', 'foldsnap'), ['status' => 400]);
        }

        return $this->handleRestRequest(function () use ($name, $parentId, $color, $position): WP_REST_Response {
            $folder = $this->repository->create($name, $parentId, $color, $position);

            return new WP_REST_Response(
                $this->buildMutationResponse($folder, [$parentId]),
                201
            );
        });
    }

    /**
     * PUT /foldsnap/v1/folders/{id}
     *
     * @param WP_REST_Request $request REST request object
     *
     * @return WP_REST_Response|WP_Error
     */
    public function updateFolder(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        /** @var int */
        $id = $request['id'];
        /** @var ?string */
        $name = $request['name'] ?? null;
        /** @var ?string */
        $color = $request['color'] ?? null;
        /** @var ?int */
        $parentId = $request['parent_id'] ?? null;
        /** @var ?int */
        $position = $request['position'] ?? null;

        return $this->handleRestRequest(function () use ($id, $name, $parentId, $color, $position): WP_REST_Response {
            $before      = $this->repository->getById($id);
            $oldParentId = $before?->getParentId();

            $folder = $this->repository->update($id, $name, $parentId, $color, $position);

            $affectedParents    = [$folder->getParentId()];
            $extraPathFolderIds = [];
            if (null !== $oldParentId && $oldParentId !== $folder->getParentId()) {
                $affectedParents[] = $oldParentId;
                // Reparent: include the old parent's ancestor chain in `paths`
                // so the client refreshes counts/sizes upstream of the source.
                $extraPathFolderIds[] = $oldParentId;
            }

            return new WP_REST_Response(
                $this->buildMutationResponse($folder, $affectedParents, $extraPathFolderIds),
                200
            );
        });
    }

    /**
     * PUT /foldsnap/v1/folders/{id}/order
     *
     * @param WP_REST_Request $request REST request object.
     *
     * @return WP_REST_Response|WP_Error
     */
    public function reorderFolder(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        /** @var int */
        $id = $request['id'];
        /** @var int */
        $targetId    = $request['target_id'];
        $rawPosition = $request['position'];
        $position    = is_string($rawPosition) ? $rawPosition : 'before';

        return $this->handleRestRequest(function () use ($id, $targetId, $position): WP_REST_Response {
            $folder = $this->repository->reorder($id, $targetId, $position);

            return new WP_REST_Response(
                $this->buildMutationResponse($folder, [$folder->getParentId()]),
                200
            );
        });
    }

    /**
     * DELETE /foldsnap/v1/folders/{id}
     *
     * @param WP_REST_Request $request REST request object
     *
     * @return WP_REST_Response|WP_Error
     */
    public function deleteFolder(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        /** @var int */
        $id = $request['id'];

        $rawAction   = $request['media_action'];
        $mediaAction = is_string($rawAction) ? $rawAction : 'root';

        return $this->handleRestRequest(function () use ($id, $mediaAction): WP_REST_Response|WP_Error {
            $before      = $this->repository->getById($id);
            $oldParentId = $before?->getParentId() ?? 0;

            $deletedIds = (new FolderDeletionService($this->repository))->delete($id, $mediaAction);
            if (is_wp_error($deletedIds)) {
                return $deletedIds;
            }

            $rootFolder = $this->repository->getById(FolderModel::ROOT_ID);

            return new WP_REST_Response(
                [
                    'deleted'          => true,
                    'deleted_ids'      => $deletedIds,
                    'id'               => $id,
                    'paths'            => [$this->decorateFolders($this->repository->getPath($oldParentId))],
                    'affected_parents' => $this->buildAffectedParents([$oldParentId]),
                    'root'             => null !== $rootFolder
                        ? $this->decorateFolders([$rootFolder])[0]
                        : null,
                ],
                200
            );
        });
    }

    /**
     * POST /foldsnap/v1/folders/{id}/media
     *
     * @param WP_REST_Request $request REST request object
     *
     * @return WP_REST_Response|WP_Error
     */
    public function assignMedia(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        /** @var int */
        $folderId = $request['id'];
        $mediaIds = $this->parseMediaIds($request);

        if (empty($mediaIds)) {
            return new WP_Error(
                'missing_media_ids',
                __('media_ids is required and must be a non-empty array.', 'foldsnap'),
                ['status' => 400]
            );
        }

        return $this->handleRestRequest(function () use ($folderId, $mediaIds): WP_REST_Response {
            $previousFolderIds = $this->assignments->assign($folderId, $mediaIds);

            $folder = $this->repository->getById($folderId);
            if (null === $folder) {
                return new WP_REST_Response(['assigned' => true], 200);
            }

            $affectedParents = array_merge([$folder->getParentId()], $previousFolderIds);

            return new WP_REST_Response(
                array_merge(
                    ['assigned' => true],
                    $this->buildMutationResponse($folder, $affectedParents, $previousFolderIds)
                ),
                200
            );
        });
    }

    /**
     * DELETE /foldsnap/v1/folders/{id}/media
     *
     * @param WP_REST_Request $request REST request object
     *
     * @return WP_REST_Response|WP_Error
     */
    public function removeMedia(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        /** @var int */
        $folderId = $request['id'];
        $mediaIds = $this->parseMediaIds($request);

        if (empty($mediaIds)) {
            return new WP_Error(
                'missing_media_ids',
                __('media_ids is required and must be a non-empty array.', 'foldsnap'),
                ['status' => 400]
            );
        }

        return $this->handleRestRequest(function () use ($folderId, $mediaIds): WP_REST_Response {
            $this->assignments->remove($folderId, $mediaIds);

            $folder = $this->repository->getById($folderId);
            if (null === $folder) {
                return new WP_REST_Response(['removed' => true], 200);
            }

            return new WP_REST_Response(
                array_merge(
                    ['removed' => true],
                    $this->buildMutationResponse($folder, [$folder->getParentId()])
                ),
                200
            );
        });
    }

    /**
     * Build the unified mutation envelope.
     *
     * `paths` always starts with `$folder`'s ancestor chain; each ID in
     * `$extraPathFolderIds` gets its own chain appended. Chains for unknown
     * or deleted folder IDs are skipped silently.
     *
     * @param FolderModel $folder             The folder that was created/updated/touched.
     * @param int[]       $affectedParentIds  Parent IDs whose has_children may have changed.
     * @param int[]       $extraPathFolderIds Additional folder IDs whose ancestor chain
     *                                        should be included in `paths`.
     *
     * @return MutationEnvelope
     */
    private function buildMutationResponse(
        FolderModel $folder,
        array $affectedParentIds,
        array $extraPathFolderIds = []
    ): array {
        $folderArray = $this->decorateFolders([$folder])[0];

        $pathFolderIds = array_merge([$folder->getId()], $extraPathFolderIds);
        $pathFolderIds = array_values(array_unique(array_filter(
            $pathFolderIds,
            static fn (int $id): bool => $id > 0
        )));

        $paths = [];
        foreach ($pathFolderIds as $id) {
            $chain = $this->repository->getPath($id);
            if (! empty($chain)) {
                $paths[] = $this->decorateFolders($chain);
            }
        }

        $rootFolder = $this->repository->getById(FolderModel::ROOT_ID);

        return [
            'folder'           => $folderArray,
            'paths'            => $paths,
            'affected_parents' => $this->buildAffectedParents($affectedParentIds),
            'root'             => null !== $rootFolder
                ? $this->decorateFolders([$rootFolder])[0]
                : null,
        ];
    }
}
