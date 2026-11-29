<?php

/**
 * Regression tests for access denial and hidden administration pages.
 *
 * @package FoldSnap\Tests\Unit\Core\Controllers
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Unit\Core\Controllers;

use FoldSnap\Tests\TestsUtils\HiddenTestPageController;
use FoldSnap\Tests\TestsUtils\ReflectionTestHelper;
use RuntimeException;
use WP_UnitTestCase;

class AbstractSinglePageControllerTests extends WP_UnitTestCase
{
    /**
     * A caller without page access receives a forbidden response.
     *
     * @return void
     */
    public function test_denied_page(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'subscriber']));
        add_filter('wp_die_handler', static function (): callable {
            return static function ($message, $title, $args): void {
                throw new RuntimeException((string) $message, $args['response'] ?? 500);
            };
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(403);

        ReflectionTestHelper::invokeMethod(HiddenTestPageController::getInstance(), 'capabilityCheck');
    }

    /**
     * A hidden admin page uses its filtered title when it loads.
     *
     * @return void
     */
    public function test_hidden_page_title(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        add_filter('foldsnap_page_title_foldsnap-test-hidden', static fn(): string => 'Filtered hidden page');
        $hookSuffix = HiddenTestPageController::getInstance()->registerMenu();
        $this->assertIsString($hookSuffix);

        $hadTitle      = array_key_exists('title', $GLOBALS);
        $originalTitle = $GLOBALS['title'] ?? null;
        try {
            $GLOBALS['title'] = 'Previous page';
            do_action('load-' . $hookSuffix);

            $this->assertSame('Filtered hidden page', get_admin_page_title());
        } finally {
            if ($hadTitle) {
                $GLOBALS['title'] = $originalTitle;
            } else {
                unset($GLOBALS['title']);
            }
        }
    }
}
