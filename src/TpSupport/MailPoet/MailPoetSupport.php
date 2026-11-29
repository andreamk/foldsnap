<?php

/**
 * Preserve FoldSnap's media assets in MailPoet's conflict resolver.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\TpSupport\MailPoet;

use FoldSnap\Core\TpSupport\AbstractTpSupport;

final class MailPoetSupport extends AbstractTpSupport
{
    /**
     * Check whether MailPoet is loaded.
     *
     * @return bool
     */
    public function isAvailable(): bool
    {
        return defined('MAILPOET_VERSION');
    }

    /**
     * Attach FoldSnap media support to the MailPoet editor.
     *
     * @return void
     */
    protected function registerHooks(): void
    {
        add_filter('mailpoet_conflict_resolver_whitelist_script', [$this, 'allowAssets']);
        add_filter('mailpoet_conflict_resolver_whitelist_style', [$this, 'allowAssets']);
    }

    /**
     * Add only our asset URL, escaped for MailPoet's regex delimiter.
     *
     * @param string[] $locations Existing allowed URL patterns.
     *
     * @return string[]
     */
    public function allowAssets(array $locations): array
    {
        $pattern = preg_quote(FOLDSNAP_PLUGIN_URL . '/assets/', '!');
        if (!in_array($pattern, $locations, true)) {
            $locations[] = $pattern;
        }
        return $locations;
    }
}
