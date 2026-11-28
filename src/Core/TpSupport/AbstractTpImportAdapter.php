<?php

/**
 * Shared read-only database access for third-party organization adapters.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Core\TpSupport;

use FoldSnap\Services\TpImport\SourceFolder;
use FoldSnap\Utils\Sanitize;
use RuntimeException;
use wpdb;

abstract class AbstractTpImportAdapter
{
    /**
     * Stable source identifier, independent of the display label.
     *
     * @return string
     */
    abstract public function getKey(): string;

    /**
     * Source name displayed in administration.
     *
     * @return string
     */
    abstract public function getLabel(): string;

    /**
     * Plain-text limitations to show before importing this source.
     *
     * @return string Empty when the source needs no additional warning.
     */
    public function getImportNotes(): string
    {
        return '';
    }

    /**
     * Required database columns, indexed by complete site-scoped table name.
     *
     * @return array<string,list<string>>
     */
    abstract protected function getRequiredColumns(): array;

    /**
     * Read folders, including empty ones. Parents need not precede children.
     *
     * @return iterable<SourceFolder>
     */
    abstract public function getFolders(): iterable;

    /**
     * Read distinct attachment IDs in ascending order, strictly after the cursor.
     *
     * @param int $sourceFolderId Source folder identity.
     * @param int $afterId        Exclusive attachment ID cursor.
     * @param int $limit          Maximum number of IDs to return.
     *
     * @return list<int>
     */
    abstract public function getAttachmentIds(int $sourceFolderId, int $afterId, int $limit): array;

    /**
     * Detect readable storage without loading or activating the source plugin.
     *
     * @return bool
     */
    public function isAvailable(): bool
    {
        /** @var wpdb $wpdb */
        global $wpdb;

        foreach ($this->getRequiredColumns() as $table => $required) {
            if ([] === $this->readRows('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) {
                return false;
            }
            $columns = array_map(Sanitize::str(...), array_column($this->readRows('SHOW COLUMNS FROM %i', $table), 'Field'));
            if ([] !== array_diff($required, $columns)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Prepare and execute a source query, failing instead of returning partial data.
     *
     * @param literal-string   $query   SQL template with placeholders.
     * @param int|float|string ...$args Values and identifiers for the placeholders.
     *
     * @return list<array<array-key,mixed>>
     */
    final protected function readRows(string $query, int|float|string ...$args): array
    {
        /** @var wpdb $wpdb */
        global $wpdb;

        if ('' === $query || [] === $args) {
            throw new RuntimeException(esc_html__('The source query could not be prepared.', 'foldsnap'));
        }
        // PHPStan enforces the literal-string template; values are prepared here.
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $prepared = $wpdb->prepare($query, ...$args);
        if (null === $prepared || '' === $prepared) {
            throw new RuntimeException(esc_html__('The source query could not be prepared.', 'foldsnap'));
        }

        // Source tables have no WordPress API; migration requires fresh reads.
        // The SQL above is prepared locally and checked before execution.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $rows = $wpdb->get_results($prepared, ARRAY_A);
        if ('' !== $wpdb->last_error || !is_array($rows)) {
            throw new RuntimeException(esc_html__('The source organization could not be read.', 'foldsnap'));
        }
        return array_values($rows);
    }

    /**
     * Prepare and read a query whose selected column is named id.
     *
     * @param literal-string   $query   SQL template with ordering and a bounded LIMIT.
     * @param int|float|string ...$args Values and identifiers for the placeholders.
     *
     * @return list<int>
     */
    final protected function readIds(string $query, int|float|string ...$args): array
    {
        return array_map(static fn(array $row): int => Sanitize::toInt($row['id'] ?? null), $this->readRows($query, ...$args));
    }
}
