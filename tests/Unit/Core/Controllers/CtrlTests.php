<?php

/**
 * Tests for Ctrl class
 *
 * @package FoldSnap\Tests\Unit\Core\Controllers
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Unit\Core\Controllers;

use FoldSnap\Core\Controllers\Ctrl;
use FoldSnap\Tests\TestsUtils\TestController;
use InvalidArgumentException;
use WP_UnitTestCase;

class CtrlTests extends WP_UnitTestCase
{
    /**
     * Set up test environment
     *
     * @return void
     */
    public function setUp(): void
    {
        parent::setUp();

        $userId = self::factory()->user->create(['role' => 'administrator']);
        wp_set_current_user($userId);
    }

    /**
     * Test getInstance returns same instance
     *
     * @return void
     */
    public function test_getInstance_returns_same_instance(): void
    {
        $this->assertSame(
            Ctrl::getInstance(),
            Ctrl::getInstance()
        );
    }

    /**
     * Test getPageUniqueId with page only
     *
     * @return void
     */
    public function test_getPageUniqueId_with_page_only(): void
    {
        $this->assertSame('foldsnap_id_main', Ctrl::getPageUniqueId('main'));
    }

    /**
     * Test getPageUniqueId with page and path
     *
     * @return void
     */
    public function test_getPageUniqueId_with_page_and_path(): void
    {
        $this->assertSame('foldsnap_id_main_settings', Ctrl::getPageUniqueId('main', ['settings']));
    }

    /**
     * Test getPageUniqueId with all levels
     *
     * @return void
     */
    public function test_getPageUniqueId_with_all_levels(): void
    {
        $this->assertSame(
            'foldsnap_id_main_settings_advanced',
            Ctrl::getPageUniqueId('main', ['settings', 'advanced'])
        );
    }

    /**
     * Test getPageUniqueId ignores empty path
     *
     * @return void
     */
    public function test_getPageUniqueId_ignores_empty_path(): void
    {
        $this->assertSame('foldsnap_id_main', Ctrl::getPageUniqueId('main', []));
    }

    /**
     * Test getPageUniqueId supports arbitrary depth
     *
     * @return void
     */
    public function test_getPageUniqueId_supports_arbitrary_depth(): void
    {
        $this->assertSame('foldsnap_id_main_a_b_c_d', Ctrl::getPageUniqueId('main', ['a', 'b', 'c', 'd']));
    }

    /**
     * Test getMenuLink relative contains page
     *
     * @return void
     */
    public function test_getMenuLink_relative_contains_page(): void
    {
        $link = Ctrl::getMenuLink('foldsnap');

        $this->assertStringContainsString('admin.php', $link);
        $this->assertStringContainsString('page=foldsnap', $link);
    }

    /**
     * Test getMenuLink with path
     *
     * @return void
     */
    public function test_getMenuLink_with_path(): void
    {
        $link = Ctrl::getMenuLink('foldsnap', ['settings', 'advanced']);

        $this->assertStringContainsString('page=foldsnap', $link);
        $this->assertStringContainsString('path=settings%2Fadvanced', $link);
    }

    /**
     * Test getMenuLink with extra data
     *
     * @return void
     */
    public function test_getMenuLink_with_extra_data(): void
    {
        $link = Ctrl::getMenuLink('foldsnap', [], ['custom' => 'val']);

        $this->assertStringContainsString('custom=val', $link);
    }

    /**
     * Test getMenuLink absolute contains full url
     *
     * @return void
     */
    public function test_getMenuLink_absolute_contains_full_url(): void
    {
        $link = Ctrl::getMenuLink('foldsnap', [], [], false);

        $this->assertStringContainsString('http', $link);
        $this->assertStringContainsString('admin.php', $link);
    }

    /**
     * FoldSnap links must stay in the current site's administration.
     *
     * @return void
     */
    public function test_menu_links_target_site_administration(): void
    {
        $this->assertSame(
            admin_url('admin.php', 'relative') . '?page=foldsnap',
            Ctrl::getMenuLink('foldsnap')
        );
        $this->assertSame(
            admin_url('admin.php') . '?page=foldsnap',
            Ctrl::getMenuLink('foldsnap', [], [], false)
        );
    }

    /**
     * Site URLs must follow the active blog rather than the network root.
     *
     * @group multisite
     *
     * @return void
     */
    public function test_site_context_follows_the_current_blog(): void
    {
        $this->skipWithoutMultisite();
        switch_to_blog(self::factory()->blog->create());

        try {
            $this->assertSame('admin_menu', Ctrl::getInstance()->getMenuHook());
            $this->assertSame(
                admin_url('admin.php') . '?page=foldsnap',
                Ctrl::getMenuLink('foldsnap', [], [], false)
            );
            $this->assertSame(
                admin_url('admin.php', 'relative') . '?page=foldsnap',
                Ctrl::getMenuLink('foldsnap')
            );
        } finally {
            restore_current_blog();
        }
    }

    /** @return void */
    public function test_menu_page_registry_includes_filtered_pages(): void
    {
        $page    = TestController::create('extra-tools');
        $addPage = static fn(array $pages): array => array_merge($pages, [$page]);
        add_filter('foldsnap_menu_pages', $addPage);

        try {
            $pages = Ctrl::getMenuPages();
            $this->assertSame('foldsnap', $pages[0]->getSlug());
            $this->assertContains($page, $pages);
            $this->assertSame('foldsnap_id_tools', Ctrl::getPageUniqueId('tools'));
        } finally {
            remove_filter('foldsnap_menu_pages', $addPage);
        }
    }

    /**
     * Test getMenuPages returns main page controller
     *
     * @return void
     */
    public function test_getMenuPages_returns_main_page_controller(): void
    {
        $pages = Ctrl::getMenuPages();

        $this->assertNotEmpty($pages);
        $this->assertSame('foldsnap', $pages[0]->getSlug());
    }

    /**
     * Test getPageControlleBySlug returns controller for valid slug
     *
     * @return void
     */
    public function test_getPageControlleBySlug_returns_controller_for_valid_slug(): void
    {
        $controller = Ctrl::getPageControlleBySlug('foldsnap');

        $this->assertNotFalse($controller);
        $this->assertSame('foldsnap', $controller->getSlug());
    }

    /**
     * Test getPageControlleBySlug returns false for invalid slug
     *
     * @return void
     */
    public function test_getPageControlleBySlug_returns_false_for_invalid_slug(): void
    {
        $this->assertFalse(Ctrl::getPageControlleBySlug('nonexistent'));
    }

    /**
     * Test getAction returns false when no action set
     *
     * @return void
     */
    public function test_getAction_returns_false_when_no_action_set(): void
    {
        $this->assertFalse(Ctrl::getAction());
    }
    /** @return void */
    public function test_navigation_arguments_cannot_be_replaced_by_extra_data(): void
    {
        $url = Ctrl::getMenuLink('foldsnap', ['settings', 'media'], ['page' => 'other', 'path' => 'wrong', 'action' => 'save']);
        $this->assertStringContainsString('page=foldsnap', $url);
        $this->assertStringContainsString('path=settings%2Fmedia', $url);
        $this->assertStringContainsString('action=save', $url);
        $this->assertStringNotContainsString('path=', Ctrl::getMenuLink('foldsnap', [], ['path' => 'wrong']));
    }

    /** @return void */
    public function test_link_builder_rejects_slashes_inside_a_segment(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Ctrl::getMenuLink('foldsnap', ['settings/media']);
    }
}
