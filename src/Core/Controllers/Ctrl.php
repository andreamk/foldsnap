<?php

/**
 * FoldSnap controller selection and administration page configuration.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Core\Controllers;

use FoldSnap\Controllers\EntryPoints\AttachmentEditController;
use FoldSnap\Controllers\EntryPoints\FeedbackNoticeController;
use FoldSnap\Controllers\EntryPoints\FolderDownloadController;
use FoldSnap\Controllers\EntryPoints\MediaLibraryController;
use FoldSnap\Controllers\Pages\MainPageController;
use FoldSnap\Controllers\REST\RestFolderMutationsController;
use FoldSnap\Controllers\REST\RestFoldersController;
use FoldSnap\Controllers\REST\RestMediaReplaceController;
use FoldSnap\Controllers\REST\RestMediaZipImportController;
use FoldSnap\Controllers\REST\RestUserPreferencesController;
use FoldSnap\Controllers\REST\RestTpImportController;
use FoldSnap\Utils\Classes\AbstractSingleton;
use FoldSnap\Utils\Classes\TraitSerializationGuard;
use FoldSnap\Utils\Sanitize;
use FoldSnap\Utils\SanitizeInput;
use InvalidArgumentException;
use WP_Screen;

final class Ctrl extends AbstractSingleton
{
    use TraitSerializationGuard;

    public const MAIN_MENU_SLUG = 'foldsnap';

    public const QUERY_PAGE   = 'page';
    public const QUERY_PATH   = 'path';
    public const QUERY_ACTION = 'action';

    private bool $registered = false;

    /**
     * Class constructor.
     */
    protected function __construct()
    {
    }

    /**
     * Register the manager's WordPress hooks once per request.
     *
     * @return void
     */
    public function register(): void
    {
        if ($this->registered) {
            return;
        }

        add_action('init', [$this, 'hookWpInit']);
        add_action($this->getMenuHook(), [$this, 'registerMenu']);
        add_action('rest_api_init', [$this, 'registerRestControllers']);
        add_filter('rest_endpoints', [AbstractRestController::class, 'filterEndpointDiscovery']);
        add_filter('rest_index', [AbstractRestController::class, 'filterNamespaceDiscovery'], 10, 2);
        add_filter('rest_namespace_index', [AbstractRestController::class, 'filterNamespaceDiscovery'], 10, 2);
        add_action('current_screen', [$this, 'registerScreenControllers']);
        add_action('wp_enqueue_media', [$this, 'registerMediaAssets']);
        add_filter('ajax_query_attachments_args', [$this, 'registerMediaQueryController'], 1);
        add_filter('attachment_fields_to_edit', [$this, 'registerAttachmentFieldsController'], 1);
        add_action('attachment_submitbox_misc_actions', [$this, 'registerAttachmentController'], 1, 0);
        add_action('admin_post_' . FolderDownloadController::ACTION, [$this, 'registerDownloadController'], 1, 0);
        $this->registered = true;
    }

    /**
     * Return the menu hook matching this manager's URL context.
     *
     * @return string
     */
    public function getMenuHook(): string
    {
        return 'admin_menu';
    }

    /**
     * Build the administration base URL for this manager's context.
     *
     * @param bool $relative Whether to return a path without scheme or host.
     *
     * @return string
     */
    private function getAdminUrl(bool $relative): string
    {
        $scheme = $relative ? 'relative' : 'admin';

        return admin_url('admin.php', $scheme);
    }

    /**
     * Method called on WordPress hook init action
     *
     * @return void
     */
    public function hookWpInit(): void
    {
        global $pagenow;

        if (
            !is_admin() || wp_doing_ajax() || is_user_admin() ||
            in_array($pagenow, ['admin-post.php', 'async-upload.php'], true) ||
            is_network_admin()
        ) {
            return;
        }

        foreach (self::getMenuPages() as $menuPage) {
            if (!$menuPage->isEnabled()) {
                continue;
            }

            $menuPage->register();
            $menuPage->hookWpInit();
        }
    }

    /**
     * Return true if current page is a plugin page
     *
     * @return boolean
     */
    public function isPluginPage(): bool
    {
        foreach (self::getMenuPages() as $menuPage) {
            if (!$menuPage->isEnabled()) {
                continue;
            }

            if ($menuPage->isCurrentPage()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Return the WordPress page slug from the current request.
     *
     * @return string
     */
    public static function getPage(): string
    {
        return SanitizeInput::str(SanitizeInput::INPUT_REQUEST, self::QUERY_PAGE, '', Sanitize::STRIP_WHITESPACE);
    }

    /**
     * Read a slash-separated navigation path as individual slugs.
     *
     * @return list<string>
     */
    public static function getPath(): array
    {
        $path     = SanitizeInput::str(SanitizeInput::INPUT_REQUEST, self::QUERY_PATH);
        $segments = '' === $path ? [] : explode('/', $path);
        if (!self::isValidPath($segments)) {
            wp_die(esc_html__('Page not found.', 'foldsnap'), '', 404);
        }
        return $segments;
    }

    /**
     * Check that each navigation segment is safe to use in a page URL.
     *
     * @param list<string> $path Navigation slugs.
     *
     * @return bool
     */
    private static function isValidPath(array $path): bool
    {
        foreach ($path as $segment) {
            if (preg_match('/\A[a-zA-Z0-9_-]+\z/', $segment) !== 1) {
                return false;
            }
        }
        return true;
    }

    /**
     * Return the current action key, independently of navigation.
     *
     * @return string|false
     */
    public static function getAction(): string|false
    {
        $result = SanitizeInput::str(SanitizeInput::INPUT_REQUEST, self::QUERY_ACTION, '', Sanitize::STRIP_WHITESPACE);
        return '' === $result ? false : $result;
    }

    /**
     * Check the page and, optionally, a prefix of its resolved path.
     *
     * @param string       $page Page slug.
     * @param list<string> $path Navigation prefix; empty checks only the page.
     *
     * @return bool
     */
    public static function isCurrentPage(string $page, array $path = []): bool
    {
        if (self::getPage() !== $page) {
            return false;
        }
        $controller = self::getPageControlleBySlug($page);
        return false !== $controller && array_slice($controller->getCurrentPath(), 0, count($path)) === $path;
    }

    /**
     * Build an identifier from the page slug and its navigation path.
     *
     * @param string       $page Page slug.
     * @param list<string> $path Navigation slugs.
     *
     * @return string
     */
    public static function getPageUniqueId(string $page, array $path = []): string
    {
        return self::MAIN_MENU_SLUG . '_id_' . implode('_', [$page, ...$path]);
    }

    /**
     * Resolve the identifier for the current admin page.
     *
     * @return string
     */
    public static function getUniqueIdOfCurrentPage(): string
    {
        $controller = self::getPageControlleBySlug(self::getPage());
        return self::getPageUniqueId(self::getPage(), false === $controller ? self::getPath() : $controller->getCurrentPath());
    }

    /**
     * Build a link to the current page and its active navigation path.
     *
     * @param array<string,mixed> $extraData Additional query parameters.
     *
     * @return string
     */
    public static function getCurrentLink(array $extraData = []): string
    {
        $controller = self::getPageControlleBySlug(self::getPage());
        return self::getMenuLink(self::getPage(), false === $controller ? self::getPath() : $controller->getCurrentPath(), $extraData);
    }

    /**
     * Build a page URL. Navigation arguments take precedence over extra data.
     *
     * @param string              $page      WordPress page slug.
     * @param list<string>        $path      Navigation slugs at any depth.
     * @param array<string,mixed> $extraData Additional query parameters.
     * @param bool                $relative  Whether to omit scheme and host.
     *
     * @return string
     */
    public static function getMenuLink(string $page, array $path = [], array $extraData = [], bool $relative = true): string
    {
        if (!self::isValidPath($path)) {
            throw new InvalidArgumentException(esc_html__('Invalid navigation path.', 'foldsnap'));
        }
        $data = $extraData;
        unset($data[self::QUERY_PATH]);
        $data[self::QUERY_PAGE] = $page;
        if ([] !== $path) {
            $data[self::QUERY_PATH] = implode('/', $path);
        }
        return self::getInstance()->getAdminUrl($relative) . '?' . http_build_query($data);
    }

    /**
     * Return menu pages list
     *
     * @return AbstractMenuPageController[]
     */
    public static function getMenuPages(): array
    {
        /** @var AbstractMenuPageController[] $pages */
        $pages = apply_filters('foldsnap_menu_pages', [MainPageController::getInstance()]);

        return array_filter(
            $pages,
            fn(AbstractMenuPageController $menuPage): bool => $menuPage->isEnabled()
        );
    }

    /**
     * Return menu pages list sorted by position
     *
     * @return AbstractMenuPageController[]
     */
    private static function getMenuPagesSortedByPos(): array
    {
        $menuPages = self::getMenuPages();

        uksort($menuPages, function ($a, $b) use ($menuPages): int {
            if ($menuPages[$a]->getPosition() == $menuPages[$b]->getPosition()) {
                if ($a == $b) {
                    return 0;
                } elseif ($a > $b) {
                    return 1;
                } else {
                    return -1;
                }
            } elseif ($menuPages[$a]->getPosition() > $menuPages[$b]->getPosition()) {
                return 1;
            } else {
                return -1;
            }
        });
        return array_values($menuPages);
    }

    /**
     * Return page controller by slug or false if don't exist
     *
     * @param string $slug page key
     *
     * @return false|AbstractMenuPageController
     */
    public static function getPageControlleBySlug(string $slug): false|AbstractMenuPageController
    {
        $menuPages = self::getMenuPages();
        foreach ($menuPages as $page) {
            if ($page->getSlug() === $slug) {
                return $page;
            }
        }

        return false;
    }

    /**
     * Register menu pages
     *
     * @return void
     */
    public function registerMenu(): void
    {
        $menuPages = self::getMenuPagesSortedByPos();

        // before register main pages
        foreach ($menuPages as $menuPage) {
            if (!$menuPage->isEnabled() || !$menuPage->isMainPage()) {
                continue;
            }

            $menuPage->registerMenu();
        }

        // after register secondary pages
        foreach ($menuPages as $menuPage) {
            if (!$menuPage->isEnabled() || $menuPage->isMainPage()) {
                continue;
            }

            $menuPage->registerMenu();
        }
    }

    /**
     * Register the controllers that expose FoldSnap REST routes.
     *
     * @return void
     */
    public function registerRestControllers(): void
    {
        $controllers = [
            RestFoldersController::class,
            RestFolderMutationsController::class,
            RestMediaReplaceController::class,
            RestMediaZipImportController::class,
            RestUserPreferencesController::class,
            RestTpImportController::class,
        ];
        foreach ($controllers as $class) {
            $class::getInstance()->register();
        }
    }

    /**
     * Load media-library hooks for supported WordPress screens.
     *
     * @param WP_Screen $screen Current administration screen.
     *
     * @return void
     */
    public function registerScreenControllers(WP_Screen $screen): void
    {
        FeedbackNoticeController::getInstance()->register();
        if ('upload' === $screen->id) {
            $this->registerAttachmentController();
        }
        if (in_array($screen->id, ['upload', 'media'], true) || 'post' === $screen->base) {
            MediaLibraryController::getInstance()->register();
        }
    }

    /**
     * Load the shared interface wherever administration requests native media.
     *
     * @return void
     */
    public function registerMediaAssets(): void
    {
        if (!is_admin() || !current_user_can('upload_files')) {
            return;
        }

        $controller = MediaLibraryController::getInstance();
        $controller->register();
        $controller->enqueueAssets();
    }

    /**
     * Register media filtering when WordPress first queries attachments.
     *
     * @param array<string,mixed> $query Native attachment query arguments.
     *
     * @return array<string,mixed>
     */
    public function registerMediaQueryController(array $query): array
    {
        MediaLibraryController::getInstance()->register();
        return $query;
    }

    /**
     * Enable attachment details when WordPress requests the edit fields.
     *
     * @param array<string,array<string,mixed>> $fields Native attachment fields.
     *
     * @return array<string,array<string,mixed>>
     */
    public function registerAttachmentFieldsController(array $fields): array
    {
        $this->registerAttachmentController();
        return $fields;
    }

    /**
     * Register the controller for the attachment edit screen.
     *
     * @return void
     */
    public function registerAttachmentController(): void
    {
        AttachmentEditController::getInstance()->register();
    }

    /**
     * Register the handler for folder archive downloads.
     *
     * @return void
     */
    public function registerDownloadController(): void
    {
        FolderDownloadController::getInstance()->register();
    }
}
