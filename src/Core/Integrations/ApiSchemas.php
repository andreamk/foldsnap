<?php

/**
 * Shared JSON Schema shapes used by the public integration contracts.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Core\Integrations;

use stdClass;

final class ApiSchemas
{
    /**
     * Describe an object with a fixed set of accepted properties.
     *
     * @param array<string,array<string,mixed>> $properties Object fields.
     * @param list<string>                      $required   Required field names.
     *
     * @return array<string,mixed>
     */
    public static function object(array $properties = [], array $required = []): array
    {
        $schema = [
            'type'                 => 'object',
            'properties'           => [] === $properties ? new stdClass() : $properties,
            'additionalProperties' => false,
        ];
        if ([] !== $required) {
            $schema['required'] = $required;
        } else {
            $schema['default'] = new stdClass();
        }
        return $schema;
    }

    /**
     * Describe an integer ID with a minimum allowed value.
     *
     * @param int $minimum Smallest accepted ID.
     *
     * @return array<string,mixed>
     */
    public static function id(int $minimum = 0): array
    {
        return [
            'type'    => 'integer',
            'minimum' => $minimum,
        ];
    }

    /**
     * Describe the page number and page size accepted by list commands.
     *
     * @param int $default Default page size.
     *
     * @return array<string,array<string,mixed>>
     */
    public static function pagination(int $default = 100): array
    {
        return [
            'page'     => [
                'type'    => 'integer',
                'minimum' => 1,
                'default' => 1,
            ],
            'per_page' => [
                'type'    => 'integer',
                'minimum' => 1,
                'maximum' => 200,
                'default' => $default,
            ],
        ];
    }

    /**
     * Describe a page of results and its pagination metadata.
     *
     * @param array<string,mixed> $item Item schema.
     *
     * @return array<string,mixed>
     */
    public static function page(array $item): array
    {
        return self::object([
            'items'       => [
                'type'  => 'array',
                'items' => $item,
            ],
            'page'        => self::id(1),
            'per_page'    => self::id(1),
            'total'       => self::id(),
            'total_pages' => self::id(),
        ], ['items', 'page', 'per_page', 'total', 'total_pages']);
    }

    /**
     * Describe the fields of a folder snapshot.
     *
     * @param array<string,array<string,mixed>> $additional Additional snapshot fields.
     *
     * @return array<string,mixed> Complete folder snapshot.
     */
    public static function folder(array $additional = []): array
    {
        $fields = [];
        foreach (['name', 'slug', 'color'] as $field) {
            $fields[$field] = ['type' => 'string'];
        }
        foreach (
            [
                'id',
                'parent_id',
                'position',
                'media_count',
                'total_media_count',
                'size',
                'total_size',
                'disk_file_count',
                'total_disk_file_count',
                'disk_size',
                'total_disk_size',
            ] as $field
        ) {
            $fields[$field] = ['type' => 'integer'];
        }
        $fields['has_children'] = ['type' => 'boolean'];
        $fields['is_root']      = ['type' => 'boolean'];
        $fields                += $additional;
        return self::object($fields, array_keys($fields));
    }

    /**
     * Describe one folder in a public breadcrumb path.
     *
     * @return array<string,mixed> Public breadcrumb entry.
     */
    public static function breadcrumb(): array
    {
        return self::object(['id' => self::id(), 'name' => ['type' => 'string'], 'is_root' => ['type' => 'boolean']], ['id', 'name', 'is_root']);
    }

    /**
     * Describe the file and URL returned to a download client.
     *
     * @return array<string,mixed> Transfer metadata, with no server filesystem paths.
     */
    public static function download(): array
    {
        return self::object([
            'download_url'  => ['type' => 'string'],
            'filename'      => ['type' => 'string'],
            'mime_type'     => ['type' => 'string'],
            'size'          => self::id(),
            'expires_at'    => self::id(),
            'file_count'    => self::id(),
            'skipped_count' => self::id(),
            'output'        => ['type' => 'string'],
        ], ['filename', 'mime_type', 'size']);
    }

    /**
     * Describe the attachment metadata exposed to integration clients.
     *
     * @return array<string,mixed> Public attachment metadata.
     */
    public static function media(): array
    {
        $fields = [];
        foreach (['title', 'alt', 'caption', 'description', 'filename', 'mime_type', 'date', 'url', 'thumbnail_url'] as $field) {
            $fields[$field] = ['type' => 'string'];
        }
        foreach (['id', 'folder_id', 'file_size', 'disk_file_count', 'disk_size', 'width', 'height'] as $field) {
            $fields[$field] = self::id();
        }
        $fields['path']  = [
            'type'  => 'array',
            'items' => self::breadcrumb(),
        ];
        $fields['files'] = [
            'type'  => 'array',
            'items' => self::object([
                'key'      => ['type' => 'string'],
                'filename' => ['type' => 'string'],
                'size'     => self::id(),
                'width'    => self::id(),
                'height'   => self::id(),
                'exists'   => ['type' => 'boolean'],
            ], ['key', 'filename', 'size', 'width', 'height', 'exists']),
        ];
        return self::object($fields, array_keys($fields));
    }
}
