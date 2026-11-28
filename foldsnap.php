<?php

/**
 * Plugin Name: FoldSnap
 * Plugin URI: https://github.com/andreamk/foldsnap
 * Description: Adds folder management capabilities to the WordPress admin media library.
 * Version: 1.0.0
 * Requires at least: 7.1
 * Requires PHP: 8.1
 * Author: Andrea Leoni
 * Author URI: https://amkdeveloper.com/
 * Text Domain: foldsnap
 * Domain Path: /languages
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

declare(strict_types=1);

use FoldSnap\Core\Bootstrap;
use FoldSnap\Utils\Autoloader;

defined('ABSPATH') || exit;

require_once __DIR__ . '/src/constants.php';

require_once FOLDSNAP_PATH . '/src/Utils/Autoloader.php';
Autoloader::register();

Bootstrap::init();
