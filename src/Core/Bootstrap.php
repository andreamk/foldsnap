<?php

/**
 * Plugin bootstrap
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Core;

use FoldSnap\Core\Controllers\Ctrl;
use FoldSnap\Core\Integrations\Integrations;
use FoldSnap\Core\TpSupport\TpSupportRegistry;
use FoldSnap\Services\AttachmentLifecycleService;
use FoldSnap\Services\CountersRecalculator;
use FoldSnap\Services\FeedbackNotice;
use FoldSnap\Services\FolderCounterService;
use FoldSnap\Services\FolderRepository;
use FoldSnap\Services\Integrations\DownloadService;
use FoldSnap\Services\MediaFolderAssignmentService;
use FoldSnap\Services\RecalculationScheduleService;
use FoldSnap\Services\TaxonomyService;
use FoldSnap\Utils\Sanitize;

final class Bootstrap
{
    /**
     * Initialize the plugin
     *
     * @return void
     */
    public static function init(): void
    {
        register_activation_hook(FOLDSNAP_FILE, [FeedbackNotice::class, 'recordInstallation']);
        register_deactivation_hook(FOLDSNAP_FILE, [self::class, 'deactivate']);
        add_action('init', [self::class, 'onInit']);
        Ctrl::getInstance()->register();
        Integrations::register();
        add_action('plugins_loaded', [TpSupportRegistry::getInstance(), 'register'], 20);
    }

    /**
     * Run plugin initialization on the WordPress init hook
     *
     * @return void
     */
    public static function onInit(): void
    {
        wp_cache_add_non_persistent_groups(['foldsnap']);

        FeedbackNotice::recordInstallation();
        TaxonomyService::register();
        // Folder counter incremental updates: hook attachment lifecycle.
        $counters    = new FolderCounterService();
        $repository  = new FolderRepository($counters);
        $assignments = new MediaFolderAssignmentService($repository, $counters);
        $lifecycle   = new AttachmentLifecycleService($counters, $assignments);
        $lifecycle->register();

        // Cron handlers for chunked and recurring recalculates.
        add_action(CountersRecalculator::CRON_ACTION, [self::class, 'runRecalculateChunk']);
        add_action(CountersRecalculator::RECURRING_CRON_ACTION, [self::class, 'runRecurringRecalculate']);

        // First-boot bootstrap of folder counters: schedule the initial
        // recalculate if it has never run on this site (needed even on a
        // fresh install whose Media Library is already populated).
        // Subsequent chunks self-reschedule until done.
        $initialized        = Sanitize::toBool(get_option(CountersRecalculator::OPT_INITIALIZED));
        $storageInitialized = Sanitize::toBool(get_option(CountersRecalculator::OPT_STORAGE_INITIALIZED));
        if (!$initialized || !$storageInitialized) {
            if (! wp_next_scheduled(CountersRecalculator::CRON_ACTION)) {
                wp_schedule_single_event(time() + 5, CountersRecalculator::CRON_ACTION);
            }
        }
        self::ensureRecurringRecalculate();
    }

    /**
     * Cron callback: process one recalculate chunk and re-schedule if needed
     *
     * @return void
     */
    public static function runRecalculateChunk(): void
    {
        $recalculator = new CountersRecalculator(new FolderCounterService());
        $result       = $recalculator->processChunk();

        if (! $result['done']) {
            wp_schedule_single_event(time() + 30, CountersRecalculator::CRON_ACTION);
            return;
        }

        self::ensureRecurringRecalculate();
    }

    /**
     * Start a fresh recurring counter rebuild.
     *
     * @return void
     */
    public static function runRecurringRecalculate(): void
    {
        if ('disabled' === (new RecalculationScheduleService())->get()['frequency']) {
            return;
        }
        self::ensureRecurringRecalculate();
        if (wp_next_scheduled(CountersRecalculator::CRON_ACTION)) {
            return;
        }
        $recalculator = new CountersRecalculator(new FolderCounterService());
        $recalculator->reset();
        self::runRecalculateChunk();
    }

    /**
     * Ensure the configured automatic resync is scheduled.
     *
     * @return void
     */
    public static function ensureRecurringRecalculate(): void
    {
        (new RecalculationScheduleService())->ensureScheduled();
    }

    /**
     * Clean up work for the site or wait for WordPress to save network deactivation.
     *
     * @param bool $networkWide Whether the plugin is being network-deactivated.
     *
     * @return void
     */
    public static function deactivate(bool $networkWide): void
    {
        if ($networkWide && is_multisite()) {
            // Core saves any site-local deactivation before it updates the network option.
            add_action('update_site_option_active_sitewide_plugins', [self::class, 'finishNetworkDeactivation'], 10, 4);
            return;
        }
        self::cleanDeactivatedSite();
    }

    /**
     * Clean up sites that became inactive when the network option was saved.
     *
     * @param string $option    Updated network option name.
     * @param mixed  $active    Current network activation map.
     * @param mixed  $previous  Previous network activation map.
     * @param int    $networkId ID of the network whose option was saved.
     *
     * @return void
     */
    public static function finishNetworkDeactivation(string $option, mixed $active, mixed $previous, int $networkId): void
    {
        if (
            !is_array($previous) || !isset($previous[FOLDSNAP_BASENAME])
            || !is_array($active) || isset($active[FOLDSNAP_BASENAME])
        ) {
            return;
        }
        remove_action('update_site_option_active_sitewide_plugins', [self::class, 'finishNetworkDeactivation']);
        foreach (get_sites(['fields' => 'ids', 'number' => 0, 'network_id' => $networkId]) as $siteId) {
            switch_to_blog((int) $siteId);
            try {
                $localPlugins = get_option('active_plugins', []);
                if (!is_array($localPlugins) || !in_array(FOLDSNAP_BASENAME, $localPlugins, true)) {
                    self::cleanDeactivatedSite();
                }
            } finally {
                restore_current_blog();
            }
        }
    }

    /**
     * Clear this site's counter schedules and pending downloads.
     *
     * @return void
     */
    private static function cleanDeactivatedSite(): void
    {
        wp_clear_scheduled_hook(CountersRecalculator::CRON_ACTION);
        wp_clear_scheduled_hook(CountersRecalculator::RECURRING_CRON_ACTION);
        (new DownloadService())->cleanupAll();
    }

    /**
     * Register admin menu pages
     *
     * @return void
     */
    public static function menu(): void
    {
        Ctrl::getInstance()->registerMenu();
    }
}
