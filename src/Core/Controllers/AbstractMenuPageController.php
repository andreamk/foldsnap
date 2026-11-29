<?php

/**
 * Abstract class that manages a menu page and sub-menus.
 * Rendering the page automatically generates the page wrapper and hierarchical navigation.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Core\Controllers;

use FoldSnap\Core\Views\View;
use Error;
use Exception;

abstract class AbstractMenuPageController extends AbstractSinglePageController
{
    protected string $parentSlug = '';
    protected string $menuLabel  = '';
    protected string $iconUrl    = '';
    protected int $menuPos       = 100;
    /** @var SubMenuItem[] */
    protected array $subMenus = [];

    /**
     * Build the admin link for a path within this menu page.
     *
     * @param list<string>        $path      Navigation slugs.
     * @param array<string,mixed> $extraData Additional query parameters.
     *
     * @return string
     */
    public function getMenuLink(array $path = [], array $extraData = []): string
    {
        return Ctrl::getMenuLink($this->pageSlug, $path, $extraData);
    }

    /**
     * Prepare the active navigation levels for the page template.
     *
     * @return void
     */
    protected function setTemplateData(): void
    {
        parent::setTemplateData();
        $path            = $this->getCurrentPath();
        $prefix          = [];
        $menuLevels      = [];
        $currentMenuItem = null;
        foreach ($path as $segment) {
            $items = $this->getSubMenuItems(implode('/', $prefix));
            foreach ($items as $item) {
                $item->setNavigation(
                    $this->getMenuLink([...$prefix, $item->getSlug()]),
                    $item->getSlug() === $segment
                );
                if ($item->isActive()) {
                    $currentMenuItem = $item;
                }
            }
            $menuLevels[] = $items;
            $prefix[]     = $segment;
        }
        $view = View::getInstance();
        $view->setGlobalValue('menuLevels', $menuLevels);
        $view->setGlobalValue('currentMenuItem', $currentMenuItem);
    }

    /**
     * Select the WordPress admin body header template.
     *
     * @param list<string> $currentPath Resolved navigation path.
     *
     * @return string
     */
    protected function getBodyHeaderTpl(array $currentPath): string
    {
        return 'parts/admin_headers/wpbody_header';
    }

    /**
     * Render page
     *
     * @return void
     */
    public function render(): void
    {
        try {
            do_action(
                'foldsnap_before_render_page_' . $this->pageSlug,
                $this->getCurrentPath()
            );
            View::setStripSpaces(true);
            $view = View::getInstance();
            $view->render('page/page_header');
            $view->render('parts/messages');
            $view->render(
                $this->getBodyHeaderTpl(
                    $this->getCurrentPath()
                )
            );
            $view->render('parts/navigation');
            do_action(
                'foldsnap_render_page_content_' . $this->pageSlug,
                $this->getCurrentPath()
            );
            $view->render('page/page_footer');

            do_action(
                'foldsnap_after_render_page_' . $this->pageSlug,
                $this->getCurrentPath()
            );
        } catch (Exception | Error $e) {
            echo '<pre>' . esc_html($e->getMessage() . "\n" . $e->getTraceAsString()) . '</pre>';
        }
    }

    /**
     * Return current position
     *
     * @return int
     */
    public function getPosition(): int
    {
        return $this->menuPos;
    }

    /**
     * Register admin page
     *
     * @return false|string
     */
    public function registerMenu(): false|string
    {
        if (strlen($this->menuLabel) == 0) {
            return false;
        }

        if (!$this->isEnabled() || !current_user_can($this->capatibility)) {
            return false;
        }

        /** @var string $pageTitle */
        $pageTitle = apply_filters('foldsnap_page_title_' . $this->pageSlug, $this->pageTitle);
        /** @var string $menuLabel */
        $menuLabel = apply_filters('foldsnap_menu_label_' . $this->pageSlug, $this->menuLabel);

        add_action('admin_init', [$this, 'run']);

        if (strlen($this->parentSlug) > 0) {
            $this->menuHookSuffix = add_submenu_page(
                $this->parentSlug,
                $pageTitle,
                $menuLabel,
                $this->capatibility,
                $this->pageSlug,
                [
                    $this,
                    'render',
                ],
                $this->menuPos
            );
        } else {
            $this->menuHookSuffix = add_menu_page(
                $pageTitle,
                $menuLabel,
                $this->capatibility,
                $this->pageSlug,
                [
                    $this,
                    'render',
                ],
                $this->iconUrl,
                $this->menuPos
            );
        }

        add_action('admin_print_styles-' . $this->menuHookSuffix, [$this, 'pageStyles'], 20);
        add_action('admin_print_scripts-' . $this->menuHookSuffix, [$this, 'pageScripts'], 20);

        return $this->menuHookSuffix;
    }

    /**
     * Return true if this controller is main page
     *
     * @return boolean
     */
    public function isMainPage(): bool
    {
        return (strlen($this->parentSlug) === 0);
    }

    /**
     * Return sub menu full list
     *
     * @return SubMenuItem[]
     */
    protected function getSubMenuList(): array
    {
        /** @var SubMenuItem[] */
        return apply_filters('foldsnap_sub_menu_items_' . $this->pageSlug, []);
    }

    /**
     * Return list of sub menus of full parent path
     *
     * @param string $parent full parent path
     *
     * @return SubMenuItem[]
     */
    protected function getSubMenuItems(string $parent = ''): array
    {
        /** @var SubMenuItem[] */
        $subMenus = $this->getSubMenuList();

        $result = array_filter($subMenus, function (SubMenuItem $item) use ($parent): bool {
            if (!$item->userCan()) {
                return false;
            }
            return $item->getParent() === $parent;
        });

        uksort($result, function ($a, $b) use ($result): int {
            if ($result[$a]->getPosition() == $result[$b]->getPosition()) {
                if ($a == $b) {
                    return 0;
                } elseif ($a > $b) {
                    return 1;
                } else {
                    return -1;
                }
            } elseif ($result[$a]->getPosition() > $result[$b]->getPosition()) {
                return 1;
            } else {
                return -1;
            }
        });

        return array_values($result);
    }

    /**
     * Resolve registered children and fill omitted levels with accessible defaults.
     * A parent is its full path, so the same slug can occur in separate branches.
     *
     * @return list<string>
     */
    public function getCurrentPath(): array
    {
        $path  = [];
        $items = $this->getSubMenuList();
        foreach (Ctrl::getPath() as $segment) {
            $parent   = implode('/', $path);
            $selected = null;
            foreach ($items as $item) {
                if ($item->getParent() === $parent && $item->getSlug() === $segment) {
                    $selected = $item;
                    break;
                }
            }
            if (null === $selected) {
                self::notFoundDie();
                return [];
            }
            if (!$selected->userCan()) {
                self::notPermsDie();
            }
            $path[] = $segment;
        }
        while (($default = $this->getDefaultSubMenuSlug(implode('/', $path))) !== '') {
            $path[] = $default;
        }
        return $path;
    }

    /**
     * Check access to the page and its selected navigation path.
     *
     * @return void
     */
    protected function capabilityCheck(): void
    {
        parent::capabilityCheck();
        $this->getCurrentPath();
    }

    /**
     * Return sub menu slugs for given parent
     *
     * @param string $parent full parent path
     *
     * @return string[]
     */
    protected function getSubMenuSlugs(string $parent = ''): array
    {
        $result = [];
        foreach ($this->getSubMenuItems($parent) as $item) {
            $result[] = $item->getSlug();
        }
        return $result;
    }

    /**
     * Check if $slug is child of $parent
     *
     * @param string $slug   navigation slug
     * @param string $parent full parent path
     *
     * @return boolean
     */
    protected function slugExists(string $slug, string $parent = ''): bool
    {
        if (strlen($slug) === 0) {
            return false;
        }

        return in_array($slug, $this->getSubMenuSlugs($parent), true);
    }

    /**
     * Return default sub menu slug or empty string if don't exists
     *
     * @param string $parent navigation slug
     *
     * @return string
     */
    protected function getDefaultSubMenuSlug(string $parent = ''): string
    {
        /** @var string|false $slug */
        $slug = apply_filters('foldsnap_default_path_segment_' . $this->pageSlug, false, $parent);

        if (!is_string($slug) || strlen($slug) === 0 || !$this->slugExists($slug, $parent)) {
            $slugs = $this->getSubMenuSlugs($parent);
            return (count($slugs) === 0) ? '' : $slugs[0];
        }

        return $slug;
    }
}
