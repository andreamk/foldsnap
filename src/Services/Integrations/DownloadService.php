<?php

/**
 * CLI file copies and expiring, user-bound integration downloads.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Services\Integrations;

use InvalidArgumentException;
use RuntimeException;
use WP_Error;
use WP_Filesystem_Direct;
use wpdb;

/** @phpstan-type Download array{path:string,filename:string,mime_type:string,size:int,user_id:int,expires_at:int,temporary:bool,media_id:int} */
final class DownloadService
{
    public const CLEANUP_ACTION = 'foldsnap_expire_download';
    private const PREFIX        = 'foldsnap_opt_download_';
    private const LIFETIME      = 900;

    /**
     * Deliver a server-owned file without exposing server paths to remote callers.
     *
     * @param string      $path      Source file.
     * @param string      $filename  Suggested filename.
     * @param string      $mime      Content type.
     * @param bool        $temporary Whether the source must be removed.
     * @param string|null $output    CLI destination, null for a remote download.
     * @param int         $mediaId   Attachment to reauthorize at download time.
     *
     * @return array<string,mixed>
     */
    public function deliver(string $path, string $filename, string $mime, bool $temporary, ?string $output = null, int $mediaId = 0): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new InvalidArgumentException(esc_html__('The requested file is not readable locally.', 'foldsnap'));
        }
        $size = filesize($path);
        if (false === $size) {
            throw new RuntimeException('Unable to read file size.');
        }
        $result = [
            'filename'  => sanitize_file_name($filename),
            'mime_type' => $mime,
            'size'      => $size,
        ];
        if (null !== $output) {
            try {
                if (file_exists($output) || is_link($output) || !is_dir(dirname($output))) {
                    throw new InvalidArgumentException(esc_html__('Choose a new output file in an existing directory.', 'foldsnap'));
                }
                if (!self::filesystem()->copy($path, $output, false)) {
                    throw new RuntimeException('Unable to copy the download.');
                }
                return $result + ['output' => $output];
            } finally {
                if ($temporary) {
                    wp_delete_file($path);
                }
            }
        }
        $token   = bin2hex(random_bytes(32));
        $key     = hash('sha256', $token);
        $expires = time() + self::LIFETIME;
        $record  = $result + [
            'path'       => $path,
            'user_id'    => get_current_user_id(),
            'expires_at' => $expires,
            'temporary'  => $temporary,
            'media_id'   => $mediaId,
        ];
        if (!add_option(self::PREFIX . $key, $record, '', false) || !wp_schedule_single_event($expires, self::CLEANUP_ACTION, [$key])) {
            delete_option(self::PREFIX . $key);
            if ($temporary) {
                wp_delete_file($path);
            }
            throw new RuntimeException('Unable to prepare the download.');
        }
        return $result + [
            'download_url' => rest_url('foldsnap/v1/downloads/' . $token),
            'expires_at'   => $expires,
        ];
    }

    /**
     * Resolve a token only for its authenticated owner.
     *
     * @param string $token Download token.
     *
     * @return Download|WP_Error
     */
    public function get(string $token): array|WP_Error
    {
        $key    = hash('sha256', $token);
        $record = $this->read($key);
        if (null === $record || $record['expires_at'] <= time() || !is_file($record['path'])) {
            if (null !== $record) {
                $this->cleanup($key);
            }
            return new WP_Error('foldsnap_download_expired', __('The download is unavailable or expired.', 'foldsnap'), ['status' => 404]);
        }
        if (
            !current_user_can('upload_files') || get_current_user_id() !== $record['user_id'] ||
            ($record['media_id'] > 0 && !current_user_can('read_post', $record['media_id']))
        ) {
            return new WP_Error(
                'foldsnap_download_forbidden',
                __('This download belongs to another user or is no longer permitted.', 'foldsnap'),
                ['status' => 403]
            );
        }
        return $record;
    }

    /**
     * Remove the token and temporary archive, including downloads never fetched.
     *
     * @param string $key Hashed token.
     *
     * @return void
     */
    public function cleanup(string $key): void
    {
        $record = $this->read($key);
        if (null !== $record && $record['temporary'] && is_file($record['path'])) {
            wp_delete_file($record['path']);
        }
        delete_option(self::PREFIX . $key);
        wp_clear_scheduled_hook(self::CLEANUP_ACTION, [$key]);
    }

    /** @return void Remove this site's pending downloads on deactivation or uninstall. */
    public function cleanupAll(): void
    {
        /** @var wpdb $wpdb */
        global $wpdb;
        // The Options API cannot enumerate our download records by prefix; each record is removed immediately.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $names = $wpdb->get_col($wpdb->prepare(
            'SELECT option_name FROM %i WHERE option_name LIKE %s',
            $wpdb->options,
            $wpdb->esc_like(self::PREFIX) . '%'
        ));
        foreach ($names as $name) {
            if (is_string($name)) {
                $this->cleanup(substr($name, strlen(self::PREFIX)));
            }
        }
    }

    /** @return WP_Filesystem_Direct Local filesystem operations, without credential prompts. */
    public static function filesystem(): WP_Filesystem_Direct
    {
        require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
        return new WP_Filesystem_Direct(null);
    }

    /**
     * @param string $key Hashed token.
     *
     * @return Download|null
     */
    private function read(string $key): ?array
    {
        if (1 !== preg_match('/\A[a-f0-9]{64}\z/', $key)) {
            return null;
        }
        $value = get_option(self::PREFIX . $key);
        if (!is_array($value)) {
            return null;
        }
        foreach (['path', 'filename', 'mime_type'] as $field) {
            if (!isset($value[$field]) || !is_string($value[$field])) {
                return null;
            }
        }
        foreach (['size', 'user_id', 'expires_at', 'media_id'] as $field) {
            if (!isset($value[$field]) || !is_int($value[$field])) {
                return null;
            }
        }
        if (!isset($value['temporary']) || !is_bool($value['temporary'])) {
            return null;
        }
        /** @var Download $value Validated persisted record. */
        return $value;
    }
}
