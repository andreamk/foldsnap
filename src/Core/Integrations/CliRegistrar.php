<?php

/**
 * WP-CLI adapter over the same groups used by Abilities.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Core\Integrations;

use WP_CLI;
use WP_Error;

/** @phpstan-import-type ApiCommand from AbstractApiGroup */
final class CliRegistrar
{
    /**
     * Use the API registry as the source of WP-CLI commands.
     *
     * @param ApiRegistry $registry Shared functional groups.
     */
    public function __construct(private readonly ApiRegistry $registry)
    {
    }

    /**
     * Register the available groups and commands with WP-CLI.
     *
     * @return void
     */
    public function register(): void
    {
        foreach ($this->registry->all() as $group => $instance) {
            foreach ($instance->getCommands() as $command => $definition) {
                /**
                 * @param list<string>        $args    CLI positional values.
                 * @param array<string,mixed> $options CLI named values.
                 */
                $callback = function (array $args, array $options) use ($group, $command): void {
                    $format = $options['format'] ?? 'table';
                    unset($options['format']);
                    if (!is_string($format) || !in_array($format, ['json', 'table'], true)) {
                        WP_CLI::error('Choose --format=json or --format=table.');
                        return;
                    }
                    $result = $this->execute($group, $command, $args, $options);
                    if (is_wp_error($result)) {
                        WP_CLI::error($result->get_error_message());
                        return;
                    }
                    if ('json' === $format) {
                        WP_CLI::line((string) wp_json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                    } else {
                        CliTableOutput::display($group, $command, $result);
                    }
                    if (isset($result['items']) && is_array($result['items'])) {
                        foreach ($result['items'] as $item) {
                            if (is_array($item) && isset($item['error'])) {
                                WP_CLI::halt(1);
                            }
                        }
                    }
                };
                WP_CLI::add_command('foldsnap ' . ($definition['cli_name'] ?? $group . ' ' . $command), $callback, [
                    'shortdesc' => $definition['description'],
                    'synopsis'  => $this->synopsis($definition),
                ]);
            }
        }
    }

    /**
     * Parse command arguments without introducing a WordPress-user requirement.
     *
     * @param string       $group   Group name.
     * @param string       $command Command name.
     * @param array<mixed> $args    Positional values received from WP-CLI.
     * @param array<mixed> $options Named values received from WP-CLI.
     *
     * @return array<string,mixed>|WP_Error
     */
    public function execute(string $group, string $command, array $args, array $options): array|WP_Error
    {
        $definition = $this->registry->get($group)->getCommands()[$command];
        $positional = $definition['cli_positional'] ?? $definition['positional'] ?? [];
        $values     = [];
        foreach ($options as $key => $value) {
            if (!is_string($key)) {
                return new WP_Error('foldsnap_cli_arguments', __('CLI options must have names.', 'foldsnap'));
            }
            $values[$key] = $value;
        }
        if (count($args) !== count($positional)) {
            return new WP_Error('foldsnap_cli_arguments', __('Incorrect number of positional arguments.', 'foldsnap'));
        }
        foreach ($positional as $index => $name) {
            if (!isset($args[$index]) || !is_string($args[$index])) {
                return new WP_Error('foldsnap_cli_arguments', __('Invalid positional argument.', 'foldsnap'));
            }
            if (array_key_exists($name, $values)) {
                return new WP_Error('foldsnap_cli_arguments', __('Pass each argument only once.', 'foldsnap'));
            }
            $values[$name] = $args[$index];
        }
        return $this->registry->execute($group, $command, $values, true);
    }

    /**
     * Build the WP-CLI argument synopsis from the command schema.
     *
     * @param ApiCommand $definition Command declaration.
     *
     * @return list<array<string,mixed>>
     */
    private function synopsis(array $definition): array
    {
        $schema     = $definition['cli_input'] ?? $definition['input'];
        $required   = $schema['required'] ?? [];
        $properties = $schema['properties'] ?? [];
        $positional = $definition['cli_positional'] ?? $definition['positional'] ?? [];
        $result     = [];
        foreach ($positional as $name) {
            $result[] = [
                'type'     => 'positional',
                'name'     => $name,
                'optional' => false,
            ];
        }
        if (is_array($properties)) {
            foreach ($properties as $name => $field) {
                if (!is_string($name) || !is_array($field) || in_array($name, $positional, true)) {
                    continue;
                }
                $result[] = [
                    'type'        => 'boolean' === ($field['type'] ?? null) ? 'flag' : 'assoc',
                    'name'        => $name,
                    'optional'    => !is_array($required) || !in_array($name, $required, true),
                    'description' => isset($field['default']) ? 'Default: ' . self::cell($field['default']) : '',
                ];
            }
        }
        $result[] = [
            'type'        => 'assoc',
            'name'        => 'format',
            'optional'    => true,
            'description' => 'Output format: table (default) or json.',
        ];
        return $result;
    }

    /**
     * Format a result value for display in a CLI table cell.
     *
     * @param mixed $value A result value.
     *
     * @return string
     */
    private static function cell(mixed $value): string
    {
        return is_string($value) ? $value : (string) wp_json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
