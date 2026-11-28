<?php

/**
 * Uninstall script
 *
 * Executed when the plugin is deleted from WordPress.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

use FoldSnap\Core\Uninstall;
use FoldSnap\Utils\Autoloader;

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

require_once __DIR__ . '/src/constants.php';
require_once FOLDSNAP_PATH . '/src/Utils/Autoloader.php';
Autoloader::register();

Uninstall::run();
