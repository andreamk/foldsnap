<?php

/**
 * Additive, repeatable import of third-party media organization.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Services\TpImport;

use FoldSnap\Services\AttachmentPermissions;
use FoldSnap\Core\TpSupport\AbstractTpImportAdapter;
use FoldSnap\Core\TpSupport\TpSupportRegistry;
use FoldSnap\Services\FolderCounterService;
use FoldSnap\Services\FolderRepository;
use FoldSnap\Services\MediaFolderAssignmentService;
use FoldSnap\Services\TaxonomyService;
use FoldSnap\Utils\Sanitize;
use InvalidArgumentException;
use RuntimeException;
use WP_Post;
use wpdb;

final class TpImportService
{
    private const PAGE_SIZE = 200;

    /**
     * Register distinct source adapters for folder imports.
     *
     * @param FolderResolver                $resolver    Destination folder resolution.
     * @param MediaFolderAssignmentService  $assignments Destination assignment and counters.
     * @param list<AbstractTpImportAdapter> $adapters    Supported source readers.
     */
    public function __construct(
        private readonly FolderResolver $resolver,
        private readonly MediaFolderAssignmentService $assignments,
        private readonly array $adapters
    ) {
        $keys = array_map(static fn(AbstractTpImportAdapter $adapter): string => $adapter->getKey(), $adapters);
        if (count($keys) !== count(array_unique($keys))) {
            throw new InvalidArgumentException(esc_html__('Import source identifiers must be unique.', 'foldsnap'));
        }
    }

    /**
     * Compose the standard import service without loading source plugins.
     *
     * @return self
     */
    public static function create(): self
    {
        $counters = new FolderCounterService();
        $folders  = new FolderRepository($counters);
        return new self(
            new FolderResolver($folders),
            new MediaFolderAssignmentService($folders, $counters),
            TpSupportRegistry::getImportAdapters()
        );
    }

    /**
     * Describe all supported sources and their availability on this site.
     *
     * @return array<string,array{label:string,notes:string,available:bool}> Display data indexed by adapter key.
     */
    public function getSources(): array
    {
        $sources = [];
        foreach ($this->adapters as $adapter) {
            $sources[$adapter->getKey()] = [
                'label'     => $adapter->getLabel(),
                'notes'     => $adapter->getImportNotes(),
                'available' => $adapter->isAvailable(),
            ];
        }
        return $sources;
    }

    /**
     * Drain the current import for PHP callers with no HTTP time limit.
     *
     * @param string $source Adapter key.
     *
     * @return array{created:int,reused:int,assigned:int,skipped:int}
     */
    public function import(string $source): array
    {
        $pending = ImportProgress::load();
        $runId   = null !== $pending && !$pending->isDone() && $pending->source === $source ? $pending->runId : '';
        $result  = $this->processChunk($source, self::PAGE_SIZE, $runId);
        while (!$result['done']) {
            $result = $this->processChunk($source, self::PAGE_SIZE, $result['run_id']);
        }
        return [
            'created'  => $result['created'],
            'reused'   => $result['reused'],
            'assigned' => $result['assigned'],
            'skipped'  => $result['skipped'],
        ];
    }

    /**
     * Run one bounded chunk of the single site-wide import.
     *
     * @param string $source Adapter key.
     * @param int    $limit  Maximum folder/media work items in this request.
     * @param string $runId  Continuation identity; stale requests cannot restart a job.
     *
     * @return array{run_id:string,source:string,processed:int,remaining:int,total_folders:int,done:bool,created:int,reused:int,assigned:int,skipped:int}
     */
    public function processChunk(string $source, int $limit = self::PAGE_SIZE, string $runId = ''): array
    {
        $limit = max(1, min(self::PAGE_SIZE, $limit));
        $lock  = $this->acquireLock();
        try {
            $state = ImportProgress::load();
            if ('' === $runId) {
                if (null !== $state && !$state->isDone()) {
                    throw new RuntimeException(esc_html__('An import is already in progress. Reload the page to resume it.', 'foldsnap'), 409);
                }
                $adapter = $this->getAdapter($source);
                $state   = new ImportProgress($source, $this->orderFolders($adapter));
                $state->save();
            } else {
                if (null === $state || $state->runId !== $runId || $state->source !== $source) {
                    throw new InvalidArgumentException(esc_html__('This import is no longer current. Reload the page to continue.', 'foldsnap'));
                }
                $adapter = $this->getAdapter($state->source);
            }
            $processed = 0;
            while (!$state->isDone() && $processed < $limit) {
                $folder = $state->folders[$state->folderIndex];
                if (!isset($state->map[$folder->id])) {
                    $resolved                = $this->resolver->resolve($source, $folder, $state->map[$folder->parentId]);
                    $state->map[$folder->id] = $resolved['id'];
                    ++$state->totals[$resolved['created'] ? 'created' : 'reused'];
                    ++$processed;
                    $state->save();
                    if ($processed >= $limit) {
                        break;
                    }
                }
                $pageSize                   = $limit - $processed;
                $ids                        = $adapter->getAttachmentIds($folder->id, $state->afterId, $pageSize);
                $media                      = $this->importMediaPage($ids, $state->map[$folder->id], $state->afterId);
                $state->afterId             = $media['after_id'];
                $state->totals['assigned'] += $media['assigned'];
                $state->totals['skipped']  += $media['skipped'];
                $processed                 += max(1, count($ids));
                if (count($ids) < $pageSize) {
                    ++$state->folderIndex;
                    $state->afterId = 0;
                }
                $state->save();
            }
            return $state->response($processed);
        } finally {
            $this->releaseLock($lock);
        }
    }

    /**
     * Resolve an available import adapter by source key.
     *
     * @param string $source Requested source key.
     *
     * @return AbstractTpImportAdapter
     */
    private function getAdapter(string $source): AbstractTpImportAdapter
    {
        foreach ($this->adapters as $adapter) {
            if ($adapter->getKey() === $source && $adapter->isAvailable()) {
                return $adapter;
            }
        }
        throw new InvalidArgumentException(esc_html__('The selected import source is unavailable or unsupported.', 'foldsnap'));
    }

    /**
     * Validate the entire hierarchy before writing and walk it parent-first.
     *
     * @param AbstractTpImportAdapter $adapter Source reader.
     *
     * @return list<SourceFolder>
     */
    private function orderFolders(AbstractTpImportAdapter $adapter): array
    {
        $byId     = [];
        $children = [];
        foreach ($adapter->getFolders() as $folder) {
            if (isset($byId[$folder->id])) {
                throw new InvalidArgumentException(esc_html__('The source contains duplicate folder identities.', 'foldsnap'));
            }
            $byId[$folder->id]             = $folder;
            $children[$folder->parentId][] = $folder;
        }
        foreach ($children as &$siblings) {
            usort($siblings, static fn(SourceFolder $a, SourceFolder $b): int => [$a->position, $a->id] <=> [$b->position, $b->id]);
        }
        unset($siblings);

        $ordered = $children[0] ?? [];
        for ($index = 0; $index < count($ordered); ++$index) {
            foreach ($children[$ordered[$index]->id] ?? [] as $child) {
                $ordered[] = $child;
            }
        }
        if (count($ordered) !== count($byId)) {
            throw new InvalidArgumentException(esc_html__('The source folder hierarchy contains a cycle or a missing parent.', 'foldsnap'));
        }
        return $ordered;
    }

    /**
     * Process a page of attachment assignments for one source folder.
     *
     * @param list<int> $ids          Ordered source attachment IDs.
     * @param int       $targetFolder Destination folder ID.
     * @param int       $afterId      Previous exclusive cursor.
     *
     * @return array{assigned:int,skipped:int,after_id:int}
     */
    private function importMediaPage(array $ids, int $targetFolder, int $afterId): array
    {
        $result = [
            'assigned' => 0,
            'skipped'  => 0,
            'after_id' => $afterId,
        ];
        if ([] === $ids) {
            return $result;
        }
        _prime_post_caches($ids, false, false);
        $terms = wp_get_object_terms($ids, TaxonomyService::TAXONOMY_NAME, ['fields' => 'all_with_object_id']);
        if (is_wp_error($terms)) {
            throw new RuntimeException(esc_html__('Existing media assignments could not be read.', 'foldsnap'));
        }
        $assigned = array_fill_keys(array_map(Sanitize::toInt(...), array_column($terms, 'object_id')), true);
        $eligible = [];
        foreach ($ids as $id) {
            if ($id <= $result['after_id']) {
                throw new RuntimeException(esc_html__('The import source returned an invalid attachment page.', 'foldsnap'));
            }
            $result['after_id'] = $id;
            $post               = get_post($id);
            if (
                !$post instanceof WP_Post ||
                'attachment' !== $post->post_type ||
                'trash' === $post->post_status ||
                !AttachmentPermissions::canEdit($id)
            ) {
                ++$result['skipped'];
                continue;
            }
            if (isset($assigned[$id])) {
                ++$result['skipped'];
                continue;
            }
            $eligible[] = $id;
        }
        $this->assignments->assign($targetFolder, $eligible);
        $result['assigned'] = count($eligible);
        return $result;
    }

    /**
     * Serialize imports across sources. Connection-scoped locks survive no crashed request.
     *
     * @return string Acquired database lock name.
     */
    private function acquireLock(): string
    {
        /** @var wpdb $wpdb */
        global $wpdb;
        $lock = 'foldsnap_tp_import_' . md5(site_url() . ':' . $wpdb->prefix);
        // WordPress has no connection-scoped lock API; a cached result would not acquire a lock.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $acquired = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock));
        if ('1' !== $acquired) {
            throw new RuntimeException(
                esc_html__('Another import request is running, or the import lock could not be acquired. Retry shortly.', 'foldsnap'),
                409
            );
        }
        return $lock;
    }

    /**
     * Release the database lock held by an import chunk.
     *
     * @param string $lock Acquired connection-scoped lock name.
     *
     * @return void
     */
    private function releaseLock(string $lock): void
    {
        /** @var wpdb $wpdb */
        global $wpdb;
        // Release the database lock immediately; there is no WordPress lock API or cacheable result.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
}
