<?php

/**
 * Bridges WordPress attachment upload/delete events to folder counters.
 *
 * Both hooks queue their work and flush at `shutdown` so bulk uploads
 * collapse to a single round-trip.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Services;

use FoldSnap\Utils\SanitizeInput;
use Throwable;

class AttachmentLifecycleService
{
    public const UPLOAD_NONCE_ACTION = 'foldsnap_upload_folder';
    public const UPLOAD_NONCE_FIELD  = 'foldsnap_folder_nonce';
    public const UPLOAD_FOLDER_FIELD = 'foldsnap_folder_id';
    private readonly AttachmentStorageService $storage;

    /** @var array<int, int> attachmentId => requested folder ID */
    private array $pendingUploadFolders = [];

    /** @var array<int,array{original_size:int,disk_file_count:int,disk_size:int}> */
    private array $pendingAdditions = [];

    /** @var array<int,array{folderId:int,original_size:int,disk_file_count:int,disk_size:int}> */
    private array $pendingDeletions = [];

    /** @var bool Whether shutdown hook has been registered for this request */
    private bool $shutdownRegistered = false;

    /**
     * @param FolderCounterService              $counters    Chain-delta + Root cache writer.
     * @param MediaFolderAssignmentService|null $assignments Optional upload assignment writer.
     * @param AttachmentStorageService|null     $storage     Physical storage snapshot service.
     */
    public function __construct(
        private readonly FolderCounterService $counters,
        private readonly ?MediaFolderAssignmentService $assignments = null,
        ?AttachmentStorageService $storage = null
    ) {
        $this->storage = $storage ?? new AttachmentStorageService();
    }

    /**
     * Wire up WordPress hooks
     *
     * @return void
     */
    public function register(): void
    {
        add_action('add_attachment', [$this, 'onAttachmentAdded'], 10, 1);
        add_filter('wp_generate_attachment_metadata', [$this, 'onMetadataGenerated'], 10, 3);
        add_action('delete_attachment', [$this, 'onAttachmentDelete'], 10, 1);
        add_action('foldsnap_flush_attachment_counters', [$this, 'flush']);
    }

    /**
     * Capture the requested upload folder while the async upload request is live.
     *
     * Assignment is deferred until metadata generation so filesize-based folder
     * counters can be updated in the same operation.
     *
     * @param int $attachmentId New attachment ID.
     *
     * @return void
     */
    public function onAttachmentAdded(int $attachmentId): void
    {
        if (! current_user_can('upload_files')) {
            return;
        }

        $nonce = SanitizeInput::str(INPUT_POST, self::UPLOAD_NONCE_FIELD);
        if ('' === $nonce || ! wp_verify_nonce($nonce, self::UPLOAD_NONCE_ACTION)) {
            return;
        }

        $folderId = SanitizeInput::toInt(INPUT_POST, self::UPLOAD_FOLDER_FIELD, 0);
        if ($folderId > 0) {
            $this->pendingUploadFolders[(int) $attachmentId] = $folderId;
        }
    }

    /**
     * Persist the physical snapshot and update incremental counters.
     *
     * Create context queues all storage metrics plus one media item and applies
     * the requested upload folder. Update context applies metric differences
     * without changing media count. Returns metadata unchanged.
     *
     * @param mixed  $metadata     The attachment metadata array.
     * @param int    $attachmentId Attachment post ID.
     * @param string $context      'create' for initial upload, 'update' otherwise.
     *
     * @return mixed
     */
    public function onMetadataGenerated(mixed $metadata, int $attachmentId, string $context = 'create'): mixed
    {
        $attachmentId = (int) $attachmentId;
        $oldMetrics   = 'create' === $context
            ? [
                'original_size'   => 0,
                'disk_file_count' => 0,
                'disk_size'       => 0,
            ]
            : Database::getStoredAttachmentStorageMetrics($attachmentId);
        $newMetrics   = $this->storage->refreshStoredMetrics(
            $attachmentId,
            is_array($metadata) ? $metadata : []
        );

        if ('create' === $context) {
            $folderId = $this->pendingUploadFolders[$attachmentId] ?? 0;
            unset($this->pendingUploadFolders[$attachmentId]);

            if ($folderId > 0 && null !== $this->assignments) {
                try {
                    $this->assignments->assign($folderId, [$attachmentId]);
                } catch (Throwable $throwable) {
                    // Upload must remain successful if a stale/deleted folder
                    // was selected; the attachment simply stays in Root.
                    unset($throwable);
                }
            }

            $this->pendingAdditions[$attachmentId] = $newMetrics;
            $this->ensureShutdownHook();
            return $metadata;
        }

        $originalSizeDelta = $newMetrics['original_size'] - $oldMetrics['original_size'];
        $diskFileDelta     = $newMetrics['disk_file_count'] - $oldMetrics['disk_file_count'];
        $diskSizeDelta     = $newMetrics['disk_size'] - $oldMetrics['disk_size'];
        if (0 !== $originalSizeDelta || 0 !== $diskFileDelta || 0 !== $diskSizeDelta) {
            $folderId = $this->getAttachmentFolderId($attachmentId);
            if ($folderId > 0) {
                $this->counters->applyChainDelta(
                    FolderTreeNavigator::ancestorIds($folderId),
                    $originalSizeDelta,
                    0,
                    $diskFileDelta,
                    $diskSizeDelta
                );
            }
            $this->counters->adjustRoot($originalSizeDelta, 0, $diskFileDelta, $diskSizeDelta);
        }

        return $metadata;
    }

    /**
     * Read the folder assignment and storage metrics, then queue deletion.
     *
     * Runs while the post still exists; the queued entry is flushed at
     * shutdown.
     *
     * @param int $attachmentId Attachment post ID.
     *
     * @return void
     */
    public function onAttachmentDelete(int $attachmentId): void
    {
        $attachmentId = (int) $attachmentId;
        if ($attachmentId <= 0) {
            return;
        }

        $folderId = 0;
        $terms    = wp_get_object_terms($attachmentId, TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']);
        if (is_array($terms) && ! empty($terms) && is_numeric($terms[0])) {
            $folderId = (int) $terms[0];
        }

        $metrics = Database::getStoredAttachmentStorageMetrics($attachmentId);
        $this->pendingDeletions[$attachmentId] = [
            'folderId'        => $folderId,
            'original_size'   => $metrics['original_size'],
            'disk_file_count' => $metrics['disk_file_count'],
            'disk_size'       => $metrics['disk_size'],
        ];
        $this->ensureShutdownHook();
    }

    /**
     * Flush both queues at end of request.
     *
     * @return void
     */
    public function flush(): void
    {
        $this->flushAdditions();
        $this->flushDeletions();
    }

    /**
     * Apply pending additions to the global Root counters
     *
     * @return void
     */
    private function flushAdditions(): void
    {
        if (empty($this->pendingAdditions)) {
            return;
        }

        $originalSizeDelta = 0;
        $countDelta        = 0;
        $diskFileDelta     = 0;
        $diskSizeDelta     = 0;
        foreach ($this->pendingAdditions as $metrics) {
            $originalSizeDelta += $metrics['original_size'];
            $diskFileDelta     += $metrics['disk_file_count'];
            $diskSizeDelta     += $metrics['disk_size'];
            ++$countDelta;
        }

        $this->pendingAdditions = [];

        $this->counters->adjustRoot(
            $originalSizeDelta,
            $countDelta,
            $diskFileDelta,
            $diskSizeDelta
        );
    }

    /**
     * Apply pending deletions to ancestor chains and Root
     *
     * @return void
     */
    private function flushDeletions(): void
    {
        if (empty($this->pendingDeletions)) {
            return;
        }

        /** @var array<int,array{count:int,original_size:int,disk_file_count:int,disk_size:int}> $byFolder */
        $byFolder         = [];
        $rootOriginalSize = 0;
        $rootCount        = 0;
        $rootDiskFiles    = 0;
        $rootDiskSize     = 0;

        foreach ($this->pendingDeletions as $entry) {
            $folderId = $entry['folderId'];

            $rootOriginalSize += $entry['original_size'];
            $rootDiskFiles    += $entry['disk_file_count'];
            $rootDiskSize     += $entry['disk_size'];
            ++$rootCount;

            if ($folderId > 0) {
                $byFolder[$folderId] ??= [
                    'count'           => 0,
                    'original_size'   => 0,
                    'disk_file_count' => 0,
                    'disk_size'       => 0,
                ];
                ++$byFolder[$folderId]['count'];
                $byFolder[$folderId]['original_size']   += $entry['original_size'];
                $byFolder[$folderId]['disk_file_count'] += $entry['disk_file_count'];
                $byFolder[$folderId]['disk_size']       += $entry['disk_size'];
            }
        }

        $this->pendingDeletions = [];

        foreach ($byFolder as $folderId => $delta) {
            $chain = FolderTreeNavigator::ancestorIds($folderId);
            $this->counters->applyChainDelta(
                $chain,
                -$delta['original_size'],
                -$delta['count'],
                -$delta['disk_file_count'],
                -$delta['disk_size']
            );
        }

        $this->counters->adjustRoot(
            -$rootOriginalSize,
            -$rootCount,
            -$rootDiskFiles,
            -$rootDiskSize
        );
    }

    /**
     * Resolve the attachment's direct FoldSnap folder.
     *
     * @param int $attachmentId Attachment ID.
     *
     * @return int Folder ID, or 0 when unassigned.
     */
    private function getAttachmentFolderId(int $attachmentId): int
    {
        $terms = wp_get_object_terms(
            $attachmentId,
            TaxonomyService::TAXONOMY_NAME,
            ['fields' => 'ids']
        );

        if (! is_array($terms) || ! isset($terms[0]) || ! is_numeric($terms[0])) {
            return 0;
        }

        return (int) $terms[0];
    }

    /**
     * Register the shutdown handler at most once per request
     *
     * @return void
     */
    private function ensureShutdownHook(): void
    {
        if ($this->shutdownRegistered) {
            return;
        }
        $this->shutdownRegistered = true;
        add_action(
            'shutdown',
            function (): void {
                $this->flush();
            },
            100
        );
    }
}
