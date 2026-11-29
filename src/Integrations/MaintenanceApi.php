<?php

/**
 * Chunked storage and folder counter maintenance.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Integrations;

use FoldSnap\Core\Integrations\AbstractApiGroup;
use FoldSnap\Core\Integrations\ApiSchemas;
use FoldSnap\Services\CountersRecalculator;
use FoldSnap\Utils\Sanitize;

/** @phpstan-import-type ApiCommand from AbstractApiGroup */
final class MaintenanceApi extends AbstractApiGroup
{
    /**
     * Use the counter recalculator to service maintenance commands.
     *
     * @param CountersRecalculator $recalculator Shared counter maintenance.
     */
    public function __construct(private readonly CountersRecalculator $recalculator)
    {
    }

    /**
     * Identify the maintenance command group in the registry.
     *
     * @return string
     */
    public function getName(): string
    {
        return 'maintenance';
    }

    /**
     * Describe the inputs, outputs and permissions of the maintenance commands.
     *
     * @return array<string,ApiCommand>
     */
    public function getCommands(): array
    {
        $fields = [
            'reset' => [
                'type'    => 'boolean',
                'default' => false,
            ],
            'limit' => [
                'type'    => 'integer',
                'minimum' => 1,
                'maximum' => 1000,
                'default' => 200,
            ],
        ];
        return [
            'recalculate' => [
                'method'      => 'recalculate',
                'description' => __('Process a counter rebuild chunk; repeat until done. CLI can wait for completion.', 'foldsnap'),
                'input'       => ApiSchemas::object($fields),
                'cli_input'   => ApiSchemas::object($fields + ['wait' => ['type' => 'boolean', 'default' => false]]),
                'output'      => ApiSchemas::object([
                    'processed' => ApiSchemas::id(),
                    'remaining' => ApiSchemas::id(),
                    'done'      => ['type' => 'boolean'],
                ], ['processed', 'remaining', 'done']),
                'capability'  => 'manage_options',
            ],
            'status'      => [
                'method'      => 'status',
                'description' => __('Read counter initialization, rebuild progress and scheduled runs.', 'foldsnap'),
                'input'       => ApiSchemas::object(),
                'output'      => ApiSchemas::object([
                    'counters_initialized' => ['type' => 'boolean'],
                    'storage_initialized'  => ['type' => 'boolean'],
                    'phase'                => [
                        'type' => 'string',
                        'enum' => [
                            'storage',
                            'folders',
                            'idle',
                        ],
                    ],
                    'storage_cursor'       => ApiSchemas::id(),
                    'remaining_folders'    => ApiSchemas::id(),
                    'next_chunk'           => ApiSchemas::id(),
                    'next_automatic_run'   => ApiSchemas::id(),
                ], ['counters_initialized', 'storage_initialized', 'phase', 'storage_cursor', 'remaining_folders', 'next_chunk', 'next_automatic_run']),
                'readonly'    => true,
                'capability'  => 'manage_options',
            ],
        ];
    }

    /**
     * Run a batch of the folder counter rebuild.
     *
     * @param array<string,mixed> $input Input values.
     * @param bool                $cli   Trusted shell context.
     *
     * @return array<string,mixed>
     */
    public function recalculate(array $input, bool $cli = false): array
    {
        if (Sanitize::toBool($input['reset'] ?? null)) {
            $this->recalculator->reset();
        }
        $wait      = $cli && Sanitize::toBool($input['wait'] ?? null);
        $processed = 0;
        do {
            $result     = $this->recalculator->processChunk(Sanitize::toInt($input['limit'] ?? null));
            $processed += $result['processed'];
        } while ($wait && !$result['done']);
        $result['processed'] = $processed;
        return $result;
    }

    /**
     * Report the state of the current site's counter rebuild.
     *
     * @param array<string,mixed> $input Input values.
     *
     * @return array<string,mixed>
     */
    public function status(array $input): array
    {
        $storage = Sanitize::toBool(get_option(CountersRecalculator::OPT_STORAGE_INITIALIZED));
        $folders = Sanitize::toBool(get_option(CountersRecalculator::OPT_INITIALIZED));
        $stack   = get_option(CountersRecalculator::OPT_STACK, []);
        return [
            'counters_initialized' => $folders,
            'storage_initialized'  => $storage,
            'phase'                => !$storage ? 'storage' : (!$folders || !empty($stack) ? 'folders' : 'idle'),
            'storage_cursor'       => Sanitize::toInt(get_option(CountersRecalculator::OPT_STORAGE_CURSOR, 0)),
            'remaining_folders'    => is_array($stack) ? count($stack) : 0,
            'next_chunk'           => wp_next_scheduled(CountersRecalculator::CRON_ACTION) ?: 0,
            'next_automatic_run'   => wp_next_scheduled(CountersRecalculator::RECURRING_CRON_ACTION) ?: 0,
        ];
    }
}
