<?php

/**
 * Action page class
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Core\Controllers;

use Closure;
use FoldSnap\Utils\SanitizeInput;
use Error;
use Exception;

/**
 * Action page class
 */
class PageAction
{
    /**
     * Class constructor
     *
     * @param string                         $key          action key
     * @param Closure(): array<string,mixed> $callback     Action callback.
     * @param string                         $page         WordPress page slug.
     * @param list<string>                   $path         Navigation prefix where the action is active.
     * @param bool|string                    $capatibility item capability, true don't check
     */
    public function __construct(
        protected string $key,
        protected Closure $callback,
        protected string $page,
        protected array $path = [],
        protected bool|string $capatibility = true
    ) {
        if (strlen($key) == 0) {
            throw new Exception('action key can\'t be empty');
        }

        if ('' === $page) {
            throw new Exception("page slug can't be empty");
        }
    }

    /**
     * Return the identifier used to select this page action.
     *
     * @return string
     */
    public function getKey(): string
    {
        return $this->key;
    }

    /**
     * Return action nonce key
     *
     * @return string
     */
    public function getNonceKey(): string
    {
        $result = 'foldsnap_nonce_';
        foreach ([$this->page, ...$this->path] as $slug) {
            $result .= $slug . '_';
        }

        return str_replace(['-', '.', '\\', '/'], '_', $result . $this->key);
    }

    /**
     * Creates a cryptographic token tied to a specific action, user, user session,
     * and window of time.
     *
     * @return string The token.
     */
    public function getNonce(): string
    {
        return wp_create_nonce($this->getNonceKey());
    }

    /**
     * Get base action URL, without action key and nonce
     *
     * @param bool $relative if true return relative path or absolute
     *
     * @return string
     */
    public function getBaseUrl(bool $relative = true): string
    {
        return Ctrl::getMenuLink($this->page, $this->path, [], $relative);
    }

    /**
     * Get action URL with action key and nonce
     *
     * @param array<string, mixed> $extraData extra value in query string key=val
     * @param bool                 $relative  if true return relative path or absolute
     *
     * @return string
     */
    public function getUrl(array $extraData = [], bool $relative = true): string
    {
        $data = [
            Ctrl::QUERY_ACTION => $this->key,
            '_wpnonce'         => $this->getNonce(),
        ];
        $data = array_merge($data, $extraData);
        return Ctrl::getMenuLink($this->page, $this->path, $data, $relative);
    }

    /**
     * Get input hidden element with nonce action field
     *
     * @param bool $echo if true echo nonce field else return string
     *
     * @return string
     */
    public function getActionNonceFileds(bool $echo = true): string
    {
        ob_start();
        wp_nonce_field($this->getNonceKey());
        echo '<input type="hidden" class="foldsnap-action-form-action" name="' . esc_attr(Ctrl::QUERY_ACTION)
            . '" value="' . esc_attr($this->key) . '" >';
        if ($echo) {
            ob_end_flush();
            return '';
        } else {
            return (string) ob_get_clean();
        }
    }

    /**
     * Check whether the page and path fall within this action's scope.
     *
     * @param string       $page WordPress page slug.
     * @param list<string> $path Resolved navigation path.
     *
     * @return bool
     */
    public function isPageOfCurrentAction(string $page, array $path): bool
    {
        return $this->page === $page && array_slice($path, 0, count($this->path)) === $this->path;
    }

    /**
     * Match an action key against its page and navigation path.
     *
     * @param string       $page   WordPress page slug.
     * @param list<string> $path   Resolved navigation path.
     * @param string       $action Action key.
     *
     * @return bool
     */
    public function isCurrentAction(string $page, array $path, string $action): bool
    {
        return $action === $this->key && $this->isPageOfCurrentAction($page, $path);
    }

    /**
     * Verify action nonce
     *
     * @see wp_verify_nonce WordPress function
     *
     * @return int|false 1 if the nonce is valid and generated between 0-12 hours ago,
     *                   2 if the nonce is valid and generated between 12-24 hours ago.
     *                   False if the nonce is invalid.
     */
    protected function verifyNonce(): int|false
    {
        $nonce = SanitizeInput::nonce(SanitizeInput::INPUT_REQUEST, '_wpnonce');
        return wp_verify_nonce($nonce, $this->getNonceKey());
    }

    /**
     * Exect callback action
     *
     * @param array<string,mixed> $resultData generic array where put additional action data
     *
     * @return bool
     */
    public function exec(array &$resultData = []): bool
    {
        $result = true;
        try {
            if (!$this->verifyNonce() || !$this->userCan()) {
                throw new Exception('Security issue on action ' . $this->key);
            }
            $funcResultData = ($this->callback)();
            $resultData     = array_merge($resultData, $funcResultData);
        } catch (Exception | Error $e) {
            $resultData['actionsError'] = true;
            $errorMsg                   = is_string($resultData['errorMessage'] ?? null) ? $resultData['errorMessage'] : '';
            $resultData['errorMessage'] = $errorMsg . '<b>' . esc_html($e->getMessage()) . '</b><pre>' . esc_html($e->getTraceAsString()) . '</pre>';
            $result                     = false;
        }
        return $result;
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
