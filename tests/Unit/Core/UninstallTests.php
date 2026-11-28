<?php

/**
 * Tests for Uninstall class
 *
 * @package FoldSnap\Tests\Unit\Core
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Unit\Core;

use FoldSnap\Core\Uninstall;
use FoldSnap\Models\FolderModel;
use FoldSnap\Models\RootCountersModel;
use FoldSnap\Services\AttachmentStorageService;
use FoldSnap\Services\CountersRecalculator;
use FoldSnap\Services\TaxonomyService;
use FoldSnap\Services\UserPreferencesService;
use WP_UnitTestCase;

class UninstallTests extends WP_UnitTestCase
{
    /**
     * Uninstall reaches sites beyond the default query limit without deleting media.
     *
     * @group multisite
     *
     * @return void
     */
    public function test_uninstall_cleans_more_than_one_hundred_sites_and_preserves_media(): void
    {
        if (!is_multisite()) {
            $this->markTestSkipped('Requires multisite.');
        }
        $originalSite = get_current_blog_id();
        $sites        = [];
        try {
            for ($index = 0; $index < 101; ++$index) {
                $siteId = self::factory()->blog->create();
                $this->assertIsInt($siteId);
                $sites[] = $siteId;
                update_blog_option($siteId, 'foldsnap_opt_setting_a', 'remove');
                update_blog_option($siteId, 'unrelated_option', 'keep');
            }
            $lastSite = $sites[100];
            $this->assertNotContains($lastSite, get_sites(['fields' => 'ids']));
            switch_to_blog($lastSite);
            try {
                $attachmentId = self::factory()->attachment->create();
                update_post_meta($attachmentId, AttachmentStorageService::META_ORIGINAL_SIZE, '10');
            } finally {
                restore_current_blog();
            }

            Uninstall::run();

            $this->assertSame($originalSite, get_current_blog_id());
            foreach ($sites as $siteId) {
                $this->assertFalse(get_blog_option($siteId, 'foldsnap_opt_setting_a'));
                $this->assertSame('keep', get_blog_option($siteId, 'unrelated_option'));
            }
            switch_to_blog($lastSite);
            try {
                $this->assertSame('attachment', get_post_type($attachmentId));
                $this->assertSame('', get_post_meta($attachmentId, AttachmentStorageService::META_ORIGINAL_SIZE, true));
            } finally {
                restore_current_blog();
            }
        } finally {
            foreach ($sites as $siteId) {
                wp_delete_site($siteId);
            }
        }
    }

    /**
     * Tear down test environment
     *
     * @return void
     */
    public function tearDown(): void
    {
        delete_option('foldsnap_opt_setting_a');
        delete_option('foldsnap_opt_setting_b');
        delete_option('unrelated_option');
        delete_transient('foldsnap_cache_data');
        delete_transient('foldsnap_another');
        delete_transient('other_plugin_transient');
        wp_clear_scheduled_hook(CountersRecalculator::CRON_ACTION);
        wp_clear_scheduled_hook(CountersRecalculator::RECURRING_CRON_ACTION);

        parent::tearDown();
    }

    /**
     * Test run deletes plugin options
     *
     * @return void
     */
    public function test_run_deletes_plugin_options(): void
    {
        update_option('foldsnap_opt_setting_a', 'value_a');
        update_option('foldsnap_opt_setting_b', 'value_b');

        Uninstall::run();

        $this->assertFalse(get_option('foldsnap_opt_setting_a'));
        $this->assertFalse(get_option('foldsnap_opt_setting_b'));
    }

    /**
     * Test run preserves unrelated options
     *
     * @return void
     */
    public function test_run_preserves_unrelated_options(): void
    {
        update_option('unrelated_option', 'keep_me');
        update_option('foldsnap_opt_setting_a', 'delete_me');

        Uninstall::run();

        $this->assertSame('keep_me', get_option('unrelated_option'));
    }

    /**
     * Test run deletes plugin transients
     *
     * @return void
     */
    public function test_run_deletes_plugin_transients(): void
    {
        set_transient('foldsnap_cache_data', 'cached_value', 3600);
        set_transient('foldsnap_another', 'another_value', 3600);

        Uninstall::run();

        $this->assertFalse(get_transient('foldsnap_cache_data'));
        $this->assertFalse(get_transient('foldsnap_another'));
    }

    /**
     * Test run preserves unrelated transients
     *
     * @return void
     */
    public function test_run_preserves_unrelated_transients(): void
    {
        set_transient('other_plugin_transient', 'keep_me', 3600);
        set_transient('foldsnap_cache_data', 'delete_me', 3600);

        Uninstall::run();

        $this->assertSame('keep_me', get_transient('other_plugin_transient'));
    }

    /**
     * Test run deletes both options and transients together
     *
     * @return void
     */
    public function test_run_deletes_both_options_and_transients(): void
    {
        update_option('foldsnap_opt_setting_a', 'opt_value');
        set_transient('foldsnap_cache_data', 'trans_value', 3600);

        Uninstall::run();

        $this->assertFalse(get_option('foldsnap_opt_setting_a'));
        $this->assertFalse(get_transient('foldsnap_cache_data'));
    }

    /**
     * Test run does not fail when no plugin data exists
     *
     * @return void
     */
    public function test_run_does_not_fail_when_no_plugin_data_exists(): void
    {
        Uninstall::run();

        $this->assertFalse(get_option(RootCountersModel::OPTION_NAME));
        $this->assertFalse(get_option('foldsnap_opt_example'));
    }

    /**
     * Test uninstall deletes folder terms and their metadata.
     *
     * @return void
     */
    public function test_run_deletes_folder_terms_and_meta(): void
    {
        TaxonomyService::register();
        $term = wp_insert_term('Delete me', TaxonomyService::TAXONOMY_NAME);
        $this->assertIsArray($term);
        $termId = (int) $term['term_id'];
        update_term_meta($termId, FolderModel::META_COLOR, '#ff0000');

        Uninstall::run();

        $this->assertNull(term_exists($termId, TaxonomyService::TAXONOMY_NAME));
        $this->assertSame('', get_term_meta($termId, FolderModel::META_COLOR, true));
    }

    /**
     * Test uninstall removes per-user preferences.
     *
     * @return void
     */
    public function test_run_deletes_user_preferences(): void
    {
        $userId = self::factory()->user->create();
        update_user_meta($userId, UserPreferencesService::META_KEY, ['allMedia' => true]);

        Uninstall::run();

        $this->assertSame('', get_user_meta($userId, UserPreferencesService::META_KEY, true));
    }

    /**
     * Test uninstall removes persisted attachment storage metrics.
     *
     * @return void
     */
    public function test_run_deletes_attachment_storage_metrics(): void
    {
        $attachmentId = self::factory()->attachment->create();
        update_post_meta($attachmentId, AttachmentStorageService::META_ORIGINAL_SIZE, '10');
        update_post_meta($attachmentId, AttachmentStorageService::META_DISK_FILE_COUNT, '2');
        update_post_meta($attachmentId, AttachmentStorageService::META_DISK_SIZE, '20');

        Uninstall::run();

        $this->assertSame('', get_post_meta($attachmentId, AttachmentStorageService::META_ORIGINAL_SIZE, true));
        $this->assertSame('', get_post_meta($attachmentId, AttachmentStorageService::META_DISK_FILE_COUNT, true));
        $this->assertSame('', get_post_meta($attachmentId, AttachmentStorageService::META_DISK_SIZE, true));
    }

    /**
     * Test uninstall clears both counter cron hooks.
     *
     * @return void
     */
    public function test_run_clears_counter_crons(): void
    {
        wp_schedule_single_event(time() + 60, CountersRecalculator::CRON_ACTION);
        wp_schedule_event(time() + 60, 'weekly', CountersRecalculator::RECURRING_CRON_ACTION);

        Uninstall::run();

        $this->assertFalse(wp_next_scheduled(CountersRecalculator::CRON_ACTION));
        $this->assertFalse(wp_next_scheduled(CountersRecalculator::RECURRING_CRON_ACTION));
    }

    /**
     * Test run cleans up grouped models and recalculation state.
     *
     * @return void
     */
    public function test_run_deletes_counter_options(): void
    {
        update_option(RootCountersModel::OPTION_NAME, '{}');
        update_option('foldsnap_opt_example', []);
        update_option(CountersRecalculator::OPT_INITIALIZED, '1');
        update_option(CountersRecalculator::OPT_STORAGE_INITIALIZED, '1');
        update_option(CountersRecalculator::OPT_STACK, [1, 2, 3]);

        Uninstall::run();

        $this->assertFalse(get_option(RootCountersModel::OPTION_NAME));
        $this->assertFalse(get_option('foldsnap_opt_example'));
        $this->assertFalse(get_option(CountersRecalculator::OPT_INITIALIZED));
        $this->assertFalse(get_option(CountersRecalculator::OPT_STORAGE_INITIALIZED));
        $this->assertFalse(get_option(CountersRecalculator::OPT_STACK));
    }
}
