<?php

/**
 * Eligibility for the administration feedback invitation.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Services;

use FoldSnap\Utils\Sanitize;

final class FeedbackNotice
{
    public const INSTALLED_AT = 'foldsnap_opt_installed_at';

    /**
     * Existing installations start their first week on the first run after updating.
     *
     * @return void
     */
    public static function recordInstallation(): void
    {
        if (false === get_option(self::INSTALLED_AT)) {
            add_option(self::INSTALLED_AT, time(), '', true);
        }
    }

    /**
     * Check eligibility without consuming the invitation on display.
     *
     * @return bool
     */
    public static function shouldShow(): bool
    {
        if (!current_user_can('install_plugins') || !current_user_can('manage_options') || !current_user_can('upload_files')) {
            return false;
        }
        $installed = Sanitize::toInt(get_option(self::INSTALLED_AT));
        if ($installed <= 0 || time() - $installed < WEEK_IN_SECONDS) {
            return false;
        }
        if ((new UserPreferencesService())->get(get_current_user_id(), 'feedbackDismissed')) {
            return false;
        }

        $count = wp_count_terms(['taxonomy' => TaxonomyService::TAXONOMY_NAME, 'hide_empty' => false]);
        return !is_wp_error($count) && (int) $count > 0;
    }
}
