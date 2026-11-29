<?php

/**
 * Site-wide scheduling settings, excluding user interface preferences.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Integrations;

use FoldSnap\Core\Integrations\AbstractApiGroup;
use FoldSnap\Core\Integrations\ApiSchemas;
use FoldSnap\Utils\Sanitize;
use FoldSnap\Services\CountersRecalculator;
use FoldSnap\Services\RecalculationScheduleService;
use InvalidArgumentException;

/** @phpstan-import-type ApiCommand from AbstractApiGroup */
final class SettingsApi extends AbstractApiGroup
{
    /**
     * Use the site's recalculation schedule for settings commands.
     *
     * @param RecalculationScheduleService $schedule Site resync schedule.
     */
    public function __construct(private readonly RecalculationScheduleService $schedule)
    {
    }

    /**
     * Identify the settings command group in the registry.
     *
     * @return string
     */
    public function getName(): string
    {
        return 'settings';
    }

    /**
     * Describe the inputs, outputs and permissions of the settings commands.
     *
     * @return array<string,ApiCommand>
     */
    public function getCommands(): array
    {
        $fields = [
            'frequency' => [
                'type' => 'string',
                'enum' => [
                    'disabled',
                    'daily',
                    'weekly',
                ],
            ],
            'time'      => [
                'type'    => 'string',
                'pattern' => '^(?:[01][0-9]|2[0-3]):[0-5][0-9]$',
            ],
            'weekday'   => [
                'type'    => 'integer',
                'minimum' => 0,
                'maximum' => 6,
            ],
        ];
        $output = ApiSchemas::object($fields + [
            'timezone' => ['type' => 'string'],
            'next_run' => ApiSchemas::id(),
        ], ['frequency', 'time', 'weekday', 'timezone', 'next_run']);
        return [
            'info'   => [
                'method'      => 'info',
                'description' => __('Read the site resync schedule, timezone and next run.', 'foldsnap'),
                'input'       => ApiSchemas::object(),
                'output'      => $output,
                'readonly'    => true,
                'capability'  => 'manage_options',
            ],
            'update' => [
                'method'      => 'update',
                'description' => __('Update the site resync schedule, preserving omitted fields.', 'foldsnap'),
                'input'       => ApiSchemas::object($fields),
                'output'      => $output,
                'sensitive'   => true,
                'capability'  => 'manage_options',
            ],
        ];
    }

    /**
     * Read the counter schedule, site timezone and next scheduled run.
     *
     * @param array<string,mixed> $input Input values.
     *
     * @return array<string,mixed>
     */
    public function info(array $input): array
    {
        return $this->schedule->get() + [
            'timezone' => wp_timezone_string(),
            'next_run' => wp_next_scheduled(CountersRecalculator::RECURRING_CRON_ACTION) ?: 0,
        ];
    }

    /**
     * Apply the supplied changes to the site's counter schedule.
     *
     * @param array<string,mixed> $input Input values.
     *
     * @return array<string,mixed>
     */
    public function update(array $input): array
    {
        if ([] === $input) {
            throw new InvalidArgumentException(esc_html__('Pass at least one schedule setting to update.', 'foldsnap'));
        }
        $values = $input + $this->schedule->get();
        $this->schedule->save(Sanitize::str($values['frequency'] ?? null), Sanitize::str($values['time'] ?? null), Sanitize::toInt($values['weekday'] ?? null));
        return $this->info([]);
    }
}
