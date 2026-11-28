<?php

/**
 * Sub menu item class
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Core\Controllers;

/**
 * Sub menu item class
 */
final class SubMenuItem
{
    private string $link = '';
    private bool $active = false;

    /**
     * Class constructor
     *
     * @param string      $slug         item slug
     * @param string      $label        menu label
     * @param string      $parent       full parent path, empty for a root item
     * @param bool|string $capatibility item capability, true if have parent permission
     * @param int         $position     position
     */
    public function __construct(
        private readonly string $slug,
        private readonly string $label = '',
        private readonly string $parent = '',
        private readonly bool|string $capatibility = true,
        private readonly int $position = 10
    ) {
    }

    /**
     * Return the item slug.
     *
     * @return string
     */
    public function getSlug(): string
    {
        return $this->slug;
    }

    /**
     * Return the menu label.
     *
     * @return string
     */
    public function getLabel(): string
    {
        return $this->label;
    }

    /**
     * Return the full parent path.
     *
     * @return string
     */
    public function getParent(): string
    {
        return $this->parent;
    }

    /**
     * Return the menu position.
     *
     * @return int
     */
    public function getPosition(): int
    {
        return $this->position;
    }

    /**
     * Set the navigation state for the current page.
     *
     * @param string $link   Menu URL.
     * @param bool   $active Whether this item is selected.
     *
     * @return void
     */
    public function setNavigation(string $link, bool $active): void
    {
        $this->link   = $link;
        $this->active = $active;
    }

    /**
     * Return the menu URL.
     *
     * @return string
     */
    public function getLink(): string
    {
        return $this->link;
    }

    /**
     * Return whether this item is selected.
     *
     * @return bool
     */
    public function isActive(): bool
    {
        return $this->active;
    }

    /**
     * Check if user can see this item
     *
     * @return bool
     */
    public function userCan(): bool
    {
        if (true === $this->capatibility) {
            return true;
        }

        return is_string($this->capatibility) && current_user_can($this->capatibility);
    }
}
