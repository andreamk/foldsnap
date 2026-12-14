<?php

/**
 * Attachment edit-screen folder breadcrumb.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Controllers\EntryPoints;

use FoldSnap\Core\Controllers\AbstractController;
use FoldSnap\Services\AttachmentStorageService;
use FoldSnap\Services\FolderCounterService;
use FoldSnap\Services\FolderRepository;
use FoldSnap\Services\TaxonomyService;
use FoldSnap\Utils\Sanitize;
use WP_Post;

final class AttachmentEditController extends AbstractController
{
    private readonly FolderRepository $repository;
    private readonly AttachmentStorageService $storage;

    /**
     * Initialize attachment dependencies.
     */
    protected function __construct()
    {
        $this->repository = new FolderRepository(new FolderCounterService());
        $this->storage    = new AttachmentStorageService();
    }

    /**
     * Register attachment detail hooks.
     *
     * @return void
     */
    protected function registerHooks(): void
    {
        add_filter('media_row_actions', [$this, 'addReplaceAction'], 10, 2);
        add_action('attachment_submitbox_misc_actions', [$this, 'renderFolderPath']);
        add_filter('wp_prepare_attachment_for_js', [$this, 'addStorageDetails'], 10, 2);
        add_action('attachment_submitbox_misc_actions', [$this, 'renderStorageDetails']);
    }

    /**
     * Add storage metadata to WordPress' native attachment details.
     *
     * @param array<string,mixed> $response Prepared attachment data.
     * @param WP_Post             $post     Attachment post.
     *
     * @return array<string,mixed>
     */
    public function addStorageDetails(array $response, WP_Post $post): array
    {
        if ('attachment' !== $post->post_type) {
            return $response;
        }
        $compat             = isset($response['compat']) && is_array($response['compat']) ? $response['compat'] : [];
        $meta               = isset($compat['meta']) && is_string($compat['meta']) ? $compat['meta'] : '';
        $compat['meta']     = $meta . $this->getStorageDetailsHtml($post);
        $response['compat'] = $compat;
        return $response;
    }

    /**
     * Render storage metadata on the Edit Media screen.
     *
     * @param WP_Post $post Attachment post.
     *
     * @return void
     */
    public function renderStorageDetails(WP_Post $post): void
    {
        echo wp_kses_post($this->getStorageDetailsHtml($post));
        $button = $this->getReplaceButton($post);
        if ('' !== $button) {
            echo '<div class="misc-pub-section foldsnap-replace-action">' . wp_kses_post($button) . '</div>';
        }
    }

    /**
     * Add the replacement link to the native Media Library list actions.
     *
     * @param array<string,string> $actions Existing links.
     * @param WP_Post              $post    Attachment post.
     *
     * @return array<string,string>
     */
    public function addReplaceAction(array $actions, WP_Post $post): array
    {
        $button = $this->getReplaceButton($post);
        if ('' !== $button) {
            $actions['foldsnap_replace'] = $button;
        }
        return $actions;
    }

    /**
     * Build the shared control for list rows and Edit Media.
     *
     * @param WP_Post $post Attachment post.
     *
     * @return string
     */
    private function getReplaceButton(WP_Post $post): string
    {
        if (
            'attachment' !== $post->post_type || 'trash' === $post->post_status ||
            !current_user_can('upload_files') || !current_user_can('edit_post', $post->ID)
        ) {
            return '';
        }

        return sprintf(
            '<button type="button" class="button-link foldsnap-replace-file" data-media-id="%d" data-filename="%s" data-mime="%s">%s</button>',
            absint($post->ID),
            esc_attr(wp_basename((string) get_attached_file($post->ID))),
            esc_attr($post->post_mime_type),
            esc_html__('Replace media file…', 'foldsnap')
        );
    }

    /**
     * Build shared metadata without exposing filesystem paths.
     *
     * @param WP_Post $post Attachment post.
     *
     * @return string
     */
    private function getStorageDetailsHtml(WP_Post $post): string
    {
        $snapshot = $this->storage->getSnapshot($post->ID);
        $isImage  = str_starts_with($post->post_mime_type, 'image/');
        $items    = [];
        foreach ($snapshot['files'] as $file) {
            if (! $isImage || ! $file['exists'] || $file['is_original'] || ('full' !== $file['key'] && ! str_starts_with($file['key'], 'size:'))) {
                continue;
            }
            $label = sprintf(
                /* translators: %s: registered image size name. */
                esc_html__('Image %s', 'foldsnap'),
                '<strong>' . esc_html('full' === $file['key'] ? 'full' : substr($file['key'], 5)) . '</strong>'
            );
            $dimensions = $file['width'] > 0 && $file['height'] > 0
                ? sprintf('<span class="foldsnap-storage-details__size">%d×%d</span>', $file['width'], $file['height'])
                : '';
            $items[]    = sprintf(
                '<li data-image-size="%s"><span>%s:</span> %s <span class="foldsnap-storage-details__size">%s</span> %s</li>',
                esc_attr('full' === $file['key'] ? 'full' : substr($file['key'], 5)),
                wp_kses($label, ['strong' => []]),
                esc_html($file['filename']),
                esc_html($this->formatBytes($file['size'])),
                $dimensions
            );
        }

        $html = '<div class="foldsnap-storage-details">';
        if ($isImage) {
            $html .= sprintf(
                '<details><summary><span>%s:</span> %d</summary><ul class="foldsnap-storage-details__files">%s</ul></details>',
                esc_html__('Resized images', 'foldsnap'),
                count($items),
                implode('', $items)
            );
        }
        $html .= sprintf(
            '<div class="foldsnap-storage-details__total"><span>%s:</span> <span class="foldsnap-storage-details__size">%s</span></div></div>',
            esc_html__('Total size', 'foldsnap'),
            esc_html($this->formatBytes($snapshot['disk_size']))
        );
        return $html;
    }

    /**
     * Format bytes without leaking size_format()'s false return.
     *
     * @param int $bytes Byte count.
     *
     * @return string
     */
    private function formatBytes(int $bytes): string
    {
        $formatted = size_format($bytes);
        return is_string($formatted) ? $formatted : '0 B';
    }

    /**
     * Render the current attachment's folder breadcrumb.
     *
     * @param WP_Post $post Attachment post.
     *
     * @return void
     */
    public function renderFolderPath(WP_Post $post): void
    {
        if ('attachment' !== $post->post_type) {
            return;
        }

        $termIds  = wp_get_object_terms(
            $post->ID,
            TaxonomyService::TAXONOMY_NAME,
            ['fields' => 'ids']
        );
        $folderId = is_array($termIds) ? Sanitize::toInt($termIds[0] ?? null) : 0;

        $path = $this->repository->getPath($folderId);
        if (empty($path)) {
            return;
        }

        echo '<div class="misc-pub-section foldsnap-attachment-folder" data-foldsnap-attachment-id="' . esc_attr((string) $post->ID) . '">';
        echo '<span class="foldsnap-attachment-folder__label">';
        echo esc_html__('Folder:', 'foldsnap');
        echo '</span> ';

        $links = [];
        foreach ($path as $folder) {
            $url     = add_query_arg(
                'foldsnap_folder_id',
                (string) $folder->getId(),
                admin_url('upload.php')
            );
            $links[] = sprintf(
                '<a href="%s">%s</a>',
                esc_url($url),
                esc_html($folder->getName())
            );
        }

        echo wp_kses_post(implode(' / ', $links));
        printf(
            '<button type="button" class="foldsnap-move-media foldsnap-attachment-folder__move" data-media-id="%s" aria-label="%s">'
            . '<span class="dashicons dashicons-move" aria-hidden="true"></span></button>',
            esc_attr((string) $post->ID),
            esc_attr__('Move to folder…', 'foldsnap')
        );
        echo '</div>';
    }
}
