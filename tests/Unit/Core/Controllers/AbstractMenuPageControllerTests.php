<?php

/**
 * Tests for AbstractMenuPageController using TestController
 *
 * @package FoldSnap\Tests\Unit\Core\Controllers
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Unit\Core\Controllers;

use FoldSnap\Core\Controllers\AbstractMenuPageController;
use FoldSnap\Core\Controllers\SubMenuItem;
use FoldSnap\Tests\TestsUtils\TestController;
use FoldSnap\Tests\TestsUtils\ReflectionTestHelper;
use FoldSnap\Core\Controllers\Ctrl;
use FoldSnap\Core\Views\View;
use RuntimeException;
use WP_UnitTestCase;

class AbstractMenuPageControllerTests extends WP_UnitTestCase
{
    private TestController $controller;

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

        $this->controller = TestController::create();
    }

    /**
     * Test is instance of abstract menu page controller
     *
     * @return void
     */
    public function test_is_instance_of_abstract_menu_page_controller(): void
    {
        $this->assertInstanceOf(AbstractMenuPageController::class, $this->controller);
    }

    /**
     * Test isMainPage returns true when no parent slug
     *
     * @return void
     */
    public function test_isMainPage_returns_true_when_no_parent_slug(): void
    {
        $ctrl = TestController::create('test-main', 'Main', 'Main', 'manage_options', '');

        $this->assertTrue($ctrl->isMainPage());
    }

    /**
     * Test isMainPage returns false when has parent slug
     *
     * @return void
     */
    public function test_isMainPage_returns_false_when_has_parent_slug(): void
    {
        $ctrl = TestController::create('test-sub', 'Sub', 'Sub', 'manage_options', 'upload.php');

        $this->assertFalse($ctrl->isMainPage());
    }

    /**
     * Test getPosition returns configured value
     *
     * @return void
     */
    public function test_getPosition_returns_configured_value(): void
    {
        $ctrl = TestController::create('test-pos', 'Page', 'Menu', 'manage_options', '', 75);

        $this->assertSame(75, $ctrl->getPosition());
    }

    /**
     * Test getPosition returns default 50
     *
     * @return void
     */
    public function test_getPosition_returns_default_50(): void
    {
        $this->assertSame(50, $this->controller->getPosition());
    }

    /**
     * Test getSlug returns configured slug
     *
     * @return void
     */
    public function test_getSlug_returns_configured_slug(): void
    {
        $ctrl = TestController::create('custom-slug');

        $this->assertSame('custom-slug', $ctrl->getSlug());
    }

    /**
     * Test getMenuLink contains slug
     *
     * @return void
     */
    public function test_getMenuLink_contains_slug(): void
    {
        $link = $this->controller->getMenuLink();

        $this->assertStringContainsString('page=test-page', $link);
    }

    /**
     * Test getMenuLink with path
     *
     * @return void
     */
    public function test_getMenuLink_with_path(): void
    {
        $link = $this->controller->getMenuLink(['settings']);

        $this->assertStringContainsString('page=test-page', $link);
        $this->assertStringContainsString('path=settings', $link);
    }

    /**
     * Test getMenuLink with nested path
     *
     * @return void
     */
    public function test_getMenuLink_with_nested_path(): void
    {
        $link = $this->controller->getMenuLink(['settings', 'advanced']);

        $this->assertStringContainsString('path=settings%2Fadvanced', $link);
    }

    /**
     * Test getMenuLink with extra data
     *
     * @return void
     */
    public function test_getMenuLink_with_extra_data(): void
    {
        $link = $this->controller->getMenuLink([], ['foo' => 'bar']);

        $this->assertStringContainsString('foo=bar', $link);
    }

    /**
     * Test getPageUrl contains slug
     *
     * @return void
     */
    public function test_getPageUrl_contains_slug(): void
    {
        $url = $this->controller->getPageUrl();

        $this->assertStringContainsString('page=test-page', $url);
    }

    /**
     * Test registerMenu returns string for top level page
     *
     * @return void
     */
    public function test_registerMenu_returns_string_for_top_level_page(): void
    {
        $ctrl   = TestController::create('test-toplevel', 'Top', 'Top', 'manage_options', '');
        $result = $ctrl->registerMenu();

        $this->assertIsString($result);
        $this->assertNotEmpty($result);
    }

    /**
     * Test registerMenu returns string for submenu page
     *
     * @return void
     */
    public function test_registerMenu_returns_string_for_submenu_page(): void
    {
        $ctrl   = TestController::create('test-submenu', 'Sub', 'Sub', 'manage_options', 'upload.php');
        $result = $ctrl->registerMenu();

        $this->assertIsString($result);
        $this->assertNotEmpty($result);
    }

    /**
     * Test registerMenu sets menu hook suffix
     *
     * @return void
     */
    public function test_registerMenu_sets_menu_hook_suffix(): void
    {
        $this->controller->registerMenu();

        $this->assertIsString($this->controller->getMenuHookSuffix());
    }

    /**
     * Test registerMenu returns false for unauthorized user
     *
     * @return void
     */
    public function test_registerMenu_returns_false_for_unauthorized_user(): void
    {
        $userId = self::factory()->user->create(['role' => 'subscriber']);
        wp_set_current_user($userId);

        $ctrl = TestController::create('test-noauth', 'Page', 'Menu', 'manage_options');

        $this->assertFalse($ctrl->registerMenu());
    }

    /**
     * Test registerMenu returns false when menu label is empty
     *
     * @return void
     */
    public function test_registerMenu_returns_false_when_menu_label_is_empty(): void
    {
        $ctrl = TestController::create('test-nolabel', 'Page', '', 'manage_options');

        $this->assertFalse($ctrl->registerMenu());
    }

    /**
     * Test registerMenu returns false for user without capability
     *
     * @return void
     */
    public function test_registerMenu_returns_false_for_user_without_capability(): void
    {
        $userId = self::factory()->user->create(['role' => 'subscriber']);
        wp_set_current_user($userId);

        $ctrl = TestController::create('test-nocap', 'Page', 'Menu', 'manage_options');

        $this->assertFalse($ctrl->registerMenu());
    }

    /**
     * Test getMenuHookSuffix returns false before register
     *
     * @return void
     */
    public function test_getMenuHookSuffix_returns_false_before_register(): void
    {
        $this->assertFalse($this->controller->getMenuHookSuffix());
    }

    /**
     * Test getMenuHookSuffix returns string after register
     *
     * @return void
     */
    public function test_getMenuHookSuffix_returns_string_after_register(): void
    {
        $this->controller->registerMenu();

        $this->assertIsString($this->controller->getMenuHookSuffix());
    }

    /**
     * Test resetMenuHookSuffix resets to false
     *
     * @return void
     */
    public function test_resetMenuHookSuffix_resets_to_false(): void
    {
        $this->controller->registerMenu();
        $this->assertIsString($this->controller->getMenuHookSuffix());

        $this->controller->resetMenuHookSuffix();
        $this->assertFalse($this->controller->getMenuHookSuffix());
    }

    /**
     * Test isEnabled returns true by default
     *
     * @return void
     */
    public function test_isEnabled_returns_true_by_default(): void
    {
        $this->assertTrue($this->controller->isEnabled());
    }

    /**
     * Test getActions returns empty array by default
     *
     * @return void
     */
    public function test_getActions_returns_empty_array_by_default(): void
    {
        $this->assertSame([], $this->controller->getActions());
    }

    /**
     * Test getActionByKey returns false when no actions
     *
     * @return void
     */
    public function test_getActionByKey_returns_false_when_no_actions(): void
    {
        $this->assertFalse($this->controller->getActionByKey('nonexistent'));
    }

    /**
     * Test isCurrentPage returns false when no page param
     *
     * @return void
     */
    public function test_isCurrentPage_returns_false_when_no_page_param(): void
    {
        $this->assertFalse($this->controller->isCurrentPage());
    }

    /**
     * Test registerMenu with upload files capability
     *
     * @return void
     */
    public function test_registerMenu_with_upload_files_capability(): void
    {
        $ctrl   = TestController::create('test-upload', 'Upload', 'Upload', 'upload_files');
        $result = $ctrl->registerMenu();

        $this->assertIsString($result);
    }

    /**
     * Test registerMenu with upload files capability denied for subscriber
     *
     * @return void
     */
    public function test_registerMenu_with_upload_files_capability_denied_for_subscriber(): void
    {
        $userId = self::factory()->user->create(['role' => 'subscriber']);
        wp_set_current_user($userId);

        $ctrl = TestController::create('test-upload-denied', 'Upload', 'Upload', 'upload_files');

        $this->assertFalse($ctrl->registerMenu());
    }
    /** @return void */
    public function test_resolves_four_registered_navigation_levels(): void
    {
        add_filter('foldsnap_sub_menu_items_test-page', static fn(): array => [
            new SubMenuItem('settings'),
            new SubMenuItem('media', '', 'settings'),
            new SubMenuItem('folders', '', 'settings/media'),
            new SubMenuItem('display', '', 'settings/media/folders'),
        ]);
        $_GET['path'] = 'settings/media/folders/display';
        try {
            $this->assertSame(['settings', 'media', 'folders', 'display'], $this->controller->getCurrentPath());
        } finally {
            unset($_GET['path']);
        }
    }

    /** @return void */
    public function test_defaults_follow_accessible_children_and_full_parent_paths(): void
    {
        add_filter('foldsnap_sub_menu_items_test-page', static fn(): array => [
            new SubMenuItem('restricted', '', '', false),
            new SubMenuItem('settings'),
            new SubMenuItem('media', '', 'settings'),
            new SubMenuItem('display', '', 'settings/media'),
            new SubMenuItem('other'),
            new SubMenuItem('media', '', 'other'),
            new SubMenuItem('unrelated', '', 'other/media'),
        ]);
        add_filter('foldsnap_default_path_segment_test-page', static fn($default, string $parent): string => $parent === '' ? 'other' : 'media', 10, 2);
        $this->assertSame(['other', 'media', 'unrelated'], $this->controller->getCurrentPath());

        $_GET['path'] = 'settings';
        try {
            $this->assertSame(['settings', 'media', 'display'], $this->controller->getCurrentPath());
        } finally {
            unset($_GET['path']);
        }
    }

    /**
     * @dataProvider invalidNavigationProvider
     *
     * @param string $path Requested navigation path.
     * @param int    $code Expected HTTP response.
     *
     * @return void
     */
    public function test_rejects_unknown_paths_and_denied_ancestors(string $path, int $code): void
    {
        add_filter('foldsnap_sub_menu_items_test-page', static fn(): array => [
            new SubMenuItem('settings'),
            new SubMenuItem('media', '', 'settings'),
            new SubMenuItem('restricted', '', '', false),
            new SubMenuItem('allowed', '', 'restricted'),
        ]);
        add_filter('wp_die_handler', static function (): callable {
            return static function ($message, $title, $args): void {
                throw new RuntimeException((string) $message, $args['response'] ?? 500);
            };
        });
        $_GET['path'] = $path;
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode($code);
        try {
            $this->controller->getCurrentPath();
        } finally {
            unset($_GET['path']);
        }
    }

    /** @return array<string,array{string,int}> */
    public static function invalidNavigationProvider(): array
    {
        return [
            'unknown child'   => [
                'settings/missing',
                404,
            ],
            'skipped parent'  => [
                'media',
                404,
            ],
            'denied ancestor' => [
                'restricted/allowed',
                403,
            ],
            'empty segment'   => [
                'settings//media',
                404,
            ],
            'traversal'       => [
                'settings/../media',
                404,
            ],
        ];
    }

    /** @return void */
    public function test_renders_navigation_and_current_links_at_every_depth(): void
    {
        add_filter('foldsnap_menu_pages', fn(): array => [$this->controller]);
        add_filter('foldsnap_sub_menu_items_test-page', static fn(): array => [
            new SubMenuItem('settings', 'Settings'),
            new SubMenuItem('media', 'Media', 'settings'),
            new SubMenuItem('folders', 'Folders', 'settings/media'),
            new SubMenuItem('display', 'Display', 'settings/media/folders'),
            new SubMenuItem('restricted', 'Hidden', 'settings/media/folders', false),
        ]);
        $_GET['page'] = 'test-page';
        $_GET['path'] = 'settings/media/folders/display';
        $view         = View::getInstance();
        $originalData = $view->getGlobalData();
        try {
            ReflectionTestHelper::invokeMethod($this->controller, 'setTemplateData');
            $html = $view->render('parts/navigation', [], false);
            $this->assertSame(4, substr_count($html, '<nav '));
            $this->assertSame(4, substr_count($html, 'nav-tab-active'));
            $this->assertStringContainsString('path=settings%2Fmedia%2Ffolders%2Fdisplay', $html);
            $this->assertStringNotContainsString('Hidden', $html);
            $this->assertSame(
                $this->controller->getMenuLink(['settings', 'media', 'folders', 'display'], ['action' => 'save']),
                Ctrl::getCurrentLink(['action' => 'save'])
            );
            $this->assertTrue(Ctrl::isCurrentPage('test-page', ['settings', 'media', 'folders']));
            $this->assertFalse(Ctrl::isCurrentPage('test-page', ['settings', 'other']));
            $this->assertSame('foldsnap_id_test-page_settings_media_folders_display', Ctrl::getUniqueIdOfCurrentPage());
        } finally {
            unset($_GET['page'], $_GET['path']);
            ReflectionTestHelper::setProperty($view, 'globalData', $originalData);
        }
    }
}
