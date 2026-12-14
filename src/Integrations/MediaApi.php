<?php

/**
 * Media discovery, metadata, uploads, downloads and folder assignments.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Integrations;

use FoldSnap\Services\AttachmentPermissions;
use FoldSnap\Core\Integrations\AbstractApiGroup;
use FoldSnap\Core\Integrations\ApiSchemas;
use FoldSnap\Utils\Sanitize;
use FoldSnap\Services\FolderRepository;
use FoldSnap\Services\Integrations\DownloadService;
use FoldSnap\Services\Integrations\MediaService;
use FoldSnap\Services\Integrations\UploadService;
use FoldSnap\Services\MediaFolderAssignmentService;
use InvalidArgumentException;
use Throwable;
use WP_Error;

/** @phpstan-import-type ApiCommand from AbstractApiGroup */
final class MediaApi extends AbstractApiGroup
{
    /**
     * Set up attachment management, upload and download services for integration callers.
     *
     * @param FolderRepository             $folders     Folder persistence.
     * @param MediaFolderAssignmentService $assignments Folder membership.
     * @param MediaService                 $media       Attachment queries.
     * @param UploadService                $uploads     Upload pipeline.
     * @param DownloadService              $downloads   File transfers.
     */
    public function __construct(
        private readonly FolderRepository $folders,
        private readonly MediaFolderAssignmentService $assignments,
        private readonly MediaService $media,
        private readonly UploadService $uploads,
        private readonly DownloadService $downloads
    ) {
    }

    /**
     * Identify the media command group in the registry.
     *
     * @return string
     */
    public function getName(): string
    {
        return 'media';
    }

