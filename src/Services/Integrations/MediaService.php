<?php

/**
 * Public media metadata and paginated folder contents.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Services\Integrations;

use FoldSnap\Services\AttachmentPermissions;
use FoldSnap\Models\FolderModel;
use FoldSnap\Services\AttachmentStorageService;
use FoldSnap\Services\FolderRepository;
use FoldSnap\Services\TaxonomyService;
use FoldSnap\Utils\Sanitize;
use InvalidArgumentException;
use WP_Post;
use WP_Query;

final class MediaService
{
    /**
     * Set up folder and file lookups for attachment queries.
     *
     * @param FolderRepository         $folders Folder queries.
     * @param AttachmentStorageService $storage Physical-file metadata.
     */
    public function __construct(private readonly FolderRepository $folders, private readonly AttachmentStorageService $storage)
    {
    }

    /**
     * Resolve an attachment, optionally requiring the current user to be able to read it.
     *
     * @param int  $id          Attachment ID.
     * @param bool $requireRead Check visibility for a user-facing ability.
     *
     * @return WP_Post
     */
    public function requireAttachment(int $id, bool $requireRead = false): WP_Post
    {
        $post = get_post($id);
        if (
            !$post instanceof WP_Post || 'attachment' !== $post->post_type || 'trash' === $post->post_status
            || ($requireRead && !AttachmentPermissions::canRead($id))
        ) {
            throw new InvalidArgumentException(esc_html__('Attachment not found.', 'foldsnap'));
        }
        return $post;
    }

    /**
     * Return an attachment snapshot with its folder and storage information.
     *
     * @param int $id Attachment ID.
     *
     * @return array<string,mixed>
     */
    public function info(int $id): array
    {
        $paths = [];
        return $this->buildInfo($id, $paths);
    }

    /**
     * Build the attachment snapshot, reusing folder paths within this read.
     *
     * @param int                                                      $id    Attachment ID.
     * @param array<int,array<array{id:int,name:string,is_root:bool}>> $paths Paths shared only within this read.
     * @param FolderModel|null                                         $root  Shared Root snapshot.
     *
     * @return array<string,mixed>
     */
    private function buildInfo(int $id, array &$paths, ?FolderModel $root = null): array
    {
        $post               = $this->requireAttachment($id);
        $snapshot           = $this->storage->getSnapshot($id);
        $terms              = wp_get_object_terms($id, TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']);
        $folderId           = is_array($terms) && isset($terms[0]) ? Sanitize::toInt($terms[0]) : 0;
        $paths[$folderId] ??= array_map(static fn(FolderModel $folder): array => [
            'id'      => $folder->getId(),
            'name'    => $folder->getName(),
            'is_root' => $folder->isRoot(),
        ], $this->folders->getPath($folderId, $root));
        $alt                = get_post_meta($id, '_wp_attachment_image_alt', true);
        $metadata           = wp_get_attachment_metadata($id);
        return [
            'id'              => $id,
            'title'           => $post->post_title,
            'alt'             => is_string($alt) ? $alt : '',
            'caption'         => $post->post_excerpt,
            'description'     => $post->post_content,
            'filename'        => wp_basename(get_attached_file($id) ?: ''),
            'mime_type'       => $post->post_mime_type,
            'date'            => $post->post_date,
            'url'             => wp_get_attachment_url($id) ?: '',
            'thumbnail_url'   => wp_get_attachment_image_url($id, 'thumbnail') ?: '',
            'folder_id'       => $folderId,
            'path'            => $paths[$folderId],
            'file_size'       => $snapshot['original_size'],
            'disk_file_count' => $snapshot['disk_file_count'],
            'disk_size'       => $snapshot['disk_size'],
            'width'           => is_array($metadata) ? Sanitize::toInt($metadata['width'] ?? 0) : 0,
            'height'          => is_array($metadata) ? Sanitize::toInt($metadata['height'] ?? 0) : 0,
            'files'           => array_map(static fn(array $file): array => [
                'key'      => $file['key'],
                'filename' => $file['filename'],
                'size'     => $file['size'],
                'width'    => $file['width'],
                'height'   => $file['height'],
                'exists'   => $file['exists'],
            ], $snapshot['files']),
        ];
    }

    /**
     * Query a page of attachments matching the supplied folder and filters.
     *
     * @param int|null $folderId  Null for all media, zero for unassigned media.
     * @param bool     $recursive Include descendant folders.
     * @param string   $search    Search text.
     * @param string   $mime      MIME filter.
     * @param int      $page      Page number.
     * @param int      $limit     Page size.
     * @param bool     $cli       Trusted shell context.
     *
     * @return array<string,mixed>
     */
    public function listing(?int $folderId, bool $recursive, string $search, string $mime, int $page, int $limit, bool $cli): array
    {
        $args = [
            'post_type'      => 'attachment',
            'post_status'    => 'inherit',
            'posts_per_page' => $limit,
            'paged'          => $page,
            's'              => $search,
            'post_mime_type' => $mime,
            'orderby'        => [
                'date' => 'DESC',
                'ID'   => 'DESC',
            ],
        ];
        if (null !== $folderId) {
            if (null === $this->folders->getById($folderId)) {
                throw new InvalidArgumentException(esc_html__('Folder not found.', 'foldsnap'));
            }
            if (!$recursive || $folderId > 0) {
                $taxQuery = TaxonomyService::buildFolderTaxQuery($folderId);
                if ($recursive && isset($taxQuery[0]) && is_array($taxQuery[0])) {
                    $taxQuery[0]['include_children'] = true;
                }
                // Taxonomy filtering is the plugin's folder storage contract.
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
                $args['tax_query'] = $taxQuery;
            }
        }
        $query = new WP_Query($args);
        $items = [];
        $paths = [];
        $root  = null;
        /** @var int[] $ids */
        $ids     = array_column($query->posts ?? [], 'ID');
        $visible = $cli ? $ids : array_filter($ids, AttachmentPermissions::canRead(...));
        foreach ($visible as $id) {
            $root  ??= $this->folders->getById(FolderModel::ROOT_ID);
            $items[] = $this->buildInfo($id, $paths, $root);
        }
        return [
            'items'       => $items,
            'page'        => $page,
            'per_page'    => $limit,
            'total'       => $query->found_posts,
            'total_pages' => $query->max_num_pages,
        ];
    }

    /**
     * Resolve a readable file from the attachment's storage manifest.
     *
     * @param int    $id  Attachment ID.
     * @param string $key File key from the public media info.
     *
     * @return array{path:string,filename:string,mime_type:string}
     */
    public function file(int $id, string $key): array
    {
        $post = $this->requireAttachment($id);
        foreach ($this->storage->getSnapshot($id)['files'] as $file) {
            if ($file['key'] === $key && $file['exists'] && is_readable($file['path'])) {
                $type = wp_check_filetype($file['filename']);
                return [
                    'path'      => $file['path'],
                    'filename'  => $file['filename'],
                    'mime_type' => $type['type'] ?: $post->post_mime_type,
                ];
            }
        }
        throw new InvalidArgumentException(esc_html__('This attachment file is unavailable locally.', 'foldsnap'));
    }
}
