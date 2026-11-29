<?php

/**
 * Persist the single active import for the current site.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Services\TpImport;

use FoldSnap\Services\Database;
use FoldSnap\Utils\Sanitize;
use RuntimeException;
use Throwable;

final class ImportProgress
{
    private const OPTION          = 'foldsnap_opt_tp_import';
    private const SNAPSHOT_PREFIX = 'foldsnap_opt_tp_import_folders_';

    private bool $snapshotSaved = false;

    public string $runId;
    public int $folderIndex = 0;
    public int $afterId     = 0;
    /** @var array<int,int> */
    public array $map = [0 => 0];
    /** @var array{created:int,reused:int,assigned:int,skipped:int} */
    public array $totals = [
        'created'  => 0,
        'reused'   => 0,
        'assigned' => 0,
        'skipped'  => 0,
    ];

    /**
     * Start an import run for the source folder snapshot.
     *
     * @param string             $source  Adapter key.
     * @param list<SourceFolder> $folders Validated parent-first source snapshot.
     */
    public function __construct(
        public readonly string $source,
        public readonly array $folders
    ) {
        $this->runId = wp_generate_uuid4();
    }

    /**
     * Check whether the run has processed every source folder.
     *
     * @return bool
     */
    public function isDone(): bool
    {
        return $this->folderIndex >= count($this->folders);
    }

    /**
     * Summarize the run's progress for the import client.
     *
     * @param int $processed Work items handled by this request.
     *
     * @return array{run_id:string,source:string,processed:int,remaining:int,total_folders:int,done:bool,created:int,reused:int,assigned:int,skipped:int}
     */
    public function response(int $processed = 0): array
    {
        return array_merge($this->totals, [
            'run_id'        => $this->runId,
            'source'        => $this->source,
            'processed'     => $processed,
            'remaining'     => count($this->folders) - $this->folderIndex,
            'total_folders' => count($this->folders),
            'done'          => $this->isDone(),
        ]);
    }

    /**
     * Save only plain arrays and scalar values, without autoloading them.
     *
     * @return void
     */
    public function save(): void
    {
        $previous = Database::getArrayOption(self::OPTION);
        $data     = [
            'source'       => $this->source,
            'run_id'       => $this->runId,
            'folder_index' => $this->folderIndex,
            'after_id'     => $this->afterId,
            'map'          => $this->map,
            'totals'       => $this->totals,
        ];
        try {
            if (!$this->snapshotSaved) {
                $snapshot = array_map(static fn(SourceFolder $folder): array => [
                    'id'        => $folder->id,
                    'parent_id' => $folder->parentId,
                    'name'      => $folder->name,
                    'position'  => $folder->position,
                ], $this->folders);
                self::saveOption(self::SNAPSHOT_PREFIX . $this->runId, $snapshot);
            }
            self::saveOption(self::OPTION, $data);
        } catch (Throwable $error) {
            if (!$this->snapshotSaved) {
                delete_option(self::SNAPSHOT_PREFIX . $this->runId);
            }
            throw $error;
        }
        $this->snapshotSaved = true;
        $previousRun         = Sanitize::str($previous['run_id'] ?? null);
        if ('' !== $previousRun && $previousRun !== $this->runId) {
            delete_option(self::SNAPSHOT_PREFIX . $previousRun);
        }
    }

    /**
     * Persist import state and detect failed writes.
     *
     * @param string                 $key  Option name.
     * @param array<array-key,mixed> $data Plain persisted values.
     *
     * @return void
     */
    private static function saveOption(string $key, array $data): void
    {
        if (!update_option($key, $data, false) && get_option($key) !== $data) {
            throw new RuntimeException(esc_html__('Import progress could not be saved. Retry the import.', 'foldsnap'));
        }
    }

    /**
     * Restore a saved run and its source folder snapshot.
     *
     * @return self|null
     */
    public static function load(): ?self
    {
        $data = Database::getArrayOption(self::OPTION);
        if (null === $data) {
            return null;
        }
        $snapshot = $data['folders'] ?? get_option(self::SNAPSHOT_PREFIX . Sanitize::str($data['run_id'] ?? null));
        if (!is_array($snapshot) || !is_array($data['map'] ?? null) || !is_array($data['totals'] ?? null)) {
            throw new RuntimeException(esc_html__('Saved import progress is invalid.', 'foldsnap'));
        }
        $folders = [];
        foreach ($snapshot as $row) {
            if (!is_array($row)) {
                throw new RuntimeException(esc_html__('Saved import progress is invalid.', 'foldsnap'));
            }
            $folders[] = new SourceFolder(
                Sanitize::toInt($row['id'] ?? null),
                Sanitize::toInt($row['parent_id'] ?? null),
                Sanitize::str($row['name'] ?? null),
                Sanitize::toInt($row['position'] ?? null)
            );
        }
        $state                = new self(Sanitize::str($data['source'] ?? null), $folders);
        $state->snapshotSaved = !isset($data['folders']);
        $state->runId         = Sanitize::str($data['run_id'] ?? null);
        $state->folderIndex   = Sanitize::toInt($data['folder_index'] ?? null);
        $state->afterId       = Sanitize::toInt($data['after_id'] ?? null);
        if ('' === $state->runId || $state->folderIndex < 0 || $state->folderIndex > count($folders) || $state->afterId < 0) {
            throw new RuntimeException(esc_html__('Saved import progress is invalid.', 'foldsnap'));
        }
        foreach ($data['map'] as $id => $target) {
            $state->map[Sanitize::toInt($id)] = Sanitize::toInt($target);
        }
        foreach (array_keys($state->totals) as $key) {
            $state->totals[$key] = Sanitize::toInt($data['totals'][$key] ?? null);
        }
        return $state;
    }
}
