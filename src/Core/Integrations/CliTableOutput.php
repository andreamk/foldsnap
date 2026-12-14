<?php

/**
 * Human-readable CLI presentation, independent of the JSON and Ability contracts.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Core\Integrations;

use FoldSnap\Utils\Sanitize;
use WP_CLI;

use function WP_CLI\Utils\format_items;

final class CliTableOutput
{
    /**
     * Present a command result using the layout for that operation.
     *
     * @param string              $group   Functional group.
     * @param string              $command Operation name.
     * @param array<string,mixed> $data    Complete operation result.
     *
     * @return void
     */
    public static function display(string $group, string $command, array $data): void
    {
        $id      = Sanitize::toInt($data['id'] ?? null);
        $message = match ($group . '/' . $command) {
            'folder/create'  => sprintf('Created folder %d.', $id),
            'folder/update'  => sprintf('Updated folder %d.', $id),
            'folder/move'    => sprintf('Moved folder %d to parent %d.', $id, Sanitize::toInt($data['parent_id'] ?? null)),
            'folder/reorder' => sprintf('Reordered folder %d.', $id),
            'media/upload'   => sprintf('Uploaded media %d.', $id),
            'media/replace'  => sprintf('Replaced the file for media %d.', $id),
            'media/update'   => sprintf('Updated media %d.', $id),
            default          => null,
        };
        if (null !== $message) {
            WP_CLI::success($message);
            return;
        }
        if ('folder' === $group && 'delete' === $command) {
            $ids = is_array($data['deleted_ids'] ?? null) ? $data['deleted_ids'] : [];
            WP_CLI::success([] === $ids ? 'No folders to delete.' : 'Deleted folders: ' . self::value($ids) . '.');
            return;
        }
        if ('media' === $group && 'move' === $command) {
            WP_CLI::success(sprintf(
                'Moved %d media items to folder %d.',
                is_array($data['media_ids'] ?? null) ? count($data['media_ids']) : 0,
                Sanitize::toInt($data['folder_id'] ?? null)
            ));
            return;
        }
        if (isset($data['items']) && is_array($data['items'])) {
            self::listing($group, $command, $data);
            return;
        }
        if ('download' === $command && isset($data['output'])) {
            WP_CLI::success('Saved ' . Sanitize::str($data['output']) . '.');
            unset($data['output']);
        } elseif ('settings' === $group && 'update' === $command) {
            WP_CLI::success('Updated resync schedule.');
        }
        self::details($data);
    }

    /**
     * Render a page of results with the appropriate table columns.
     *
     * @param string              $group   Functional group.
     * @param string              $command Operation name.
     * @param array<string,mixed> $data    Collection and metadata.
     *
     * @return void
     */
    private static function listing(string $group, string $command, array $data): void
    {
        $items = self::records($data['items'] ?? []);
        if ('folder' === $group && 'search' === $command) {
            $items = array_map(static fn(array $item): array =>
                (is_array($item['folder'] ?? null) ? $item['folder'] : []) + ['path' => $item['path'] ?? []], $items);
        }
        if ('folder' === $group && 'tree' === $command && is_array($data['root'] ?? null)) {
            array_unshift($items, $data['root']);
        }
        $columns = match ($group . '/' . $command) {
            'folder/list', 'folder/tree' => [
                'id',
                'name',
                'parent_id',
                'media_count',
                'total_media_count',
            ],
            'folder/search'             => [
                'id',
                'name',
                'path',
                'media_count',
                'total_media_count',
            ],
            'media/list'                => [
                'id',
                'title',
                'mime_type',
                'folder_id',
                'file_size',
            ],
            'media/delete'              => [
                'id',
                'deleted',
                'error',
            ],
            default                     => array_keys($items[0] ?? []),
        };
        if ([] === $items) {
            WP_CLI::line('No items found.');
        } else {
            self::rows($items, $columns);
        }
        if (isset($data['page'], $data['total_pages'], $data['total']) && Sanitize::toInt($data['total']) > 0) {
            WP_CLI::line(sprintf(
                'Page %d of %d | %d items shown | %d total',
                Sanitize::toInt($data['page']),
                Sanitize::toInt($data['total_pages']),
                count($items),
                Sanitize::toInt($data['total'])
            ));
        }
        if (true === ($data['truncated'] ?? false)) {
            WP_CLI::warning('Tree truncated by depth or node limit.');
        }
    }

    /**
     * Display a single record as labeled fields.
     *
     * @param array<array-key,mixed> $data Object fields.
     *
     * @return void
     */
    private static function details(array $data): void
    {
        $rows = [];
        foreach ($data as $field => $value) {
            if ('files' !== $field) {
                $rows[] = [
                    'field' => $field,
                    'value' => self::value($value, (string) $field),
                ];
            }
        }
        format_items('table', $rows, ['field', 'value']);
        if (isset($data['files'])) {
            WP_CLI::line('Files:');
            $files = self::records($data['files']);
            if ([] === $files) {
                WP_CLI::line('No files found.');
            } else {
                self::rows($files, ['key', 'filename', 'size', 'width', 'height', 'exists']);
            }
        }
    }

    /**
     * Format result records as rows for the selected columns.
     *
     * @param list<array<array-key,mixed>> $items   Records to display.
     * @param list<array-key>              $columns Selected columns.
     *
     * @return void
     */
    private static function rows(array $items, array $columns): void
    {
        $rows = [];
        foreach ($items as $item) {
            $row = [];
            foreach ($columns as $field) {
                $row[$field] = self::value($item[$field] ?? null, (string) $field);
            }
            $rows[] = $row;
        }
        format_items('table', $rows, $columns);
    }

    /**
     * Collect the array records from a result value.
     *
     * @param mixed $value Collection value.
     *
     * @return list<array<array-key,mixed>>
     */
    private static function records(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_array(...))) : [];
    }

    /**
     * Format a field for human-readable command output.
     *
     * @param mixed  $value Field value.
     * @param string $field Field name.
     *
     * @return string
     */
    private static function value(mixed $value, string $field = ''): string
    {
        if (is_bool($value)) {
            return $value ? 'yes' : 'no';
        }
        if (is_array($value)) {
            if ('path' === $field) {
                return implode(' / ', array_map(static fn(array $part): string => Sanitize::str($part['name'] ?? null), self::records($value)));
            }
            $parts = [];
            foreach ($value as $key => $item) {
                $parts[] = (is_string($key) ? $key . ': ' : '') . self::value($item);
            }
            return implode(', ', $parts);
        }
        if (in_array($field, ['size', 'total_size', 'file_size', 'disk_size', 'total_disk_size'], true) && is_numeric($value)) {
            return size_format(Sanitize::toInt($value), 2) ?: '0 B';
        }
        if (in_array($field, ['next_run', 'next_chunk', 'next_automatic_run'], true)) {
            $timestamp = Sanitize::toInt($value);
            return $timestamp > 0 ? (wp_date('Y-m-d H:i:s T', $timestamp) ?: '-') : 'not scheduled';
        }
        return Sanitize::str($value);
    }
}
