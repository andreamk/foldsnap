<?php

/**
 * Plugin versions and library statistics.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Integrations;

use FoldSnap\Core\Integrations\AbstractApiGroup;
use FoldSnap\Core\Integrations\ApiSchemas;
use FoldSnap\Services\TaxonomyService;
use FoldSnap\Utils\Sanitize;
use WP_Error;

/** @phpstan-import-type ApiCommand from AbstractApiGroup */
final class PluginApi extends AbstractApiGroup
{
    /**
     * Identify the plugin command group in the registry.
     *
     * @return string
     */
    public function getName(): string
    {
        return 'plugin';
    }

    /**
     * Describe the inputs, outputs and permissions of the plugin commands.
     *
     * @return array<string,ApiCommand>
     */
    public function getCommands(): array
    {
        return [
            'info' => [
                'method'      => 'info',
                'cli_name'    => 'info',
                'description' => __('Read FoldSnap and WordPress versions, media and folder counts.', 'foldsnap'),
                'input'       => ApiSchemas::object(),
                'output'      => ApiSchemas::object([
                    'version'           => ['type' => 'string'],
                    'wordpress_version' => ['type' => 'string'],
                    'media_count'       => ApiSchemas::id(),
                    'folder_count'      => ApiSchemas::id(),
                ], ['version', 'wordpress_version', 'media_count', 'folder_count']),
                'readonly'    => true,
            ],
        ];
    }

    /**
     * Report the installed plugin version and media library statistics.
     *
     * @param array<string,mixed> $input Input values.
     *
     * @return array<string,mixed>|WP_Error
     */
    public function info(array $input): array|WP_Error
    {
        $folders = wp_count_terms(['taxonomy' => TaxonomyService::TAXONOMY_NAME, 'hide_empty' => false]);
        if (is_wp_error($folders)) {
            return $folders;
        }
        $media = get_object_vars(wp_count_attachments());
        unset($media['trash']);
        return [
            'version'           => FOLDSNAP_VERSION,
            'wordpress_version' => get_bloginfo('version'),
            'media_count'       => (int) array_sum($media),
            'folder_count'      => Sanitize::toInt($folders),
        ];
    }
}
