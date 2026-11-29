<?php

/**
 * Native WordPress Abilities adapter for every registered API group.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Core\Integrations;

use WP_Error;

final class AbilitiesRegistrar
{
    /**
     * Use the API registry as the source of WordPress abilities.
     *
     * @param ApiRegistry $registry Shared groups.
     */
    public function __construct(private readonly ApiRegistry $registry)
    {
    }

    /**
     * Register the FoldSnap category when abilities are enabled.
     *
     * @return void
     */
    public function registerCategories(): void
    {
        if (!AbilityPermission::isEnabled()) {
            return;
        }
        wp_register_ability_category('foldsnap', [
            'label'       => __('FoldSnap', 'foldsnap'),
            'description' => __('Organize media, manage folders and maintain FoldSnap.', 'foldsnap'),
        ]);
    }

    /**
     * Expose the registry's commands as WordPress abilities.
     *
     * @return void
     */
    public function register(): void
    {
        if (!AbilityPermission::isEnabled()) {
            return;
        }
        foreach ($this->registry->all() as $name => $group) {
            foreach ($group->getCommands() as $command => $definition) {
                $capability  = $definition['capability'] ?? 'upload_files';
                $sensitive   = ($definition['destructive'] ?? false) || ($definition['sensitive'] ?? false);
                $enabled     = AbilityPermission::isUnsafeAllowed();
                $description = $definition['description'] . ' ' . sprintf(
                    /* translators: %s: WordPress capability name. */
                    __('Requires an authenticated user with the %s capability.', 'foldsnap'),
                    $capability
                );
                if (isset($definition['permission_description'])) {
                    $description .= ' ' . $definition['permission_description'];
                }
                if ($sensitive) {
                    $description .= ' ' . __('Sensitive action: ask the user to confirm before calling it.', 'foldsnap');
                    $description .= ' ' . __('An administrator must enable sensitive actions in Media > FoldSnap.', 'foldsnap');
                    $description .= ' ' . ($enabled
                        ? __('Sensitive actions are currently enabled.', 'foldsnap')
                        : __('Sensitive actions are currently disabled.', 'foldsnap'));
                }
                wp_register_ability(strtolower('foldsnap/' . $name . '-' . $command), [
                    'label'               => $definition['description'],
                    'description'         => $description,
                    'category'            => 'foldsnap',
                    'input_schema'        => $definition['input'],
                    'output_schema'       => $definition['output'],
                    'execute_callback'    => fn(mixed $input = null): array|WP_Error => $this->registry->execute($name, $command, $input),
                    // The registry checks attachment access and sensitive actions before executing.
                    // Keep resource errors there: WordPress turns permission-callback errors into 403.
                    'permission_callback' => static fn(): bool => current_user_can($capability),
                    'meta'                => [
                        'show_in_rest' => true,
                        'mcp'          => ['public' => true],
                        'foldsnap'     => [
                            'required_capability'        => $capability,
                            'permission_description'     => $definition['permission_description'] ?? '',
                            'requires_sensitive_actions' => $sensitive,
                            'sensitive_actions_enabled'  => $enabled,
                        ],
                        'annotations'  => [
                            'readonly'    => $definition['readonly'] ?? false,
                            'destructive' => $definition['destructive'] ?? false,
                            'idempotent'  => $definition['idempotent'] ?? false,
                        ],
                    ],
                ]);
            }
        }
    }
}