    /**
     * Describe the inputs, outputs and permissions of the media commands.
     *
     * @return array<string,ApiCommand>
     */
    public function getCommands(): array
    {
        $text     = ['type' => 'string'];
        $id       = ['media_id' => ApiSchemas::id(1)];
        $ids      = [
            'media_ids' => [
                'type'     => 'array',
                'minItems' => 1,
                'maxItems' => 200,
                'items'    => ApiSchemas::id(1),
            ],
        ];
        $metadata = [
            'title'       => $text,
            'alt'         => $text,
            'caption'     => $text,
            'description' => $text,
        ];
        $upload   = [
            'folder_id' => ApiSchemas::id() + [
                'default'     => 0,
                'description' => __('Destination folder ID. Zero leaves the media unassigned in Root.', 'foldsnap'),
            ],
        ] + $metadata;
        $download = $id + ['file_key' => $text + ['default' => 'original']];
        return [
            'list'     => [
                'method'                 => 'listMedia',
                'description'            => __('List media globally or in a folder, optionally including descendants.', 'foldsnap'),
                'input'                  => ApiSchemas::object([
                    'folder_id'          => ApiSchemas::id() + [
                        'description' => __(
                            'Omit for the entire library. Zero selects unassigned media in Root. A positive ID selects one folder.',
                            'foldsnap'
                        ),
                    ],
                    'include_subfolders' => [
                        'type'        => 'boolean',
                        'default'     => false,
                        'description' => __('Include descendants. With folder_id=0, include all media. Ignored when folder_id is omitted.', 'foldsnap'),
                    ],
                    'search'             => $text + ['default' => ''],
                    'mime_type'          => $text + ['default' => ''],
                ] + ApiSchemas::pagination(40)),
                'output'                 => ApiSchemas::page(ApiSchemas::media()),
                'readonly'               => true,
                'permission_description' => __('Requires read_post per returned attachment. Pagination totals count the underlying query.', 'foldsnap'),
            ],
            'info'     => [
                'method'                 => 'info',
                'description'            => __('Read attachment metadata, folder path and available physical files.', 'foldsnap'),
                'input'                  => ApiSchemas::object($id, ['media_id']),
                'output'                 => ApiSchemas::media(),
                'positional'             => ['media_id'],
                'readonly'               => true,
                'permission_description' => __('Requires read_post. Missing, trashed or unreadable attachments return 404.', 'foldsnap'),
            ],
            'upload'   => [
                'method'         => 'upload',
                'description'    => __('Upload one file: provide source_url, or content_base64 with filename. Assign it to a folder.', 'foldsnap'),
                'input'          => self::sourceSchema($upload),
                'cli_input'      => ApiSchemas::object($upload + ['source' => $text + ['minLength' => 1]], ['source']),
                'cli_positional' => ['source'],
                'output'         => ApiSchemas::media(),
            ],
            'replace'  => [
                'method'                 => 'replace',
                'description'            => __('Replace a same-format file sitewide and remove previous image edits. Keep its ID and URL.', 'foldsnap'),
                'input'                  => self::sourceSchema($id, ['media_id']),
                'cli_input'              => ApiSchemas::object($id + ['source' => $text + ['minLength' => 1]], ['media_id', 'source']),
                'cli_positional'         => [
                    'media_id',
                    'source',
                ],
                'output'                 => ApiSchemas::media(),
                'destructive'            => true,
                'permission_description' => __('Requires read_post and edit_post for this attachment.', 'foldsnap'),
            ],
            'update'   => [
                'method'                 => 'update',
                'description'            => __('Update attachment title, alternative text, caption or description.', 'foldsnap'),
                'input'                  => ApiSchemas::object($id + $metadata, ['media_id']),
                'output'                 => ApiSchemas::media(),
                'positional'             => ['media_id'],
                'permission_description' => __('Requires edit_post for this attachment.', 'foldsnap'),
            ],
            'move'     => [
                'method'                 => 'move',
                'description'            => __('Move media to a folder; destination zero removes the folder assignment.', 'foldsnap'),
                'input'                  => ApiSchemas::object($ids + ['folder_id' => ApiSchemas::id()], ['media_ids', 'folder_id']),
                'output'                 => ApiSchemas::object($ids + ['folder_id' => ApiSchemas::id()], ['media_ids', 'folder_id']),
                'positional'             => [
                    'media_ids',
                    'folder_id',
                ],
                'idempotent'             => true,
                'permission_description' => __('Requires edit_post for every attachment being moved.', 'foldsnap'),
            ],
            'delete'   => [
                'method'                 => 'delete',
                'description'            => __('Permanently delete media and their files, returning a result for each ID.', 'foldsnap'),
                'input'                  => ApiSchemas::object($ids, ['media_ids']),
                'output'                 => ApiSchemas::object([
                    'items' => [
                        'type'  => 'array',
                        'items' => ApiSchemas::object([
                            'id'      => ApiSchemas::id(1),
                            'deleted' => ['type' => 'boolean'],
                            'error'   => $text,
                        ], ['id', 'deleted']),
                    ],
                ], ['items']),
                'positional'             => ['media_ids'],
                'destructive'            => true,
                'idempotent'             => true,
                'permission_description' => __(
                    'Requires delete_post per existing attachment. Refusals are reported per item; absent attachments count as deleted.',
                    'foldsnap'
                ),
            ],
            'download' => [
                'method'                 => 'download',
                'description'            => __('Get an authenticated download URL for an attachment file or image variant.', 'foldsnap'),
                'input'                  => ApiSchemas::object($download, ['media_id']),
                'cli_input'              => ApiSchemas::object($download + ['output' => $text + ['minLength' => 1]], ['media_id', 'output']),
                'output'                 => ApiSchemas::download(),
                'positional'             => ['media_id'],
                'readonly'               => true,
                'permission_description' => __('Requires read_post for this attachment, including when the returned download URL is used.', 'foldsnap'),
            ],
        ];
    }

    /**
     * Require one remote URL or a named base64 payload, never a local path.
     *
     * @param array<string,array<string,mixed>> $fields   Command fields.
     * @param list<string>                      $required Required command fields.
     *
     * @return array<string,mixed>
     */
    private static function sourceSchema(array $fields, array $required = []): array
    {
        $text         = ['type' => 'string'];
        $urlSource    = [
            'source_url' => $text + [
                'format'      => 'uri',
                'minLength'   => 1,
                'description' => __('Public HTTP or HTTPS URL. Use this instead of content_base64.', 'foldsnap'),
            ],
        ];
        $base64Source = [
            'content_base64' => $text + [
                'minLength'   => 1,
                'description' => __('Base64-encoded file contents. Requires filename; use this instead of source_url.', 'foldsnap'),
            ],
        ];
        $filename     = [
            'filename' => $text + [
                'minLength'   => 1,
                'description' => __('Filename including its extension. Required for base64; optional for URL uploads.', 'foldsnap'),
            ],
        ];
        $uploadSchema = ApiSchemas::object($fields + $urlSource + $base64Source + $filename, $required);
        unset($uploadSchema['default']);
        $uploadSchema['oneOf'] = [
            ApiSchemas::object($fields + $urlSource + $filename, [...$required, 'source_url']),
            ApiSchemas::object($fields + $base64Source + $filename, [...$required, 'content_base64', 'filename']),
        ];
        return $uploadSchema;
    }

