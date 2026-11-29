<?php

/**
 * Abstract class that manages a single page in WordPress administration without an entry in the menu.
 * The basic render function doesn't handle anything and all content must be generated in the content, including the wrapper.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Core\Controllers;

use FoldSnap\Core\Views\View;
use FoldSnap\Utils\Sanitize;
use Error;
use Exception;

abstract class AbstractSinglePageController extends AbstractController
{
    protected string $pageSlug     = '';
    protected string $pageTitle    = '';
    protected string $capatibility = '';
    /** @var mixed[] */
    protected array $renderData = [];
    /** @var false|string */
    protected $menuHookSuffix = false;

    /**
     * Method called on WordPress hook init action
     *
     * @return void
     */
    public function hookWpInit(): void
    {
        // empty
    }

    /**
     * Determine whether this page participates in registration.
     *
     * @return boolean if is false the controller isn't initialized
     */
    public function isEnabled(): bool
    {
        return true;
    }

    /**
     * Return true if this controller is main page
     *
     * @return boolean
     */
    public function isMainPage(): bool
    {
        return true;
    }

    /**
     * Return menu position
     *
     * @return int
     */
    public function getPosition(): int
    {
        return 0;
    }

    /**
     * Set template global data values
     *
     * @return void
     */
    protected function setTemplateData(): void
    {
        $view = View::getInstance();
        $view->setGlobalValue('pageTitle', $this->pageTitle);
        $view->setGlobalValue('currentPath', $this->getCurrentPath());
    }

    /**
     * Execute controller actions
     *
     * @return void
     */
    protected function runActions(): void
    {
        $resultData = [
            'actionsError'   => false,
            'errorMessage'   => '',
            'successMessage' => '',
        ];
        $view       = View::getInstance();

        try {
            do_action('foldsnap_before_run_actions_' . $this->pageSlug);
            $isActionCalled = false;
            if (($currentAction = Ctrl::getAction()) !== false) {
                $actions = $this->getActions();
                foreach ($actions as $action) {
                    if (!$action instanceof PageAction) {
                        continue;
                    }
                    if ($action->isCurrentAction($this->pageSlug, $this->getCurrentPath(), $currentAction)) {
                        $action->exec($resultData);
                        $isActionCalled = true;
                    }
                }
            }
            do_action('foldsnap_after_run_actions_' . $this->pageSlug, $isActionCalled);
        } catch (Exception | Error $e) {
            $resultData['actionsError'] = true;
            $errorMsg                   = is_string($resultData['errorMessage']) ? $resultData['errorMessage'] : '';
            $resultData['errorMessage'] = $errorMsg
                . '<b>' . esc_html($e->getMessage()) . '</b><pre>' . esc_html($e->getTraceAsString()) . '</pre>';
        }

        $view->updateGlobalData($resultData);
        if ($resultData['actionsError']) {
            add_filter('admin_body_class', fn($classes): string => (is_string($classes) ? $classes : '') . ' foldsnap-actions-error');
        }
    }

    /**
     * Set controller action
     *
     * @return void
     */
    protected function setActionsAvailables(): void
    {
        $actionsAvailables = [];
        $actions           = $this->getActions();
        foreach ($actions as $action) {
            if (!$action instanceof PageAction) {
                continue;
            }

            if ($action->isPageOfCurrentAction($this->pageSlug, $this->getCurrentPath())) {
                $actionsAvailables[$action->getKey()] = $action;
            }
        }
        View::getInstance()->updateGlobalData(['actions' => $actionsAvailables]);
    }

    /**
     * Capability check
     *
     * @return void
     */
    protected function capabilityCheck(): void
    {
        if (!current_user_can($this->capatibility)) {
            self::notPermsDie();
        }
    }

    /**
     * Execute controller logic
     *
     * @return void
     */
    public function run(): void
    {
        if (
            !$this->isEnabled() ||
            Ctrl::getPage() !== $this->pageSlug
        ) {
            return;
        }

        $this->capabilityCheck();
        ob_start();
        $this->setTemplateData();
        $view = View::getInstance();
        /** @var array<string, mixed> $tplData */
        $tplData = apply_filters('foldsnap_page_template_data_' . $this->pageSlug, $view->getGlobalData());
        $view->updateGlobalData($tplData);
        $this->setActionsAvailables();
        $this->runActions();

        $invalidOutput = Sanitize::obCleanAll();
        ob_end_clean();
        if (strlen($invalidOutput)) {
            $view->setGlobalValue('invalidOutput', trim($invalidOutput));
        }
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
            $view->render('parts/messages');
            do_action(
                'foldsnap_render_page_content_' . $this->pageSlug,
                $this->getCurrentPath()
            );

            do_action(
                'foldsnap_after_render_page_' . $this->pageSlug,
                $this->getCurrentPath()
            );
        } catch (Exception | Error $e) {
            echo '<pre>' . esc_html($e->getMessage() . "\n" . $e->getTraceAsString()) . '</pre>';
        }
    }

    /**
     * Return available actions
     *
     * @return PageAction[]
     */
    public function getActions(): array
    {
        /** @var PageAction[] */
        return apply_filters('foldsnap_page_actions_' . $this->pageSlug, []);
    }

    /**
     * Get action by key
     *
     * @param string $key Action key
     *
     * @return PageAction|false return false if not found
     */
    public function getActionByKey(string $key): PageAction|false
    {
        foreach ($this->getActions() as $action) {
            if ($action->getKey() == $key) {
                return $action;
            }
        }
        return false;
    }

    /**
     * Return page slug
     *
     * @return string
     */
    public function getSlug(): string
    {
        return $this->pageSlug;
    }

    /**
     * Return current main page link
     *
     * @return string
     */
    public function getPageUrl(): string
    {
        return Ctrl::getMenuLink($this->pageSlug);
    }

    /**
     * Return menu page hook suffix or false if not set
     *
     * @return string|false
     */
    public function getMenuHookSuffix(): string|false
    {
        return $this->menuHookSuffix;
    }

    /**
     * Register admin page
     *
     * @return false|string
     */
    public function registerMenu(): false|string
    {
        if (!$this->isEnabled() || !current_user_can($this->capatibility)) {
            return false;
        }

        /** @var string $pageTitle */
        $pageTitle = apply_filters('foldsnap_page_title_' . $this->pageSlug, $this->pageTitle);
        add_action('admin_init', [$this, 'run']);

        $this->menuHookSuffix = add_submenu_page('', $pageTitle, '', $this->capatibility, $this->pageSlug, [$this, 'render']);
        // WordPress cannot resolve the title of a page registered without a parent.
        add_action('load-' . $this->menuHookSuffix, static function () use ($pageTitle): void {
            global $title;
            $title = $pageTitle; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress reads this title in admin-header.php.
        });
        add_action('admin_print_styles-' . $this->menuHookSuffix, [$this, 'pageStyles'], 20);
        add_action('admin_print_scripts-' . $this->menuHookSuffix, [$this, 'pageScripts'], 20);
        return $this->menuHookSuffix;
    }

    /**
     * Called on admin_print_styles-[page] hook
     *
     * @return void
     */
    public function pageStyles(): void
    {
    }

    /**
     * Called on admin_print_scripts-[page] hook
     *
     * @return void
     */
    public function pageScripts(): void
    {
    }

    /**
     * Return true if current page is this page
     *
     * @return bool
     */
    public function isCurrentPage(): bool
    {
        return Ctrl::getPage() === $this->pageSlug;
    }

    /**
     * Standalone pages have no registered child navigation.
     *
     * @return list<string>
     */
    public function getCurrentPath(): array
    {
        if (Ctrl::getPath() !== []) {
            self::notFoundDie();
        }
        return [];
    }

    /**
     * End the request with a page-not-found response.
     *
     * @return void
     */
    protected static function notFoundDie(): void
    {
        wp_die(esc_html__('Page not found.', 'foldsnap'), '', 404);
    }

    /**
     * Die script with not access message
     *
     * @return void
     */
    protected static function notPermsDie(): void
    {
        wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'foldsnap'), '', 403);
    }
}
