<?php

/**
 * Main page controller
 *
 * Registers a "FoldSnap" sub-menu entry under Media. Hosts internal
 * maintenance tooling for recounting folder totals and importing organization. All media-library asset injection
 * stays in MediaLibraryController.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Controllers\Pages;

use FoldSnap\Core\Controllers\AbstractMenuPageController;
use FoldSnap\Core\Controllers\Ctrl;
use FoldSnap\Core\Controllers\PageAction;
use FoldSnap\Core\Views\Assets;
use FoldSnap\Core\Views\View;
use FoldSnap\Core\Integrations\AbilityPermission;
use FoldSnap\Services\CountersRecalculator;
use FoldSnap\Services\MediaZipImportService;
use FoldSnap\Services\RecalculationScheduleService;
use FoldSnap\Services\TpImport\TpImportService;
use FoldSnap\Services\TpImport\ImportProgress;
use FoldSnap\Utils\SanitizeInput;
use InvalidArgumentException;

final class MainPageController extends AbstractMenuPageController
{
    public const FIELD_RESYNC_FREQUENCY = 'foldsnap_resync_frequency';
    public const FIELD_RESYNC_TIME      = 'foldsnap_resync_time';
    public const FIELD_RESYNC_WEEKDAY   = 'foldsnap_resync_weekday';
    public const FIELD_ABILITIES_MODE   = 'foldsnap_abilities_mode';
    public const FIELD_ZIP_FILE_LIMIT   = 'foldsnap_zip_file_limit';
    public const FIELD_IMPORT_SOURCE    = 'foldsnap_import_source';

    private const ASSET_HANDLE = 'foldsnap-settings';

    /**
     * Initialize settings page configuration.
     */
    protected function __construct()
    {
        $this->pageSlug     = Ctrl::MAIN_MENU_SLUG;
        $this->pageTitle    = __('FoldSnap', 'foldsnap');
        $this->menuLabel    = __('FoldSnap', 'foldsnap');
        $this->capatibility = 'manage_options';
        $this->menuPos      = 10;
        $this->parentSlug   = 'upload.php';
    }

    /**
     * Register the settings page content callback.
     *
     * @return void
     */
    protected function registerHooks(): void
    {
        add_filter('foldsnap_page_actions_' . $this->pageSlug, [$this, 'registerActions']);
        add_action(
            'foldsnap_render_page_content_' . $this->pageSlug,
            [
                $this,
                'renderContent',
            ]
        );
    }

    /**
     * Render the settings page body via the template engine.
     *
     * @return void
     */
    public function renderContent(): void
    {
        add_filter('update_footer', static fn(string $text): string => $text . ' &ndash; FoldSnap ' . esc_html(FOLDSNAP_VERSION), 20);
        $progress = ImportProgress::load();
        View::getInstance()->render('page/settings', [
            'libraryStatus'  => CountersRecalculator::getStatusForDisplay(),
            'resyncSchedule' => (new RecalculationScheduleService())->get(),
            'siteTimezone'   => wp_timezone_string(),
            'abilitiesMode'  => AbilityPermission::getMode(),
            'zipFileLimit'   => MediaZipImportService::getFileLimit(),
            'importSources'  => TpImportService::create()->getSources(),
            'activeImport'   => null !== $progress && !$progress->isDone() ? $progress->response() : [],
        ]);
    }

    /**
     * Register the nonce- and capability-protected global settings form.
     *
     * @param PageAction[] $actions Existing page actions.
     *
     * @return PageAction[]
     */
    public function registerActions(array $actions): array
    {
        $actions[] = new PageAction(
            'save_settings',
            static function (): array {
                $mode = SanitizeInput::str(INPUT_POST, self::FIELD_ABILITIES_MODE);
                if (!in_array($mode, [AbilityPermission::DISABLED, AbilityPermission::ENABLED, AbilityPermission::UNSAFE], true)) {
                    throw new InvalidArgumentException(esc_html__('Invalid abilities mode.', 'foldsnap'));
                }
                $fileLimit = SanitizeInput::toInt(INPUT_POST, self::FIELD_ZIP_FILE_LIMIT);
                if ($fileLimit < 1) {
                    throw new InvalidArgumentException(esc_html__('Enter a positive whole number for the ZIP file limit.', 'foldsnap'));
                }
                (new RecalculationScheduleService())->save(
                    SanitizeInput::str(INPUT_POST, self::FIELD_RESYNC_FREQUENCY),
                    SanitizeInput::str(INPUT_POST, self::FIELD_RESYNC_TIME),
                    SanitizeInput::toInt(INPUT_POST, self::FIELD_RESYNC_WEEKDAY, -1)
                );
                update_option(MediaZipImportService::FILE_LIMIT_OPTION, $fileLimit, false);
                update_option(AbilityPermission::OPTION, $mode, false);
                return ['successMessage' => __('Settings saved.', 'foldsnap')];
            },
            $this->pageSlug,
            [],
            'manage_options'
        );
        return $actions;
    }

    /**
     * Enqueue assets for the settings page (overrides AbstractSinglePageController hook target).
     *
     * @return void
     */
    public function pageScripts(): void
    {
        $asset = Assets::getScriptData(self::ASSET_HANDLE);

        wp_enqueue_script(
            self::ASSET_HANDLE,
            FOLDSNAP_PLUGIN_URL . '/assets/js/foldsnap-settings.js',
            $asset['dependencies'],
            $asset['version'],
            true
        );

        wp_set_script_translations(self::ASSET_HANDLE, 'foldsnap', FOLDSNAP_PATH . '/languages');
    }

    /**
     * Enqueue stylesheet for the settings page.
     *
     * @return void
     */
    public function pageStyles(): void
    {
        Assets::registerTooltipStyles();
        wp_enqueue_style(
            self::ASSET_HANDLE,
            FOLDSNAP_PLUGIN_URL . '/assets/css/foldsnap-settings.css',
            ['foldsnap-tooltip'],
            (string) filemtime(FOLDSNAP_PATH . '/assets/css/foldsnap-settings.css')
        );
    }
}
