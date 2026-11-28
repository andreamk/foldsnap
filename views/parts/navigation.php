<?php

/**
 * Hierarchical page navigation.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

use FoldSnap\Core\Controllers\SubMenuItem;
use FoldSnap\Core\Views\View;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template variables are local to the View::render() include scope, not actually global.

$view = View::getInstance();
/** @var list<list<SubMenuItem>> $menuLevels */
$menuLevels = $view->getDataValueArray('menuLevels', []);
?>
<?php foreach ($menuLevels as $items) : ?>
    <nav class="nav-tab-wrapper foldsnap-navigation">
        <?php foreach ($items as $item) : ?>
            <a href="<?php echo esc_url($item->getLink()); ?>"
               class="nav-tab <?php echo $item->isActive() ? 'nav-tab-active' : ''; ?>">
                <?php echo esc_html($item->getLabel()); ?>
            </a>
        <?php endforeach; ?>
    </nav>
<?php endforeach; ?>