    /**
     * Check the command capability and access to the selected attachments.
     *
     * @param string              $command Command name.
     * @param array<string,mixed> $input   Validated input.
     *
     * @return bool|WP_Error
     */
    public function checkPermission(string $command, array $input): bool|WP_Error
    {
        if (true !== parent::checkPermission($command, $input)) {
            return false;
        }
        if (in_array($command, ['info', 'download', 'update', 'replace'], true)) {
            $ids = [Sanitize::toInt($input['media_id'] ?? null)];
        } elseif ('move' === $command) {
            $ids = wp_parse_id_list(rest_sanitize_array($input['media_ids']));
        } else {
            return true;
        }
        foreach ($ids as $id) {
            try {
                $this->media->requireAttachment($id, requireRead: true);
            } catch (InvalidArgumentException $error) {
                return new WP_Error('foldsnap_media_not_found', $error->getMessage(), ['status' => 404]);
            }
        }
        return in_array($command, ['info', 'download'], true) || AttachmentPermissions::canEdit($ids);
    }

    /**
     * Return a filtered page of attachments.
     *
     * @param array<string,mixed> $input Input values.
     * @param bool                $cli   Trusted shell context.
     *
     * @return array<string,mixed>
     */
    public function listMedia(array $input, bool $cli = false): array
    {
        return $this->media->listing(
            isset($input['folder_id']) ? Sanitize::toInt($input['folder_id'] ?? null) : null,
            Sanitize::toBool($input['include_subfolders'] ?? null),
            Sanitize::str($input['search'] ?? null),
            Sanitize::str($input['mime_type'] ?? null),
            Sanitize::toInt($input['page'] ?? null),
            Sanitize::toInt($input['per_page'] ?? null),
            $cli
        );
    }

    /**
     * Return the public metadata for an attachment.
     *
     * @param array<string,mixed> $input Input values.
     *
     * @return array<string,mixed>
     */
    public function info(array $input): array
    {
        return $this->media->info(Sanitize::toInt($input['media_id'] ?? null));
    }

    /**
     * Import a file from the requested source into its destination folder.
     *
     * @param array<string,mixed> $input Input values.
     * @param bool                $cli   Trusted shell context.
     *
     * @return array<string,mixed>
     */
    public function upload(array $input, bool $cli = false): array
    {
        $folder = Sanitize::toInt($input['folder_id'] ?? null);
        if (null === $this->folders->getById($folder)) {
            throw new InvalidArgumentException(esc_html__('Folder not found.', 'foldsnap'));
        }
        $id = $this->transfer($input, $cli);
        try {
            $this->assignments->assign($folder, [$id]);
        } catch (Throwable $error) {
            wp_delete_attachment($id, true);
            throw $error;
        }
        return $this->media->info($id);
    }

    /**
     * Replace one media file without changing its attachment or assignment.
     *
     * @param array<string,mixed> $input Input values.
     * @param bool                $cli   Trusted shell context.
     *
     * @return array<string,mixed>
     */
    public function replace(array $input, bool $cli = false): array
    {
        $id = Sanitize::toInt($input['media_id'] ?? null);
        $this->media->requireAttachment($id);
        $this->transfer($input, $cli, $id);
        return $this->media->info($id);
    }

    /**
     * Select the source allowed by the current transport.
     *
     * @param array<string,mixed> $input     Input values.
     * @param bool                $cli       Trusted shell context.
     * @param int|null            $replaceId Existing attachment for a replacement.
     *
     * @return int Attachment ID.
     */
    private function transfer(array $input, bool $cli, ?int $replaceId = null): int
    {
        $url   = isset($input['source_url']) ? Sanitize::str($input['source_url'] ?? null) : null;
        $local = null;
        if ($cli) {
            $source = Sanitize::str($input['source'] ?? null);
            if (1 === preg_match('#\Ahttps?://#i', $source)) {
                $url = $source;
            } else {
                $local = $source;
            }
        }
        $metadata = [];
        foreach (['title', 'alt', 'caption', 'description'] as $field) {
            if (isset($input[$field])) {
                $metadata[$field] = Sanitize::str($input[$field] ?? null);
            }
        }
        return $this->uploads->upload(
            $url,
            isset($input['content_base64']) ? Sanitize::str($input['content_base64'] ?? null) : null,
            isset($input['filename']) ? Sanitize::str($input['filename'] ?? null) : null,
            $local,
            $metadata,
            $replaceId
        );
    }

