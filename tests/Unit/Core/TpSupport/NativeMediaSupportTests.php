<?php

/**
 * Verify product hook boundaries without loading third-party plugin packages.
 *
 * @package FoldSnap\Tests\Unit\Core\TpSupport
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Unit\Core\TpSupport;

use FoldSnap\TpSupport\BeaverBuilder\BeaverBuilderSupport;
use FoldSnap\TpSupport\Brizy\BrizySupport;
use FoldSnap\TpSupport\Elementor\ElementorSupport;
use FoldSnap\TpSupport\SeedProd\SeedProdSupport;
use FoldSnap\TpSupport\ZionBuilder\ZionBuilderSupport;
use WP_Scripts;
use WP_Styles;
use WP_UnitTestCase;

class NativeMediaSupportTests extends WP_UnitTestCase
{
    /**
     * Availability markers are isolated so they cannot leak to another test.
     *
     * @dataProvider         products
     * @runInSeparateProcess
     * @preserveGlobalState  disabled
     *
     * @param class-string<ElementorSupport|BeaverBuilderSupport|SeedProdSupport|BrizySupport|ZionBuilderSupport> $class        Product support class.
     * @param string                                                                                              $constant     Product availability marker.
     * @param string                                                                                              $value        Marker value.
     * @param string                                                                                              $hook         Product editor lifecycle hook.
     * @param string                                                                                              $editorScreen Editor context.
     *
     * @return void
     */
    public function test_native_media_assets(
        string $class,
        string $constant,
        string $value,
        string $hook,
        string $editorScreen
    ): void {
        global $wp_scripts, $wp_styles, $wp_actions;
        $previousScripts = wp_scripts();
        $previousStyles  = wp_styles();
        $mediaActions    = did_action('wp_enqueue_media');
        $wp_scripts      = new WP_Scripts();
        $wp_styles       = new WP_Styles();
        unset($wp_actions['wp_enqueue_media']);
        // Exercise the integration callback, not Core's stylesheet output hooks.
        remove_all_actions($hook);
        $support = new $class();
        try {
            $this->assertFalse($support->isAvailable());
            $support->register();
            $this->assertFalse(has_action($hook, [$support, 'enqueueAssets']));
            if (ZionBuilderSupport::class === $class) {
                $marker = new class {
                };
                class_alias($marker::class, $constant);
            } else {
                define($constant, $value);
            }
            $this->assertTrue($support->isAvailable());
            $support->register();
            $support->register();
            $this->assertNotFalse(has_action($hook, [$support, 'enqueueAssets']));

            wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
            set_current_screen('dashboard');
            $support->enqueueAssets();
            $this->assertFalse(wp_script_is('foldsnap-admin', 'enqueued'));

            set_current_screen($editorScreen);
            wp_set_current_user(self::factory()->user->create(['role' => 'subscriber']));
            do_action($hook);
            $this->assertFalse(wp_script_is('foldsnap-admin', 'enqueued'));

            wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
            if (SeedProdSupport::class === $class) {
                wp_deregister_style('wp-components');
            }
            do_action($hook);
            do_action($hook);
            $this->assertTrue(wp_script_is('foldsnap-admin', 'enqueued'));
            $this->assertTrue(wp_style_is('foldsnap-admin', 'enqueued'));
            $this->assertTrue(wp_style_is('wp-components', 'registered'));
            $scripts = wp_scripts()->get_data('foldsnap-admin', 'before');
            $this->assertIsArray($scripts);
            $bootData = implode("\n", $scripts);
            $this->assertSame(1, substr_count($bootData, 'var foldsnap_data ='));
            $this->assertStringContainsString('"modalEnabled":true', $bootData);
            $this->assertStringContainsString('"isMediaLibrary":false', $bootData);
        } finally {
            $wp_scripts                     = $previousScripts;
            $wp_styles                      = $previousStyles;
            $wp_actions['wp_enqueue_media'] = $mediaActions;
        }
    }

    /**
     * List the supported editors and the hooks used to load media assets.
     *
     * @return array<string,array{class-string<ElementorSupport|BeaverBuilderSupport|SeedProdSupport|BrizySupport|ZionBuilderSupport>,string,string,string,string}>
     */
    public static function products(): array
    {
        return [
            'Zion Builder'   => [
                ZionBuilderSupport::class,
                'ZionBuilder\\Plugin',
                '',
                'zionbuilder/editor/after_scripts',
                'front',
            ],
            'Brizy'          => [
                BrizySupport::class,
                'BRIZY_VERSION',
                '2.8.26',
                'brizy_editor_enqueue_scripts',
                'front',
            ],
            'Elementor'      => [
                ElementorSupport::class,
                'ELEMENTOR_VERSION',
                '4.4.0',
                'elementor/editor/after_enqueue_scripts',
                'front',
            ],
            'Beaver Builder' => [
                BeaverBuilderSupport::class,
                'FL_BUILDER_VERSION',
                '2.11.1.2',
                'fl_builder_ui_enqueue_scripts',
                'front',
            ],
            'SeedProd Lite'  => [
                SeedProdSupport::class,
                'SEEDPROD_BUILD',
                'lite',
                'admin_print_styles',
                'admin_page_seedprod_lite_builder',
            ],
        ];
    }
}
