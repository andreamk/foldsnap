<?php

/**
 * Tests for Bootstrap class
 *
 * @package FoldSnap\Tests\Unit\Core
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Unit\Core;

use FoldSnap\Controllers\EntryPoints\FolderDownloadController;
use FoldSnap\Controllers\REST\RestFoldersController;
use FoldSnap\Core\Bootstrap;
use FoldSnap\Core\Controllers\Ctrl;
use FoldSnap\Services\CountersRecalculator;
use FoldSnap\Services\TaxonomyService;
use WP_UnitTestCase;

class BootstrapTests extends WP_UnitTestCase
{
    /**
     * Network deactivation clears jobs only on sites where FoldSnap became inactive.
     *
     * @group multisite
     *
     * @return void
     */
    public function test_network_deactivation_clears_counter_crons_on_affected_sites(): void
    {
        if (!is_multisite()) {
            $this->markTestSkipped('Requires multisite.');
        }
        $originalSite = get_current_blog_id();
        $otherSite    = self::factory()->blog->create();
        $otherNetwork = self::factory()->network->create();
        $this->assertIsInt($otherSite);
        $this->assertIsInt($otherNetwork);
        $externalSite = self::factory()->blog->create(['network_id' => $otherNetwork]);
        $this->assertIsInt($externalSite);
        $retainsJobs = [
            $originalSite => true,
            $otherSite    => false,
            $externalSite => true,
        ];
        $timestamp   = time() + 60;
        try {
            update_site_option('active_sitewide_plugins', [FOLDSNAP_BASENAME => time()]);
            update_network_option($otherNetwork, 'active_sitewide_plugins', [FOLDSNAP_BASENAME => time()]);
            update_option('active_plugins', [FOLDSNAP_BASENAME]);
            foreach (array_keys($retainsJobs) as $siteId) {
                switch_to_blog($siteId);
                try {
                    wp_clear_scheduled_hook(CountersRecalculator::CRON_ACTION);
                    wp_clear_scheduled_hook(CountersRecalculator::RECURRING_CRON_ACTION);
                    $this->assertTrue(wp_schedule_single_event($timestamp, CountersRecalculator::CRON_ACTION));
                    $this->assertTrue(wp_schedule_event($timestamp, 'weekly', CountersRecalculator::RECURRING_CRON_ACTION));
                } finally {
                    restore_current_blog();
                }
            }

            deactivate_plugins(FOLDSNAP_BASENAME, false, true);

            $this->assertSame($originalSite, get_current_blog_id());
            $this->assertFalse(is_plugin_active_for_network(FOLDSNAP_BASENAME));
            $this->assertTrue(is_plugin_active(FOLDSNAP_BASENAME));
            foreach ($retainsJobs as $siteId => $retains) {
                switch_to_blog($siteId);
                try {
                    $expected = $retains ? $timestamp : false;
                    $this->assertSame($expected, wp_next_scheduled(CountersRecalculator::CRON_ACTION), 'Site ' . $siteId);
                    $this->assertSame($expected, wp_next_scheduled(CountersRecalculator::RECURRING_CRON_ACTION), 'Site ' . $siteId);
                } finally {
                    restore_current_blog();
                }
            }
        } finally {
            wp_delete_site($otherSite);
            wp_delete_site($externalSite);
        }
    }

    /**
     * Core can remove both the network and current site's local activation.
     *
     * @group  multisite
     * @return void
     */
    public function test_combined_deactivation_clears_counter_crons_on_current_site(): void
    {
        if (!is_multisite()) {
            $this->markTestSkipped('Requires multisite.');
        }
        update_site_option('active_sitewide_plugins', [FOLDSNAP_BASENAME => time()]);
        update_option('active_plugins', [FOLDSNAP_BASENAME]);
        wp_clear_scheduled_hook(CountersRecalculator::CRON_ACTION);
        $this->assertTrue(wp_schedule_single_event(time() + 60, CountersRecalculator::CRON_ACTION));

        deactivate_plugins(FOLDSNAP_BASENAME);

        $this->assertFalse(is_plugin_active(FOLDSNAP_BASENAME));
        $this->assertFalse(wp_next_scheduled(CountersRecalculator::CRON_ACTION));
    }

    /**
     * Site-only deactivation leaves another site's counter jobs intact.
     *
     * @group multisite
     *
     * @return void
     */
    public function test_site_deactivation_preserves_other_sites_counter_crons(): void
    {
        if (!is_multisite()) {
            $this->markTestSkipped('Requires multisite.');
        }
        $originalSite = get_current_blog_id();
        $otherSite    = self::factory()->blog->create();
        $this->assertIsInt($otherSite);
        $timestamp = time() + 60;
        try {
            foreach ([$originalSite, $otherSite] as $siteId) {
                switch_to_blog($siteId);
                try {
                    wp_clear_scheduled_hook(CountersRecalculator::CRON_ACTION);
                    wp_clear_scheduled_hook(CountersRecalculator::RECURRING_CRON_ACTION);
                    $this->assertTrue(wp_schedule_single_event($timestamp, CountersRecalculator::CRON_ACTION));
                    $this->assertTrue(wp_schedule_event($timestamp, 'weekly', CountersRecalculator::RECURRING_CRON_ACTION));
                } finally {
                    restore_current_blog();
                }
            }

            do_action('deactivate_' . FOLDSNAP_BASENAME, false);

            $this->assertSame($originalSite, get_current_blog_id());
            $this->assertFalse(wp_next_scheduled(CountersRecalculator::CRON_ACTION));
            $this->assertFalse(wp_next_scheduled(CountersRecalculator::RECURRING_CRON_ACTION));
            switch_to_blog($otherSite);
            try {
                $this->assertSame($timestamp, wp_next_scheduled(CountersRecalculator::CRON_ACTION));
                $this->assertSame($timestamp, wp_next_scheduled(CountersRecalculator::RECURRING_CRON_ACTION));
            } finally {
                restore_current_blog();
            }
        } finally {
            wp_delete_site($otherSite);
        }
    }

    /**
     * Clear cron fixtures.
     *
     * @return void
     */
    public function tearDown(): void
    {
        wp_clear_scheduled_hook(CountersRecalculator::CRON_ACTION);
        wp_clear_scheduled_hook(CountersRecalculator::RECURRING_CRON_ACTION);
        parent::tearDown();
    }

    /**
     * Test init registers onInit on init hook
     *
     * @return void
     */
    public function test_init_registers_onInit_on_init_hook(): void
    {
        $this->assertGreaterThan(
            0,
            has_action('init', [Bootstrap::class, 'onInit'])
        );
    }

    /**
     * Test onInit registers taxonomy
     *
     * @return void
     */
    public function test_onInit_registers_taxonomy(): void
    {
        Bootstrap::onInit();

        $this->assertTrue(taxonomy_exists(TaxonomyService::TAXONOMY_NAME));
    }

    /**
     * Test bootstrap delegates menu registration to the manager
     *
     * @return void
     */
    public function test_bootstrap_registers_manager_menu_hook(): void
    {
        set_current_screen('dashboard');

        Bootstrap::onInit();

        $manager = Ctrl::getInstance();
        $this->assertSame(10, has_action('admin_menu', [$manager, 'registerMenu']));
        $this->assertFalse(has_action('network_admin_menu', [$manager, 'registerMenu']));
    }

    /**
     * Test bootstrap delegates REST controller selection to the manager
     *
     * @return void
     */
    public function test_bootstrap_defers_rest_controllers_to_manager(): void
    {
        Bootstrap::onInit();

        $this->assertSame(
            10,
            has_action('rest_api_init', [Ctrl::getInstance(), 'registerRestControllers'])
        );
        $this->assertFalse(has_action('rest_api_init', [RestFoldersController::getInstance(), 'registerRoutes']));
    }

    /**
     * Test bootstrap defers authenticated downloads to the manager.
     *
     * @return void
     */
    public function test_bootstrap_defers_folder_download_to_manager(): void
    {
        Bootstrap::onInit();

        $this->assertSame(
            1,
            has_action('admin_post_' . FolderDownloadController::ACTION, [Ctrl::getInstance(), 'registerDownloadController'])
        );
    }

    /**
     * Test the weekly safety-net recount is scheduled once.
     *
     * @return void
     */
    public function test_ensureRecurringRecalculate_schedules_weekly_event(): void
    {
        Bootstrap::ensureRecurringRecalculate();
        $first = wp_next_scheduled(CountersRecalculator::RECURRING_CRON_ACTION);
        Bootstrap::ensureRecurringRecalculate();

        $this->assertIsInt($first);
        $this->assertSame(
            $first,
            wp_next_scheduled(CountersRecalculator::RECURRING_CRON_ACTION)
        );
    }
}
