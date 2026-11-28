<?php

/**
 * Uninstall handler
 *
 * Cleans up all plugin data from the database when the plugin is deleted.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Core;

use FoldSnap\Services\AttachmentStorageService;
use FoldSnap\Services\CountersRecalculator;
use FoldSnap\Services\Integrations\DownloadService;
use FoldSnap\Services\TaxonomyService;
use FoldSnap\Services\UserPreferencesService;

final class Uninstall
{
    public const OPTIONS_PREFIX    = 'foldsnap_opt_';
    public const TRANSIENTS_PREFIX = 'foldsnap_';

    /**
     * Run the uninstall process, handling multisite if needed.
     *
     * @return void
     */
    public static function run(): void
    {
        try {
            delete_metadata('user', 0, UserPreferencesService::META_KEY, '', true);
            if (is_multisite()) {
                $sites = get_sites(['fields' => 'ids', 'number' => 0]);

                foreach ($sites as $siteId) {
                    switch_to_blog((int) $siteId);
                    try {
                        self::cleanSite();
                    } finally {
                        restore_current_blog();
                    }
                }
            } else {
                self::cleanSite();
            }
            wp_cache_flush();
        } catch (\Throwable $t) {
            wp_trigger_error(self::class . '::run', $t->getMessage(), E_USER_WARNING);
        }
    }

    /**
     * Clean up plugin data for the current site.
     *
     * @return void
     */
    private static function cleanSite(): void
    {
        (new DownloadService())->cleanupAll();
        self::deleteTaxonomyTerms();
        self::deleteOptions();
        self::deleteTransients();
        delete_metadata('post', 0, AttachmentStorageService::META_ORIGINAL_SIZE, '', true);
        delete_metadata('post', 0, AttachmentStorageService::META_DISK_FILE_COUNT, '', true);
        delete_metadata('post', 0, AttachmentStorageService::META_DISK_SIZE, '', true);
        wp_clear_scheduled_hook(CountersRecalculator::CRON_ACTION);
        wp_clear_scheduled_hook(CountersRecalculator::RECURRING_CRON_ACTION);
    }

    /**
     * Delete every FoldSnap folder and its term metadata.
     *
     * @return void
     */
    private static function deleteTaxonomyTerms(): void
    {
        TaxonomyService::register();

        $termIds = get_terms(
            [
                'taxonomy'   => TaxonomyService::TAXONOMY_NAME,
                'hide_empty' => false,
                'fields'     => 'ids',
            ]
        );

        if (! is_array($termIds)) {
            return;
        }

        foreach ($termIds as $termId) {
            if (is_numeric($termId)) {
                wp_delete_term((int) $termId, TaxonomyService::TAXONOMY_NAME);
            }
        }
    }

    /**
     * Delete all plugin options.
     *
     * @return void
     */
    private static function deleteOptions(): void
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        /** @var string[] $optionNames */
        // WordPress Options API has no function to search options by prefix (LIKE pattern).
        // Direct query is the only way. Caching is unnecessary since results are immediately deleted.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $optionNames = $wpdb->get_col(
            $wpdb->prepare(
                'SELECT option_name FROM %i WHERE option_name LIKE %s',
                $wpdb->options,
                $wpdb->esc_like(self::OPTIONS_PREFIX) . '%'
            )
        );

        foreach ($optionNames as $optionName) {
            delete_option((string) $optionName);
        }
    }

    /**
     * Delete all plugin transients.
     *
     * @return void
     */
    private static function deleteTransients(): void
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        /** @var string[] $transientNames */
        // WordPress Transients API has no function to search transients by prefix (LIKE pattern).
        // Direct query is the only way. Caching is unnecessary since results are immediately deleted.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $transientNames = $wpdb->get_col(
            $wpdb->prepare(
                'SELECT option_name FROM %i WHERE option_name LIKE %s OR option_name LIKE %s',
                $wpdb->options,
                $wpdb->esc_like('_transient_' . self::TRANSIENTS_PREFIX) . '%',
                $wpdb->esc_like('_transient_timeout_' . self::TRANSIENTS_PREFIX) . '%'
            )
        );

        foreach ($transientNames as $transientName) {
            delete_option((string) $transientName);
        }
    }
}
