<?php

/**
 * MailPoet must retain only FoldSnap's own assets in addition to its allowlist.
 *
 * @package FoldSnap\Tests\Unit\Core\TpSupport
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Unit\Core\TpSupport;

use FoldSnap\TpSupport\MailPoet\MailPoetSupport;
use WP_UnitTestCase;

class MailPoetSupportTests extends WP_UnitTestCase
{
    /**
     * MailPoet permits FoldSnap assets while keeping its other plugin exclusions.
     *
     * @runInSeparateProcess
     * @preserveGlobalState  disabled
     *
     * @return void
     */
    public function test_mailpoet_asset_allowlist(): void
    {
        $support = new MailPoetSupport();
        $hooks   = [
            'mailpoet_conflict_resolver_whitelist_script',
            'mailpoet_conflict_resolver_whitelist_style',
        ];
        $initial = [
            'mailpoet',
            '^/wp-includes',
        ];
        $this->assertFalse($support->isAvailable());
        $support->register();
        foreach ($hooks as $hook) {
            $this->assertFalse(has_filter($hook, [$support, 'allowAssets']));
            $this->assertSame($initial, apply_filters($hook, $initial));
        }

        define('MAILPOET_VERSION', '5.45.2');
        $support->register();
        $support->register();
        try {
            foreach ($hooks as $hook) {
                $locations = apply_filters($hook, $initial);
                $this->assertSame([...$initial, preg_quote(FOLDSNAP_PLUGIN_URL . '/assets/', '!')], $locations);
                $this->assertSame($locations, apply_filters($hook, $locations));
                $pattern = '!' . implode('|', $locations) . '!i';
                $this->assertSame(1, preg_match($pattern, FOLDSNAP_PLUGIN_URL . '/assets/js/foldsnap-admin.js'));
                $this->assertSame(1, preg_match($pattern, FOLDSNAP_PLUGIN_URL . '/assets/css/foldsnap-admin.css'));
                $this->assertSame(0, preg_match($pattern, plugins_url('other/assets/plugin.js')));
                $this->assertSame(0, preg_match($pattern, FOLDSNAP_PLUGIN_URL . '-other/assets/plugin.js'));
            }
            $this->assertFalse(wp_script_is('foldsnap-admin', 'enqueued'));
        } finally {
            foreach ($hooks as $hook) {
                remove_filter($hook, [$support, 'allowAssets']);
            }
        }
    }
}
