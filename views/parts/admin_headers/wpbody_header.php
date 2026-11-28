<?php

/**
 * Admin body header template
 *
 * @package FoldSnap
 */

declare(strict_types=1);

use FoldSnap\Core\Views\View;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template variables are local to the View::render() include scope, not actually global.

$view = View::getInstance();

$pageTitle = $view->getDataValueString('pageTitle');

?>
<h1><?php echo esc_html($pageTitle); ?></h1>
