<?php

/**
 * Collect functional groups and execute their declared methods.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Core\Integrations;

use InvalidArgumentException;
use LogicException;
use stdClass;
use Throwable;
use WP_Error;

/** @phpstan-import-type ApiCommand from AbstractApiGroup */
final class ApiRegistry
{
    /** @var array<string,AbstractApiGroup>|null */
    private ?array $groups = null;

    /**
     * Set the default groups offered to integration callers.
     *
     * @param list<AbstractApiGroup> $defaults Built-in functional groups.
     */
    public function __construct(private readonly array $defaults)
    {
    }

    /**
     * Collect and cache the API groups registered for this site.
     *
     * @return array<string,AbstractApiGroup> Registered groups, collected once.
     */
    public function all(): array
    {
        if (null !== $this->groups) {
            return $this->groups;
        }
        $groups = apply_filters('foldsnap_api_groups', $this->defaults);
        if (!is_array($groups)) {
            throw new LogicException('Invalid FoldSnap API groups.');
        }
        $result = [];
        foreach ($groups as $group) {
            if (!$group instanceof AbstractApiGroup || !self::validName($group->getName()) || isset($result[$group->getName()])) {
                throw new LogicException('Invalid or duplicate FoldSnap API group.');
            }
            foreach ($group->getCommands() as $name => $command) {
                if (!self::validName($name) || !is_callable([$group, $command['method']])) {
                    throw new LogicException('Invalid FoldSnap API command.');
                }
                if (($command['readonly'] ?? false) && ($command['destructive'] ?? false)) {
                    throw new LogicException('A destructive command cannot be read-only.');
                }
            }
            $result[$group->getName()] = $group;
        }
        return $this->groups = $result;
    }

    /**
     * Resolve a registered API group by name.
     *
     * @param string $name Public group name.
     *
     * @return AbstractApiGroup
     */
    public function get(string $name): AbstractApiGroup
    {
        return $this->all()[$name] ?? throw new InvalidArgumentException(esc_html__('Unknown API group.', 'foldsnap'));
    }

    /**
     * Execute a declared method with transport-independent validation.
     *
     * @param string $group   Group name.
     * @param string $command Command name.
     * @param mixed  $input   Input data.
     * @param bool   $cli     Trusted adapter context, never supplied by an API input.
     *
     * @return array<string,mixed>|WP_Error
     */
    public function execute(string $group, string $command, mixed $input, bool $cli = false): array|WP_Error
    {
        try {
            $instance   = $this->get($group);
            $definition = $instance->getCommands()[$command] ?? null;
            if (null === $definition) {
                throw new InvalidArgumentException(esc_html__('Unknown API command.', 'foldsnap'));
            }
            $schema = $cli ? ($definition['cli_input'] ?? $definition['input']) : $definition['input'];
            $values = self::validateInput($input, $schema, $cli);
            if (is_wp_error($values)) {
                return $values;
            }
            if (!$cli) {
                $permission = AbilityPermission::check($instance, $command, $values);
                if (true !== $permission) {
                    return is_wp_error($permission) ? $permission : new WP_Error('foldsnap_permission_denied', __('Permission denied.', 'foldsnap'));
                }
            }
            $callback = [
                $instance,
                $definition['method'],
            ];
            if (!is_callable($callback)) {
                throw new LogicException('Invalid API callback.');
            }
            $result = $callback($values, $cli);
            if (is_wp_error($result)) {
                return $result;
            }
            $valid = rest_validate_value_from_schema($result, $definition['output'], 'output');
            if (is_wp_error($valid) || !is_array($result)) {
                throw new LogicException('Invalid API result.');
            }
            $response = [];
            foreach ($result as $key => $value) {
                if (!is_string($key)) {
                    throw new LogicException('API result fields must have names.');
                }
                $response[$key] = $value;
            }
            return $response;
        } catch (InvalidArgumentException $error) {
            return new WP_Error('foldsnap_invalid_argument', $error->getMessage(), ['status' => 400]);
        } catch (Throwable $error) {
            return new WP_Error('foldsnap_operation_failed', __('The operation could not be completed.', 'foldsnap'), ['status' => 500]);
        }
    }

    /**
     * Apply defaults and validate; only CLI strings are converted to schema types.
     *
     * @param mixed               $input  Raw input.
     * @param array<string,mixed> $schema Native JSON Schema.
     * @param bool                $cli    Whether values came from CLI arguments.
     *
     * @return array<string,mixed>|WP_Error
     */
    public static function validateInput(mixed $input, array $schema, bool $cli = false): array|WP_Error
    {
        if (null === $input || $input instanceof stdClass) {
            $input = null === $input ? [] : get_object_vars($input);
        }
        if (!is_array($input)) {
            return new WP_Error('foldsnap_invalid_input', __('Input must be an object.', 'foldsnap'), ['status' => 400]);
        }
        $values = [];
        foreach ($input as $key => $value) {
            if (!is_string($key)) {
                return new WP_Error('foldsnap_invalid_input', __('Input keys must be field names.', 'foldsnap'), ['status' => 400]);
            }
            $values[$key] = $value;
        }
        $properties = $schema['properties'] ?? [];
        if (is_array($properties)) {
            foreach ($properties as $name => $field) {
                if (!is_string($name) || !is_array($field)) {
                    continue;
                }
                if (!array_key_exists($name, $values) && array_key_exists('default', $field)) {
                    $values[$name] = $field['default'];
                }
                if ($cli && isset($values[$name]) && is_string($values[$name])) {
                    $values[$name] = rest_sanitize_value_from_schema($values[$name], $field, $name);
                }
            }
        }
        $valid = rest_validate_value_from_schema($values, $schema, 'input');
        if (is_wp_error($valid)) {
            $valid->add_data(['status' => 400]);
            return $valid;
        }
        foreach ($values as $name => $value) {
            $field = is_array($properties) ? ($properties[$name] ?? null) : null;
            if (is_array($field)) {
                $sanitized = rest_sanitize_value_from_schema($value, $field, $name);
                if (is_wp_error($sanitized)) {
                    return $sanitized;
                }
                $values[$name] = $sanitized;
            }
        }
        return $values;
    }

    /**
     * Check whether a group or command name is a lowercase slug.
     *
     * @param string $name Public identifier.
     *
     * @return bool
     */
    private static function validName(string $name): bool
    {
        return 1 === preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $name);
    }
}
