<?php

/**
 * Minimal source schemas taken from FileBird 6.5.9, Folders 3.3.1 and RML 4.23.12.
 *
 * No third-party plugin code is loaded. Tables exist only in the PHPUnit database.
 *
 * @package FoldSnap\Tests
 */

declare(strict_types=1);

namespace FoldSnap\Tests\TestsUtils;

use RuntimeException;

final class TpImportFixtures
{
    /** @var list<string> */
    private static array $tables = [];

    /**
     * Create fixtures before the per-test transactions begin.
     *
     * @return void
     */
    public static function install(): void
    {
        global $wpdb;
        $schemas = [
            'fbv'                          => 'id int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, name varchar(250) NOT NULL,
                parent int NOT NULL DEFAULT 0, type int DEFAULT 0, ord int DEFAULT 0, created_by int DEFAULT 0',
            'fbv_attachment_folder'        => 'folder_id int unsigned NOT NULL, attachment_id bigint unsigned NOT NULL,
                PRIMARY KEY (folder_id, attachment_id)',
            'realmedialibrary'             => 'id mediumint NOT NULL AUTO_INCREMENT PRIMARY KEY, parent mediumint NOT NULL DEFAULT -1,
                name tinytext NOT NULL, ord mediumint DEFAULT 0, type varchar(10) DEFAULT 0',
            'realmedialibrary_posts'       => 'attachment bigint NOT NULL, fid mediumint NOT NULL DEFAULT -1,
                isShortcut bigint NOT NULL DEFAULT 0, PRIMARY KEY (attachment, isShortcut)',
            'foldsnap_test_incomplete_fbv' => 'id int PRIMARY KEY, name varchar(250)',
        ];
        foreach ($schemas as $suffix => $schema) {
            $table = $wpdb->prefix . $suffix;
            if (null !== $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)))) {
                throw new RuntimeException('Refusing to replace an existing source fixture table: ' . $table);
            }
            $wpdb->query($wpdb->prepare('CREATE TABLE %i (' . $schema . ') ENGINE=InnoDB', $table));
            self::$tables[] = $table;
        }
    }

    /**
     * Remove only tables created by this fixture owner.
     *
     * @return void
     */
    public static function uninstall(): void
    {
        global $wpdb;
        foreach (self::$tables as $table) {
            $wpdb->query($wpdb->prepare('DROP TABLE %i', $table));
        }
        self::$tables = [];
    }

    /**
     * Create a folder in the selected source plugin's test data.
     *
     * @param string $source   Adapter key.
     * @param string $name     Folder name.
     * @param int    $parent   Parent in the normalized source model.
     * @param int    $position Source sibling order.
     * @param int    $owner    FileBird folder owner.
     *
     * @return int Source identity.
     */
    public static function folder(string $source, string $name, int $parent = 0, int $position = 0, int $owner = 0): int
    {
        global $wpdb;
        if ('folders' === $source) {
            register_taxonomy('media_folder', 'attachment', ['hierarchical' => true]);
            $term = wp_insert_term($name, 'media_folder', ['parent' => $parent]);
            if (is_wp_error($term)) {
                throw new RuntimeException($term->get_error_message());
            }
            update_term_meta($term['term_id'], 'wcp_custom_order', $position);
            unregister_taxonomy('media_folder');
            return $term['term_id'];
        }
        $row = [
            'name'   => $name,
            'parent' => $parent,
            'ord'    => $position,
        ];
        if ('filebird' === $source) {
            $row['created_by'] = $owner;
            $suffix            = 'fbv';
        } else {
            $row['parent'] = 0 === $parent ? -1 : $parent;
            $suffix        = 'realmedialibrary';
        }
        $wpdb->insert($wpdb->prefix . $suffix, $row);
        return $wpdb->insert_id;
    }

    /**
     * Link a test attachment to a folder in the selected source.
     *
     * @param string $source Adapter key.
     * @param int    $folder Source folder identity.
     * @param int    $media  WordPress object ID.
     *
     * @return void
     */
    public static function assign(string $source, int $folder, int $media): void
    {
        global $wpdb;
        if ('folders' === $source) {
            register_taxonomy('media_folder', 'attachment', ['hierarchical' => true]);
            wp_set_object_terms($media, $folder, 'media_folder', true);
            unregister_taxonomy('media_folder');
        } elseif ('filebird' === $source) {
            $wpdb->insert($wpdb->prefix . 'fbv_attachment_folder', ['folder_id' => $folder, 'attachment_id' => $media]);
        } else {
            $wpdb->insert($wpdb->prefix . 'realmedialibrary_posts', ['fid' => $folder, 'attachment' => $media]);
        }
    }
}
