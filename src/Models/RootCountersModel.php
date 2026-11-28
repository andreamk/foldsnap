<?php

/**
 * Singleton persistence model for all virtual Root counters.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Models;

use FoldSnap\Utils\Classes\AbstractSingleton;
use FoldSnap\Utils\Classes\TraitSerializationGuard;
use FoldSnap\Services\Database;
use FoldSnap\Utils\Sanitize;

final class RootCountersModel extends AbstractSingleton
{
    use TraitSerializationGuard;

    public const OPTION_NAME = 'foldsnap_opt_root_counters';

    private const KEY_MEDIA_COUNT     = 'media_count';
    private const KEY_ORIGINAL_SIZE   = 'original_size';
    private const KEY_DISK_FILE_COUNT = 'disk_file_count';
    private const KEY_DISK_SIZE       = 'disk_size';

    private int $mediaCount    = 0;
    private int $originalSize  = 0;
    private int $diskFileCount = 0;
    private int $diskSize      = 0;

    /**
     * Build the singleton directly from its persisted option.
     */
    protected function __construct()
    {
        if (! $this->reload()) {
            $this->save();
        }
    }

    /**
     * Replace every metric and persist the complete model.
     *
     * @param int $mediaCount    Attachment count.
     * @param int $originalSize  Uploaded-original bytes.
     * @param int $diskFileCount Physical file count.
     * @param int $diskSize      Physical bytes.
     *
     * @return void
     */
    public function setTotals(
        int $mediaCount,
        int $originalSize,
        int $diskFileCount,
        int $diskSize
    ): void {
        $this->mediaCount    = max(0, $mediaCount);
        $this->originalSize  = max(0, $originalSize);
        $this->diskFileCount = max(0, $diskFileCount);
        $this->diskSize      = max(0, $diskSize);
        $this->save();
    }

    /**
     * Atomically apply all four deltas to the one JSON option row.
     *
     * @param int $mediaCountDelta   Signed attachment delta.
     * @param int $originalSizeDelta Signed uploaded-original byte delta.
     * @param int $diskFileDelta     Signed physical-file delta.
     * @param int $diskSizeDelta     Signed physical-byte delta.
     *
     * @return void
     */
    public function adjust(
        int $mediaCountDelta,
        int $originalSizeDelta,
        int $diskFileDelta,
        int $diskSizeDelta
    ): void {
        $this->saveIfMissing();

        Database::atomicAdjustJsonOption(
            self::OPTION_NAME,
            [
                self::KEY_MEDIA_COUNT     => $mediaCountDelta,
                self::KEY_ORIGINAL_SIZE   => $originalSizeDelta,
                self::KEY_DISK_FILE_COUNT => $diskFileDelta,
                self::KEY_DISK_SIZE       => $diskSizeDelta,
            ]
        );
        $this->reload();
    }

    /**
     * Persist the complete model in its single non-autoloaded option.
     *
     * @return void
     */
    public function save(): void
    {
        Database::saveJsonOption(self::OPTION_NAME, $this->toArray());
    }

    /**
     * Return the site-wide attachment count.
     *
     * @return int Number of attachments in the Media Library.
     */
    public function getMediaCount(): int
    {
        return $this->mediaCount;
    }

    /**
     * Return the total size of all uploaded originals.
     *
     * @return int Total uploaded-original size in bytes.
     */
    public function getOriginalSize(): int
    {
        return $this->originalSize;
    }

    /**
     * Return the site-wide physical file count.
     *
     * @return int Number of readable local files across all attachments.
     */
    public function getDiskFileCount(): int
    {
        return $this->diskFileCount;
    }

    /**
     * Return the site-wide physical disk usage.
     *
     * @return int Total size in bytes of all readable local attachment files.
     */
    public function getDiskSize(): int
    {
        return $this->diskSize;
    }

    /**
     * Export all Root counters for persistence.
     *
     * @return array{media_count:int,original_size:int,disk_file_count:int,disk_size:int} Current counter values keyed for JSON persistence.
     */
    public function toArray(): array
    {
        return [
            self::KEY_MEDIA_COUNT     => $this->mediaCount,
            self::KEY_ORIGINAL_SIZE   => $this->originalSize,
            self::KEY_DISK_FILE_COUNT => $this->diskFileCount,
            self::KEY_DISK_SIZE       => $this->diskSize,
        ];
    }

    /**
     * Reload all counters from the persisted option.
     *
     * @return bool Whether a valid persisted value was loaded.
     */
    private function reload(): bool
    {
        $values = Database::getJsonOption(self::OPTION_NAME);
        if (null === $values) {
            $this->mediaCount    = 0;
            $this->originalSize  = 0;
            $this->diskFileCount = 0;
            $this->diskSize      = 0;
            return false;
        }

        $this->mediaCount    = max(0, Sanitize::toInt($values[self::KEY_MEDIA_COUNT] ?? 0));
        $this->originalSize  = max(0, Sanitize::toInt($values[self::KEY_ORIGINAL_SIZE] ?? 0));
        $this->diskFileCount = max(0, Sanitize::toInt($values[self::KEY_DISK_FILE_COUNT] ?? 0));
        $this->diskSize      = max(0, Sanitize::toInt($values[self::KEY_DISK_SIZE] ?? 0));
        return true;
    }

    /**
     * Persist the default counters when the option does not exist.
     *
     * @return void
     */
    private function saveIfMissing(): void
    {
        if (null === Database::getJsonOption(self::OPTION_NAME)) {
            $this->save();
        }
    }
}
