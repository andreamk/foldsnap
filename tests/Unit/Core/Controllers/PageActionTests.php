<?php

/**
 * Tests for PageAction class
 *
 * @package FoldSnap\Tests\Unit\Core\Controllers
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Unit\Core\Controllers;

use FoldSnap\Core\Controllers\Ctrl;
use FoldSnap\Core\Controllers\PageAction;
use Exception;
use WP_UnitTestCase;

class PageActionTests extends WP_UnitTestCase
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
     * Test constructor throws for empty key
     *
     * @return void
     */
    public function test_constructor_throws_for_empty_key(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage("action key can't be empty");

        new PageAction('', fn() => [], 'foldsnap');
    }

    /**
     * Test constructor throws for empty page
     *
     * @return void
     */
    public function test_constructor_throws_for_empty_page(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage("page slug can't be empty");

        new PageAction('my_action', fn() => [], '');
    }

    /**
     * Test constructor sets properties
     *
     * @return void
     */
    public function test_constructor_sets_properties(): void
    {
        $action = new PageAction('save', fn() => [], 'foldsnap', ['settings']);

        $this->assertSame('save', $action->getKey());
    }

    /**
     * Test getNonceKey includes slugs and action
     *
     * @return void
     */
    public function test_scoped_nonce_key(): void
    {
        $action = new PageAction('save', fn() => [], 'foldsnap', ['settings']);

        $this->assertSame('foldsnap_nonce_foldsnap_settings_save', $action->getNonceKey());
    }

    /**
     * Test getNonceKey replaces special chars
     *
     * @return void
     */
    public function test_normalized_nonce_key(): void
    {
        $action = new PageAction('do-save', fn() => [], 'fold.snap');

        $nonceKey = $action->getNonceKey();

        $this->assertStringNotContainsString('-', $nonceKey);
        $this->assertStringNotContainsString('.', $nonceKey);
    }

    /**
     * Test getNonce returns non empty string
     *
     * @return void
     */
    public function test_action_nonce(): void
    {
        $action = new PageAction('save', fn() => [], 'foldsnap');

        $nonce = $action->getNonce();

        $this->assertIsString($nonce);
        $this->assertNotEmpty($nonce);
    }

    /**
     * Test getBaseUrl contains page slug
     *
     * @return void
     */
    public function test_base_page_url(): void
    {
        $action = new PageAction('save', fn() => [], 'foldsnap', ['tab1']);

        $url = $action->getBaseUrl();

        $this->assertStringContainsString('page=foldsnap', $url);
        $this->assertStringContainsString('path=tab1', $url);
        $this->assertStringNotContainsString('action=', $url);
    }

    /**
     * Test getBaseUrl includes path
     *
     * @return void
     */
    public function test_nested_base_url(): void
    {
        $action = new PageAction('save', fn() => [], 'foldsnap', ['detail']);

        $url = $action->getBaseUrl();

        $this->assertStringContainsString('path=detail', $url);
    }

    /**
     * Test getUrl contains action and nonce
     *
     * @return void
     */
    public function test_signed_action_url(): void
    {
        $action = new PageAction('save', fn() => [], 'foldsnap');

        $url = $action->getUrl();

        $this->assertStringContainsString('action=save', $url);
        $this->assertStringContainsString('_wpnonce=', $url);
    }

    /**
     * Test getUrl includes extra data
     *
     * @return void
     */
    public function test_extra_url_data(): void
    {
        $action = new PageAction('save', fn() => [], 'foldsnap');

        $url = $action->getUrl(['custom' => 'value']);

        $this->assertStringContainsString('custom=value', $url);
    }

    /**
     * Test isPageOfCurrentAction matches when slugs match
     *
     * @return void
     */
    public function test_matching_page(): void
    {
        $action = new PageAction('save', fn() => [], 'foldsnap', ['settings']);

        $this->assertTrue($action->isPageOfCurrentAction('foldsnap', ['settings', 'advanced']));
    }

    /**
     * Test isPageOfCurrentAction returns false when slugs differ
     *
     * @return void
     */
    public function test_mismatched_page(): void
    {
        $action = new PageAction('save', fn() => [], 'foldsnap', ['settings']);

        $this->assertFalse($action->isPageOfCurrentAction('foldsnap', ['general']));
    }

    /**
     * Test isCurrentAction returns true for matching action and slugs
     *
     * @return void
     */
    public function test_matching_action(): void
    {
        $action = new PageAction('save', fn() => [], 'foldsnap', ['settings']);

        $this->assertTrue($action->isCurrentAction('foldsnap', ['settings'], 'save'));
    }

    /**
     * Test isCurrentAction returns false for different action key
     *
     * @return void
     */
    public function test_mismatched_action(): void
    {
        $action = new PageAction('save', fn() => [], 'foldsnap');

        $this->assertFalse($action->isCurrentAction('foldsnap', [], 'delete'));
    }

    /**
     * Test isCurrentAction checks path
     *
     * @return void
     */
    public function test_scoped_action(): void
    {
        $action = new PageAction('save', fn() => [], 'foldsnap', ['detail']);

        $this->assertTrue($action->isCurrentAction('foldsnap', ['detail'], 'save'));
        $this->assertFalse($action->isCurrentAction('foldsnap', ['other'], 'save'));
    }

    /**
     * Test isCurrentAction ignores path when not set
     *
     * @return void
     */
    public function test_unscoped_action(): void
    {
        $action = new PageAction('save', fn() => [], 'foldsnap');

        $this->assertTrue($action->isCurrentAction('foldsnap', ['anything'], 'save'));
    }

    /**
     * Test userCan returns true when capability is true
     *
     * @return void
     */
    public function test_unrestricted_action(): void
    {
        $action = new PageAction('save', fn() => [], 'foldsnap', [], true);

        $this->assertTrue($action->userCan());
    }

    /**
     * Test userCan checks capability string
     *
     * @return void
     */
    public function test_required_capability(): void
    {
        $action = new PageAction('save', fn() => [], 'foldsnap', [], 'manage_options');

        $this->assertTrue($action->userCan());
    }

    /**
     * Test userCan returns false for insufficient capability
     *
     * @return void
     */
    public function test_denied_action(): void
    {
        $userId = self::factory()->user->create(['role' => 'subscriber']);
        wp_set_current_user($userId);

        $action = new PageAction('save', fn() => [], 'foldsnap', [], 'manage_options');

        $this->assertFalse($action->userCan());
    }

    /**
     * Test getActionNonceFileds contains nonce and action input
     *
     * @return void
     */
    public function test_nonce_fields(): void
    {
        $action = new PageAction('save', fn() => [], 'foldsnap');

        $html = $action->getActionNonceFileds(false);

        $this->assertStringContainsString('_wpnonce', $html);
        $this->assertStringContainsString('name="action"', $html);
        $this->assertStringContainsString('value="save"', $html);
    }
    /**
     * A nested page action requires a nonce scoped to its own navigation path.
     *
     * @return void
     */
    public function test_nested_action_nonce(): void
    {
        $path   = [
            'settings',
            'media',
            'folders',
            'display',
        ];
        $calls  = 0;
        $action = new PageAction('save', static function () use (&$calls): array {
            $calls++;
            return ['saved' => true];
        }, 'foldsnap', $path);
        $this->assertStringContainsString('path=settings%2Fmedia%2Ffolders%2Fdisplay', $action->getUrl());
        $this->assertTrue($action->isCurrentAction('foldsnap', $path, 'save'));
        $this->assertFalse($action->isCurrentAction('other', $path, 'save'));
        $this->assertFalse($action->isCurrentAction('foldsnap', ['settings', 'other', 'folders', 'display'], 'save'));

        $result            = [];
        $_POST['_wpnonce'] = (new PageAction('save', static fn(): array => [], 'foldsnap', ['other']))->getNonce();
        try {
            $this->assertFalse($action->exec($result));
            $this->assertSame(0, $calls);
            $_POST['_wpnonce'] = $action->getNonce();
            $result            = [];
            $this->assertTrue($action->exec($result));
            $this->assertSame(1, $calls);
            $this->assertTrue($result['saved']);
        } finally {
            unset($_POST['_wpnonce']);
        }
    }
}
