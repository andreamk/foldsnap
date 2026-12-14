<?php

/**
 * Eligibility and persistence of the administration feedback request.
 *
 * @package FoldSnap\Tests\Feature\Services
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Feature\Services;

use FoldSnap\Controllers\EntryPoints\FeedbackNoticeController;
use FoldSnap\Services\FeedbackNotice;
use FoldSnap\Services\TaxonomyService;
use FoldSnap\Services\UserPreferencesService;
use FoldSnap\Tests\TestsUtils\RestTestHelper;
use WP_REST_Request;
use WP_UnitTestCase;

class FeedbackNoticeTests extends WP_UnitTestCase
{
    /**
     * Only an explicit preference update dismisses the invitation for this administrator.
     *
     * @return void
     */
    public function test_explicit_dismissal(): void
    {
        update_option(FeedbackNotice::INSTALLED_AT, time() - WEEK_IN_SECONDS);
        self::factory()->term->create(['taxonomy' => TaxonomyService::TAXONOMY_NAME]);
        RestTestHelper::resetServer();
        $preferences = new UserPreferencesService();
        foreach (['first', 'second'] as $login) {
            wp_set_current_user(self::factory()->user->create(['role' => 'administrator', 'user_login' => $login]));
            $admin = get_current_user_id();
            $preferences->set($admin, 'pinnedFolders', [42]);
            update_option('foldsnap_opt_feedback_shown_' . $admin, 1);
            $this->assertTrue(FeedbackNotice::shouldShow());
            $this->assertTrue(FeedbackNotice::shouldShow());
            $this->assertFalse($preferences->get($admin, 'feedbackDismissed'));

            $request = new WP_REST_Request('PUT', '/foldsnap/v1/preferences/feedbackDismissed');
            $request->set_param('value', true);
            $this->assertSame(200, rest_do_request($request)->get_status());
            $this->assertTrue($preferences->get($admin, 'feedbackDismissed'));
            $this->assertSame([42], $preferences->get($admin, 'pinnedFolders'));
            $this->assertFalse(FeedbackNotice::shouldShow());
        }
    }

    /**
     * Missing dates start a week once. Empty trees and editors never consume the notice.
     *
     * @return void
     */
    public function test_eligibility(): void
    {
        $admin = self::factory()->user->create(['role' => 'administrator']);
        wp_set_current_user($admin);
        delete_option(FeedbackNotice::INSTALLED_AT);
        FeedbackNotice::recordInstallation();
        $this->assertFalse(FeedbackNotice::shouldShow());
        $weekAgo = time() - WEEK_IN_SECONDS;
        update_option(FeedbackNotice::INSTALLED_AT, $weekAgo);
        FeedbackNotice::recordInstallation();
        $this->assertSame($weekAgo, (int) get_option(FeedbackNotice::INSTALLED_AT));
        $this->assertFalse(FeedbackNotice::shouldShow());
        self::factory()->term->create(['taxonomy' => TaxonomyService::TAXONOMY_NAME]);
        wp_set_current_user(self::factory()->user->create(['role' => 'editor']));
        $this->assertFalse(FeedbackNotice::shouldShow());
        wp_set_current_user($admin);
        update_option(FeedbackNotice::INSTALLED_AT, time() - DAY_IN_SECONDS);
        $this->assertFalse(FeedbackNotice::shouldShow());
        update_option(FeedbackNotice::INSTALLED_AT, $weekAgo);
        $this->assertTrue(FeedbackNotice::shouldShow());
    }

    /**
     * A recipient must have permission to persist dismissal.
     *
     * @return void
     */
    public function test_dismissal_permission(): void
    {
        $admin = self::factory()->user->create_and_get(['role' => 'administrator']);
        $admin->add_cap('upload_files', false);
        wp_set_current_user($admin->ID);
        update_option(FeedbackNotice::INSTALLED_AT, time() - WEEK_IN_SECONDS);
        self::factory()->term->create(['taxonomy' => TaxonomyService::TAXONOMY_NAME]);
        $this->assertTrue(current_user_can('install_plugins'));
        $this->assertTrue(current_user_can('manage_options'));
        $this->assertFalse(FeedbackNotice::shouldShow());
    }

    /**
     * Enqueue the invitation only on non-editor site management screens.
     *
     * @return void
     */
    public function test_notice_screens(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        update_option(FeedbackNotice::INSTALLED_AT, time() - WEEK_IN_SECONDS);
        self::factory()->term->create(['taxonomy' => TaxonomyService::TAXONOMY_NAME]);
        $previous   = get_current_screen();
        $controller = FeedbackNoticeController::getInstance();
        $render     = [
            $controller,
            'render',
        ];
        try {
            foreach (['post', 'dashboard-network', 'dashboard-user', 'dashboard'] as $screen) {
                set_current_screen($screen);
                $controller->prepare();
                $eligible = 'dashboard' === $screen;
                $this->assertSame($eligible, false !== has_action('all_admin_notices', $render), $screen);
                $this->assertSame($eligible, wp_script_is('foldsnap-feedback'), $screen);
                $this->assertSame($eligible, wp_style_is('foldsnap-feedback'), $screen);
            }
            remove_action('all_admin_notices', $render);
            wp_dequeue_script('foldsnap-feedback');
            wp_dequeue_style('foldsnap-feedback');
            get_current_screen()->is_block_editor(true);
            $controller->prepare();
            $this->assertFalse(has_action('all_admin_notices', $render));
            $this->assertFalse(wp_script_is('foldsnap-feedback'));
            $this->assertFalse(wp_style_is('foldsnap-feedback'));
        } finally {
            get_current_screen()->is_block_editor(false);
            remove_action('all_admin_notices', $render);
            wp_dequeue_script('foldsnap-feedback');
            wp_dequeue_style('foldsnap-feedback');
            set_current_screen($previous ?? 'front');
        }
    }

    /**
     * A network administrator has independent shortcuts and invitations on each site.
     *
     * @group multisite
     *
     * @return void
     */
    public function test_site_isolation(): void
    {
        if (!is_multisite()) {
            $this->markTestSkipped('Requires multisite.');
        }
        $admin = self::factory()->user->create(['role' => 'administrator']);
        grant_super_admin($admin);
        wp_set_current_user($admin);
        $preferences = new UserPreferencesService();
        try {
            $folder = self::factory()->term->create(['taxonomy' => TaxonomyService::TAXONOMY_NAME]);
            $preferences->set($admin, 'pinnedFolders', [$folder]);
            update_option(FeedbackNotice::INSTALLED_AT, time() - WEEK_IN_SECONDS);
            $this->assertTrue(FeedbackNotice::shouldShow());
            $preferences->set($admin, 'feedbackDismissed', true);
            $this->assertFalse(FeedbackNotice::shouldShow());
            switch_to_blog(self::factory()->blog->create());
            try {
                $this->assertSame([], $preferences->get($admin, 'pinnedFolders'));
                $this->assertFalse(FeedbackNotice::shouldShow());
                self::factory()->term->create(['taxonomy' => TaxonomyService::TAXONOMY_NAME]);
                update_option(FeedbackNotice::INSTALLED_AT, time() - WEEK_IN_SECONDS);
                $this->assertTrue(FeedbackNotice::shouldShow());
            } finally {
                restore_current_blog();
            }
            $this->assertFalse(FeedbackNotice::shouldShow());
            $this->assertSame([$folder], $preferences->get($admin, 'pinnedFolders'));
        } finally {
            revoke_super_admin($admin);
        }
    }
}
