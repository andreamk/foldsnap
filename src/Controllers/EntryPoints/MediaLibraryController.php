<?php

/**
 * Media Library controller
 *
 * Enqueues FoldSnap assets on library/upload screens and administration
 * surfaces that request the native wp.media modal.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Controllers\EntryPoints;

use FoldSnap\Controllers\EntryPoints\FolderDownloadController;
use FoldSnap\Controllers\REST\RestFoldersController;
use FoldSnap\Core\Controllers\AbstractController;
use FoldSnap\Core\Views\Assets;
use FoldSnap\Services\AttachmentLifecycleService;
use FoldSnap\Services\TaxonomyService;
use FoldSnap\Services\UserPreferencesService;
use FoldSnap\Utils\SanitizeInput;
use ZipArchive;

final class MediaLibraryController extends AbstractController
{
    /**
     * Class constructor.
     */
    protected function __construct()
    {
    }

    /**
     * Register media-library integration hooks.
     *
     * @return void
     */
    protected function registerHooks(): void
    {
        add_action('admin_enqueue_scripts', [$this, 'enqueueAssets']);
        add_filter('ajax_query_attachments_args', [$this, 'filterAttachmentsByFolder']);
        add_action('pre_get_posts', [$this, 'filterListModeByFolder']);
    }

    /**
     * Resolve the current media library mode (grid or list).
     *
     * URL `mode` parameter takes priority, then the per-user option,
     * defaulting to 'grid'.
     *
     * @return string 'grid' or 'list'
     */
    public static function getMediaMode(): string
    {
        $urlMode = SanitizeInput::str(INPUT_GET, 'mode');
        if ('grid' === $urlMode || 'list' === $urlMode) {
            return $urlMode;
        }

        $userMode = get_user_option('media_library_mode', get_current_user_id());

        return is_string($userMode) && '' !== $userMode ? $userMode : 'grid';
    }

    /**
     * Add a folder tax_query to the grid AJAX attachment query.
     *
     * Hooked on `ajax_query_attachments_args`. No-op when
     * `$_REQUEST['query']['foldsnap_folder_id']` is absent.
     *
     * @param array<string, mixed> $query WP_Query args for attachments.
     *
     * @return array<string, mixed> Modified query args.
     */
    public function filterAttachmentsByFolder(array $query): array
    {
        $folderId = SanitizeInput::toInt(
            SanitizeInput::INPUT_REQUEST,
            [
                'query',
                'foldsnap_folder_id',
            ],
            -1
        );

        if ($folderId >= 0) {
            $query['tax_query'] = TaxonomyService::buildFolderTaxQuery($folderId); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
        }
        return $query;
    }

    /**
     * Add a folder tax_query to the main attachment query in list mode.
     *
     * Hooked on `pre_get_posts`. Only runs for the admin main query when
     * the post type is `attachment`. An explicit URL filter takes precedence
     * over the persisted selection and All Media preference.
     *
     * @param \WP_Query $query The current query.
     *
     * @return void
     */
    public function filterListModeByFolder(\WP_Query $query): void
    {
        if (!is_admin() || !$query->is_main_query() || 'attachment' !== $query->get('post_type')) {
            return;
        }

        // Only in list mode — grid mode loads via AJAX (filterAttachmentsByFolder).
        if ('list' !== self::getMediaMode()) {
            return;
        }

        $folderId = SanitizeInput::toInt(INPUT_GET, 'foldsnap_folder_id', -1);

        if ($folderId < 0) {
            $preferences = (new UserPreferencesService())->getAll(get_current_user_id());
            if (SanitizeInput::toBool(INPUT_GET, 'foldsnap_all_media') || $preferences['allMedia']) {
                return;
            }
            $folderId = is_int($preferences['selectedFolderId']) ? $preferences['selectedFolderId'] : 0;
            if ($folderId > 0 && !term_exists($folderId, TaxonomyService::TAXONOMY_NAME)) {
                $folderId = 0;
            }
        }

        if ($folderId >= 0) {
            $query->set('tax_query', TaxonomyService::buildFolderTaxQuery($folderId));
        }
    }

    /**
     * Enqueue scripts and styles on media-library surfaces.
     *
     * @return void
     */
    public function enqueueAssets(): void
    {
        $screen = get_current_screen();
        if (
            !is_admin() || !current_user_can('upload_files') || null === $screen ||
            (!in_array($screen->id, ['upload', 'media'], true) && 'post' !== $screen->base && !did_action('wp_enqueue_media'))
        ) {
            return;
        }

        // Post edit screens may open wp.media lazily; ensure its views and
        // uploader are available before the FoldSnap bridge executes.
        if ('post' === $screen->base && !did_action('wp_enqueue_media')) {
            wp_enqueue_media();
        }

        $this->enqueueMediaAssets('upload' === $screen->id, 'media' === $screen->id);
    }

    /**
     * Shared modal entry point for an explicitly eligible third-party editor.
     *
     * Product support owns context detection, including frontend editors.
     *
     * @return void
     */
    public function enqueueModalAssets(): void
    {
        if (!current_user_can('upload_files')) {
            return;
        }
        $this->register();
        wp_enqueue_media();
        $this->enqueueMediaAssets(false, false);
    }

    /**
     * Enqueue the same boot data and interface for native and product hosts.
     *
     * @param bool $isMediaLibrary Whether this is the standalone library.
     * @param bool $isUploadPage   Whether this is the standalone upload page.
     *
     * @return void
     */
    private function enqueueMediaAssets(bool $isMediaLibrary, bool $isUploadPage): void
    {
        // Native media and product lifecycle hooks may both reach this method.
        if (wp_script_is('foldsnap-admin', 'enqueued')) {
            return;
        }

        $asset = Assets::getScriptData('foldsnap-admin');

        $dependencies = array_values(array_unique(array_merge($asset['dependencies'], ['media-views'])));

        wp_enqueue_script(
            'foldsnap-admin',
            FOLDSNAP_PLUGIN_URL . '/assets/js/foldsnap-admin.js',
            $dependencies,
            $asset['version'],
            true
        );

        wp_set_script_translations('foldsnap-admin', 'foldsnap', FOLDSNAP_PATH . '/languages');

        $preferences = (new UserPreferencesService())->getAll(get_current_user_id());
        $pins        = is_array($preferences['pinnedFolders']) ? array_filter($preferences['pinnedFolders'], is_int(...)) : [];
        $names       = [];
        if ([] !== $pins) {
            $terms = get_terms([
                'taxonomy'   => TaxonomyService::TAXONOMY_NAME,
                'include'    => $pins,
                'hide_empty' => false,
                'fields'     => 'id=>name',
            ]);
            if (is_array($terms)) {
                foreach ($terms as $id => $name) {
                    if (is_string($name)) {
                        $names[$id] = wp_specialchars_decode($name, ENT_QUOTES);
                    }
                }
                $preferences['pinnedFolders'] = array_values(array_intersect($pins, array_keys($names)));
            }
        }
        $foldsnapData = [
            'restUrl'             => rest_url('foldsnap/v1/'),
            'userId'              => get_current_user_id(),
            'mediaLibraryUrl'     => admin_url('upload.php'),
            'mediaMode'           => $isMediaLibrary ? self::getMediaMode() : 'grid',
            'allMediaFromUrl'     => SanitizeInput::toBool(INPUT_GET, 'foldsnap_all_media'),
            'logoUrl'             => FOLDSNAP_LOGO_URL,
            'version'             => FOLDSNAP_VERSION,
            'isMediaLibrary'      => $isMediaLibrary,
            'isUploadPage'        => $isUploadPage,
            'modalEnabled'        => !$isMediaLibrary && !$isUploadPage,
            'uploadFolderNonce'   => wp_create_nonce(AttachmentLifecycleService::UPLOAD_NONCE_ACTION),
            'zipImportMaxSize'    => class_exists(ZipArchive::class) ? wp_max_upload_size() : 0,
            'folderDownloadUrl'   => admin_url('admin-post.php?action=' . FolderDownloadController::ACTION),
            'folderDownloadNonce' => wp_create_nonce(FolderDownloadController::NONCE_ACTION),
            'preferences'         => $preferences,
            'pinnedNames'         => $names,
            'sidebarWidthMin'     => UserPreferencesService::SIDEBAR_WIDTH_MIN,
            'sidebarWidthMax'     => UserPreferencesService::SIDEBAR_WIDTH_MAX,
            'foldersPerPage'      => RestFoldersController::FOLDERS_PER_PAGE,
            'foldersMaxPerPage'   => RestFoldersController::FOLDERS_MAX_PER_PAGE,
            'searchPerPage'       => RestFoldersController::SEARCH_PER_PAGE,
            'mediaPerPage'        => RestFoldersController::MEDIA_PER_PAGE,
        ];

        wp_add_inline_script(
            'foldsnap-admin',
            'var foldsnap_data = ' . wp_json_encode($foldsnapData) . ';',
            'before'
        );

        wp_enqueue_script(
            'foldsnap-dragdrop',
            FOLDSNAP_PLUGIN_URL . '/assets/js/foldsnap-dragdrop.js',
            [
                'jquery',
                'jquery-ui-draggable',
                'jquery-ui-droppable',
                'wp-i18n',
                'foldsnap-admin',
            ],
            FOLDSNAP_VERSION,
            true
        );

        wp_set_script_translations('foldsnap-dragdrop', 'foldsnap', FOLDSNAP_PATH . '/languages');

        Assets::registerTooltipStyles();
        wp_enqueue_style(
            'foldsnap-admin',
            FOLDSNAP_PLUGIN_URL . '/assets/css/foldsnap-admin.css',
            ['foldsnap-tooltip'],
            (string) filemtime(FOLDSNAP_PATH . '/assets/css/foldsnap-admin.css')
        );
    }
}
