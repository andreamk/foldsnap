<?php

/**
 * Independent WordPress process for counter concurrency tests.
 *
 * Database credentials travel through stdin, never command arguments or files.
 * Checkpoints pause real operations after their snapshots are read; no query,
 * return value or counter operation is replaced.
 *
 * @package FoldSnap\Tests\TestsUtils
 */

declare(strict_types=1);

use FoldSnap\Models\FolderModel;
use FoldSnap\Services\AttachmentLifecycleService;
use FoldSnap\Services\CountersRecalculator;
use FoldSnap\Services\FolderCounterService;
use FoldSnap\Services\FolderDeletionService;
use FoldSnap\Services\FolderRepository;
use FoldSnap\Services\MediaFolderAssignmentService;
use FoldSnap\Services\TaxonomyService;
use FoldSnap\Utils\Autoloader;

if ('cli' !== PHP_SAPI) {
    exit(1);
}

$line = fgets(STDIN);
if (!is_string($line)) {
    exit(2);
}
$config = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
foreach ($config['constants'] as $name => $value) {
    define($name, $value);
}
// Skip active plugins and their unrelated boot/cron side effects. Load the real
// services below against the same dedicated PHPUnit database and table prefix.
define('WP_INSTALLING', true);
define('WP_USE_THEMES', false);
$table_prefix = $config['prefix'];
require ABSPATH . 'wp-settings.php';
define('FOLDSNAP_PATH', dirname(__DIR__, 2));
require FOLDSNAP_PATH . '/src/Utils/Autoloader.php';
Autoloader::register();
TaxonomyService::register();

stream_set_timeout(STDIN, 30);
$checkpointReached = false;
$pause             = static function () use (&$checkpointReached): void {
    if ($checkpointReached) {
        return;
    }
    $checkpointReached = true;
    fwrite(STDOUT, "ready\n");
    if ("go\n" !== fgets(STDIN)) {
        throw new RuntimeException('Counter operation checkpoint was not released.');
    }
};

$counters    = new FolderCounterService();
$repository  = new FolderRepository($counters);
$assignments = new MediaFolderAssignmentService($repository, $counters);
$action      = $config['action'] ?? 'assign';

switch ($action) {
    case 'assign':
        // Assignment has resolved original memberships before reading metrics.
        add_filter('query', static function (string $sql) use ($pause): string {
            if (str_starts_with($sql, 'SELECT post_id, meta_key, meta_value')) {
                $pause();
            }
            return $sql;
        });
        $assignments->assign($config['folder_id'], $config['media_ids']);
        break;
    case 'reparent':
        // The repository captured its subtree totals before wp_update_term().
        add_action('edit_terms', $pause);
        $repository->update($config['folder_id'], parentId: $config['parent_id']);
        break;
    case 'delete_media':
        $lifecycle = new AttachmentLifecycleService($counters, $assignments);
        $lifecycle->register();
        // Pause after the lifecycle service captured the old folder/metrics.
        add_action('delete_attachment', $pause, 20);
        if (null === wp_delete_attachment($config['media_id'], true)) {
            throw new RuntimeException('Attachment deletion failed.');
        }
        $lifecycle->flush();
        break;
    case 'delete_folder':
        // FolderRepository already captured direct metrics and the old chain.
        add_action('pre_delete_term', $pause);
        (new FolderDeletionService($repository))->delete($config['folder_id'], 'root');
        break;
    case 'recalculate':
        // The batch's direct totals have been read before term meta is written.
        add_filter('update_term_metadata', static function (mixed $check, int $id, string $key) use ($pause): mixed {
            if (FolderModel::META_COUNT === $key) {
                $pause();
            }
            return $check;
        }, 10, 3);
        $recalculator = new CountersRecalculator($counters);
        $recalculator->reset();
        for ($chunk = 0; $chunk < 100; ++$chunk) {
            $result = $recalculator->processChunk(1000);
            if ($result['done']) {
                break;
            }
        }
        if (!$result['done']) {
            throw new RuntimeException('Concurrent recount did not complete.');
        }
        break;
    default:
        throw new RuntimeException('Unknown counter test operation.');
}

if (!$checkpointReached) {
    throw new RuntimeException('Operation did not reach its expected checkpoint.');
}
fwrite(STDOUT, "done\n");
