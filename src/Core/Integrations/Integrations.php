<?php

/**
 * Compose the shared API groups and register their WordPress entry points.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Core\Integrations;

use FoldSnap\Controllers\REST\RestIntegrationDownloadsController;
use FoldSnap\Integrations\FolderApi;
use FoldSnap\Integrations\MaintenanceApi;
use FoldSnap\Integrations\MediaApi;
use FoldSnap\Integrations\PluginApi;
use FoldSnap\Integrations\SettingsApi;
use FoldSnap\Services\AttachmentStorageService;
use FoldSnap\Services\CountersRecalculator;
use FoldSnap\Services\FolderArchiveService;
use FoldSnap\Services\FolderCounterService;
use FoldSnap\Services\FolderDeletionService;
use FoldSnap\Services\FolderRepository;
use FoldSnap\Services\Integrations\DownloadService;
use FoldSnap\Services\Integrations\MediaService;
use FoldSnap\Services\Integrations\UploadService;
use FoldSnap\Services\MediaFolderAssignmentService;
use FoldSnap\Services\RecalculationScheduleService;

final class Integrations
{
    /**
     * Build the command registry with services for the current site.
     *
     * @return ApiRegistry A catalog whose services remain scoped to the current WordPress site.
     */
    public static function createRegistry(): ApiRegistry
    {
        $counters  = new FolderCounterService();
        $folders   = new FolderRepository($counters);
        $storage   = new AttachmentStorageService();
        $downloads = new DownloadService();
        return new ApiRegistry([
            new FolderApi($folders, new FolderDeletionService($folders), new FolderArchiveService($folders, $storage), $downloads),
            new MediaApi(
                $folders,
                new MediaFolderAssignmentService($folders, $counters),
                new MediaService($folders, $storage),
                new UploadService(),
                $downloads
            ),
            new SettingsApi(new RecalculationScheduleService()),
            new MaintenanceApi(new CountersRecalculator($counters)),
            new PluginApi(),
        ]);
    }

    /**
     * Connect FoldSnap commands and downloads to WordPress and WP-CLI.
     *
     * @return void
     */
    public static function register(): void
    {
        $registry  = self::createRegistry();
        $abilities = new AbilitiesRegistrar($registry);
        $downloads = new DownloadService();
        $rest      = new RestIntegrationDownloadsController($downloads);
        add_action('wp_abilities_api_categories_init', [$abilities, 'registerCategories']);
        add_action('wp_abilities_api_init', [$abilities, 'register']);
        add_action('rest_api_init', [$rest, 'register']);
        add_action(DownloadService::CLEANUP_ACTION, [$downloads, 'cleanup']);
        if (defined('WP_CLI') && WP_CLI) {
            $cli = new CliRegistrar($registry);
            add_action('init', [$cli, 'register'], 20);
        }
    }
}
