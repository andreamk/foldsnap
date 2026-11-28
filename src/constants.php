<?php

/**
 * Shared runtime constants for the plugin and uninstall entry points.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

define('FOLDSNAP_PATH', dirname(__DIR__));
define('FOLDSNAP_FILE', FOLDSNAP_PATH . '/foldsnap.php');
define('FOLDSNAP_PLUGIN_URL', plugins_url('', FOLDSNAP_FILE));
define('FOLDSNAP_LOGO_URL', FOLDSNAP_PLUGIN_URL . '/assets/images/foldsnap-admin.svg');
define('FOLDSNAP_VERSION', '1.0.0');
define('FOLDSNAP_BASENAME', plugin_basename(FOLDSNAP_FILE));
