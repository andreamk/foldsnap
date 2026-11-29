<?php

/**
 * Authenticated-user and sensitive-action gates for Abilities.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Core\Integrations;

use WP_Error;

final class AbilityPermission
{
    public const OPTION = 'foldsnap_opt_abilities_mode';

    public const DISABLED = 'disabled';
    public const ENABLED  = 'enabled';
    public const UNSAFE   = 'unsafe';

    /**
     * Read the site's configured abilities mode.
     *
     * @return string Current integration mode.
     */
    public static function getMode(): string
    {
        $default = '1' === get_option('foldsnap_opt_allow_unsafe_abilities', '0') ? self::UNSAFE : self::ENABLED;
        $mode    = get_option(self::OPTION, $default);
        return in_array($mode, [self::DISABLED, self::ENABLED, self::UNSAFE], true) ? $mode : self::DISABLED;
    }

    /**
     * Check whether the site exposes FoldSnap abilities.
     *
     * @return bool Whether Abilities are enabled.
     */
    public static function isEnabled(): bool
    {
        return self::DISABLED !== self::getMode();
    }

    /**
     * Check whether administrators have enabled sensitive actions.
     *
     * @return bool Whether administrators enabled sensitive abilities.
     */
    public static function isUnsafeAllowed(): bool
    {
        return self::UNSAFE === self::getMode();
    }

    /**
     * Check the caller's capabilities and the site's sensitive-action policy.
     *
     * @param AbstractApiGroup    $group   Functional group.
     * @param string              $command Command name.
     * @param array<string,mixed> $input   Validated input.
     *
     * @return bool|WP_Error
     */
    public static function check(AbstractApiGroup $group, string $command, array $input): bool|WP_Error
    {
        if (!self::isEnabled()) {
            return new WP_Error(
                'foldsnap_abilities_disabled',
                __('FoldSnap abilities are disabled. An administrator can enable them in Media > FoldSnap.', 'foldsnap'),
                ['status' => 403]
            );
        }
        $allowed = $group->checkPermission($command, $input);
        if (is_wp_error($allowed)) {
            return $allowed;
        }
        if (!$allowed) {
            return new WP_Error('foldsnap_permission_denied', __('You cannot perform this operation.', 'foldsnap'), ['status' => 403]);
        }
        $definition = $group->getCommands()[$command];
        if (($definition['destructive'] ?? false) || ($definition['sensitive'] ?? false)) {
            if (!self::isUnsafeAllowed()) {
                return new WP_Error(
                    'foldsnap_unsafe_disabled',
                    __('Sensitive abilities are disabled. An administrator can enable them in Media > FoldSnap.', 'foldsnap'),
                    ['status' => 403]
                );
            }
        }
        return true;
    }
}