    /**
     * Apply changes to the supplied attachment metadata fields.
     *
     * @param array<string,mixed> $input Input values.
     *
     * @return array<string,mixed>
     */
    public function update(array $input): array
    {
        $id = Sanitize::toInt($input['media_id'] ?? null);
        $this->media->requireAttachment($id);
        if (1 === count($input)) {
            throw new InvalidArgumentException(esc_html__('Pass at least one metadata field to update.', 'foldsnap'));
        }
        $data = ['ID' => $id];
        foreach (['title' => 'post_title', 'caption' => 'post_excerpt', 'description' => 'post_content'] as $field => $postField) {
            if (isset($input[$field])) {
                $data[$postField] = sanitize_textarea_field(Sanitize::str($input[$field] ?? null));
            }
        }
        $result = wp_update_post(wp_slash($data), true);
        if (is_wp_error($result)) {
            throw new InvalidArgumentException(esc_html($result->get_error_message()));
        }
        if (isset($input['alt'])) {
            update_post_meta($id, '_wp_attachment_image_alt', wp_slash(sanitize_text_field(Sanitize::str($input['alt'] ?? null))));
        }
        return $this->media->info($id);
    }

    /**
     * Assign the selected attachments to the destination folder.
     *
     * @param array<string,mixed> $input Input values.
     *
     * @return array<string,mixed>
     */
    public function move(array $input): array
    {
        $ids    = array_values(wp_parse_id_list(rest_sanitize_array($input['media_ids'])));
        $folder = Sanitize::toInt($input['folder_id'] ?? null);
        $this->assignments->assign($folder, $ids);
        return [
            'media_ids' => $ids,
            'folder_id' => $folder,
        ];
    }

    /**
     * Delete eligible attachments and report each outcome.
     *
     * @param array<string,mixed> $input Input values.
     * @param bool                $cli   Trusted shell context.
     *
     * @return array<string,mixed>
     */
    public function delete(array $input, bool $cli = false): array
    {
        $items   = [];
        $ids     = array_values(wp_parse_id_list(rest_sanitize_array($input['media_ids'])));
        $allowed = array_flip($cli ? $ids : array_filter($ids, AttachmentPermissions::canDelete(...)));
        foreach ($ids as $id) {
            $post = get_post($id);
            if (null === $post) {
                $items[] = [
                    'id'      => $id,
                    'deleted' => true,
                ];
                continue;
            }
            if ('attachment' !== $post->post_type || !isset($allowed[$id])) {
                $items[] = [
                    'id'      => $id,
                    'deleted' => false,
                    'error'   => __('Attachment deletion is not permitted.', 'foldsnap'),
                ];
                continue;
            }
            $deleted = (bool) wp_delete_attachment($id, true);
            $items[] = $deleted ? [
                'id'      => $id,
                'deleted' => true,
            ] : [
                'id'      => $id,
                'deleted' => false,
                'error'   => __('Attachment deletion failed.', 'foldsnap'),
            ];
        }
        do_action('foldsnap_flush_attachment_counters');
        return ['items' => $items];
    }

    /**
     * Prepare the selected attachment file for delivery.
     *
     * @param array<string,mixed> $input Input values.
     * @param bool                $cli   Trusted shell context.
     *
     * @return array<string,mixed>
     */
    public function download(array $input, bool $cli = false): array
    {
        $id   = Sanitize::toInt($input['media_id'] ?? null);
        $file = $this->media->file($id, Sanitize::str($input['file_key'] ?? null));
        return $this->downloads->deliver(
            $file['path'],
            $file['filename'],
            $file['mime_type'],
            false,
            $cli ? Sanitize::str($input['output'] ?? null) : null,
            $id
        );
    }
}
