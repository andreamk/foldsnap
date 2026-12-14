<?php

/**
 * Verify physical replacements against real files in the test upload directory.
 *
 * @package FoldSnap\Tests\Feature\Services
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Feature\Services;

use FoldSnap\Services\AttachmentStorageService;
use FoldSnap\Services\FolderCounterService;
use FoldSnap\Services\MediaReplacementService;
use FoldSnap\Services\FolderRepository;
use FoldSnap\Services\MediaFolderAssignmentService;
use FoldSnap\Services\TaxonomyService;
use InvalidArgumentException;
use RuntimeException;
use WP_UnitTestCase;

class MediaReplacementServiceTests extends WP_UnitTestCase
{
    private int $id;

    /**
     * Create a local image and flush its initial counters.
     *
     * @return void
     */
    public function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $this->id = self::factory()->attachment->create_upload_object(FOLDSNAP_PATH . '/tests/assets/foldsnap-media.png');
        do_action('foldsnap_flush_attachment_counters');
    }

    /**
     * Delete the real files before rolling back the database.
     *
     * @return void
     */
    public function tearDown(): void
    {
        wp_delete_attachment($this->id, true);
        do_action('foldsnap_flush_attachment_counters');
        parent::tearDown();
    }

    /**
     * A larger image creates variants and changes bytes without adding an attachment.
     *
     * @return void
     */
    public function test_replace_image(): void
    {
        $counters = new FolderCounterService();
        $folders  = new FolderRepository($counters);
        $term     = $folders->create('Campaign')->getId();
        (new MediaFolderAssignmentService($folders, $counters))->assign($term, [$this->id]);
        update_post_meta($this->id, '_wp_attachment_image_alt', 'Alt');
        $post   = get_post($this->id);
        $url    = wp_get_attachment_url($this->id);
        $path   = get_attached_file($this->id);
        $count  = $counters->getGlobalCount();
        $source = FOLDSNAP_PATH . '/tests/assets/foldsnap-variants.png';
        $size   = $counters->getGlobalSize() - filesize($path) + filesize($source);

        (new MediaReplacementService())->replace($this->id, $source, 'new.png');
        do_action('foldsnap_flush_attachment_counters');

        $this->assertSame($url, wp_get_attachment_url($this->id));
        $this->assertFileEquals($source, $path);
        $this->assertSame($post->post_title, get_post($this->id)->post_title);
        $this->assertSame('Alt', get_post_meta($this->id, '_wp_attachment_image_alt', true));
        $this->assertSame([$term], wp_get_object_terms($this->id, TaxonomyService::TAXONOMY_NAME, ['fields' => 'ids']));
        $metadata = wp_get_attachment_metadata($this->id);
        $this->assertSame(400, $metadata['width']);
        $this->assertFileExists(dirname($path) . '/' . $metadata['sizes']['thumbnail']['file']);
        $this->assertSame($count, $counters->getGlobalCount());
        $this->assertSame($size, $counters->getGlobalSize());
        $this->assertSame(filesize($source), $folders->getById($term)->getTotalSize());
        $snapshot = (new AttachmentStorageService())->getSnapshot($this->id);
        $this->assertSame($snapshot['disk_size'], (int) get_post_meta($this->id, AttachmentStorageService::META_DISK_SIZE, true));
    }

    /**
     * Reject a misleading upload name without modifying the image.
     *
     * @return void
     */
    public function test_wrong_format(): void
    {
        $path = get_attached_file($this->id);
        $this->expectException(InvalidArgumentException::class);
        try {
            (new MediaReplacementService())->replace($this->id, FOLDSNAP_PATH . '/tests/assets/foldsnap-variants.png', 'new.jpg');
        } finally {
            $this->assertFileEquals(FOLDSNAP_PATH . '/tests/assets/foldsnap-media.png', $path);
        }
    }

    /**
     * A metadata filter may enrich the attachment without changing generated fields.
     *
     * @return void
     */
    public function test_extra_metadata(): void
    {
        $extend = function (array $metadata, int $id): array {
            if ($id === $this->id) {
                $metadata['foldsnap_test_extra'] = ['optimized' => true];
            }
            return $metadata;
        };
        add_filter('wp_update_attachment_metadata', $extend, 10, 2);
        try {
            $source = FOLDSNAP_PATH . '/tests/assets/foldsnap-variants.png';
            (new MediaReplacementService())->replace($this->id, $source, 'large.png');
            $metadata = wp_get_attachment_metadata($this->id, true);
            $this->assertTrue($metadata['foldsnap_test_extra']['optimized']);
            $this->assertSame(400, $metadata['width']);
            $this->assertFileEquals($source, get_attached_file($this->id));
        } finally {
            remove_filter('wp_update_attachment_metadata', $extend);
        }
    }

    /**
     * A changed nested field must still cause a rollback.
     *
     * @return void
     */
    public function test_changed_size_metadata(): void
    {
        $before = wp_get_attachment_metadata($this->id, true);
        $change = function (array $metadata, int $id): array {
            if ($id === $this->id && isset($metadata['sizes']['thumbnail'])) {
                $metadata['sizes']['thumbnail']['width'] = 999;
            }
            return $metadata;
        };
        add_filter('wp_update_attachment_metadata', $change, 10, 2);
        try {
            (new MediaReplacementService())->replace($this->id, FOLDSNAP_PATH . '/tests/assets/foldsnap-variants.png', 'large.png');
            $this->fail('Modified thumbnail data must fail verification.');
        } catch (RuntimeException $error) {
            $this->assertSame('Cannot save the replacement metadata.', $error->getMessage());
            $this->assertSame($before, wp_get_attachment_metadata($this->id, true));
            $this->assertFileEquals(FOLDSNAP_PATH . '/tests/assets/foldsnap-media.png', get_attached_file($this->id));
        } finally {
            remove_filter('wp_update_attachment_metadata', $change);
        }
    }

    /**
     * A rejected metadata write cannot leave the new bytes in place.
     *
     * @return void
     */
    public function test_rejected_write(): void
    {
        $before = wp_get_attachment_metadata($this->id, true);
        $reject = function (mixed $result, int $id, string $key): mixed {
            return $id === $this->id && '_wp_attachment_metadata' === $key ? false : $result;
        };
        add_filter('update_post_metadata', $reject, 99, 3);
        try {
            (new MediaReplacementService())->replace($this->id, FOLDSNAP_PATH . '/tests/assets/foldsnap-variants.png', 'large.png');
            $this->fail('A rejected write must fail verification.');
        } catch (RuntimeException $error) {
            $this->assertSame('Cannot save the replacement metadata.', $error->getMessage());
            $this->assertSame($before, wp_get_attachment_metadata($this->id, true));
            $this->assertFileEquals(FOLDSNAP_PATH . '/tests/assets/foldsnap-media.png', get_attached_file($this->id));
        } finally {
            remove_filter('update_post_metadata', $reject, 99);
        }
    }

    /**
     * A size removed by the theme still has a working local URL.
     *
     * @return void
     */
    public function test_retired_size(): void
    {
        $service = new MediaReplacementService();
        $source  = FOLDSNAP_PATH . '/tests/assets/foldsnap-variants.png';
        add_image_size('foldsnap-retired', 80, 60);
        try {
            $service->replace($this->id, $source, 'first.png');
        } finally {
            remove_image_size('foldsnap-retired');
        }
        $old  = wp_get_attachment_metadata($this->id)['sizes']['foldsnap-retired'];
        $path = dirname(get_attached_file($this->id)) . '/' . $old['file'];
        $this->assertFileExists($path);
        $service->replace($this->id, $source, 'second.png');
        $new = wp_get_attachment_metadata($this->id)['sizes']['foldsnap-retired'];
        $this->assertSame($old['file'], $new['file']);
        $this->assertSame([80, 60], array_slice(wp_getimagesize($path), 0, 2));
    }

    /**
     * A live lock protects the attachment. An abandoned lock expires.
     *
     * @return void
     */
    public function test_replacement_lock(): void
    {
        $service  = new MediaReplacementService();
        $key      = 'foldsnap_opt_replacing_' . $this->id;
        $start    = time();
        $source   = FOLDSNAP_PATH . '/tests/assets/foldsnap-variants.png';
        $metadata = wp_get_attachment_metadata($this->id);
        add_option($key, $start, '', false);
        try {
            $service->replace($this->id, $source, 'large.png');
            $this->fail('A second replacement must not acquire an active lock.');
        } catch (InvalidArgumentException $error) {
            $this->assertSame($start, (int) get_option($key));
            $this->assertSame($metadata, wp_get_attachment_metadata($this->id));
            $this->assertFileEquals(FOLDSNAP_PATH . '/tests/assets/foldsnap-media.png', get_attached_file($this->id));
        }
        update_option($key, $start - HOUR_IN_SECONDS - 5);
        $service->replace($this->id, $source, 'large.png');
        $this->assertFileEquals($source, get_attached_file($this->id));
        $this->assertFalse(get_option($key));
    }

    /**
     * Trashed files cannot be replaced through the shared service.
     *
     * @return void
     */
    public function test_trashed_attachment(): void
    {
        wp_update_post(['ID' => $this->id, 'post_status' => 'trash']);
        $this->assertSame('trash', get_post_field('post_status', $this->id, 'raw'));
        $this->expectException(InvalidArgumentException::class);
        try {
            (new MediaReplacementService())->replace($this->id, FOLDSNAP_PATH . '/tests/assets/foldsnap-variants.png', 'large.png');
        } finally {
            $this->assertFileEquals(FOLDSNAP_PATH . '/tests/assets/foldsnap-media.png', get_attached_file($this->id));
        }
    }

    /**
     * An error after a metadata write restores the original, thumbnails, edits and counters.
     *
     * @return void
     */
    public function test_failed_commit(): void
    {
        $service = new MediaReplacementService();
        $service->replace($this->id, FOLDSNAP_PATH . '/tests/assets/foldsnap-variants.png', 'large.png');
        $target = get_attached_file($this->id);
        $backup = wp_unique_filename(dirname($target), 'foldsnap-backup.png');
        $this->assertTrue(copy($target, dirname($target) . '/' . $backup));
        $edits = [
            'full-orig' => [
                'file'   => $backup,
                'width'  => 400,
                'height' => 300,
            ],
        ];
        update_post_meta($this->id, '_wp_attachment_backup_sizes', $edits);
        $storage  = new AttachmentStorageService();
        $before   = $storage->getSnapshot($this->id);
        $metadata = wp_get_attachment_metadata($this->id);
        $count    = (new FolderCounterService())->getGlobalSize();
        $hashes   = [];
        foreach ($before['files'] as $file) {
            $hashes[$file['path']] = md5_file($file['path']);
        }

        $observed  = false;
        $source    = FOLDSNAP_PATH . '/tests/assets/foldsnap-media.png';
        $interrupt = function (int $metaId, int $id, string $key) use (&$observed, $target, $source): void {
            if ($observed || $id !== $this->id || '_wp_attachment_metadata' !== $key) {
                return;
            }
            $observed = true;
            $this->assertSame(1, wp_get_attachment_metadata($id, true)['width']);
            $this->assertFileEquals($source, $target);
            $this->assertFalse(metadata_exists('post', $id, '_wp_attachment_backup_sizes'));
            throw new RuntimeException('Interrupted after the write.');
        };
        add_action('updated_post_meta', $interrupt, 10, 3);
        try {
            $service->replace($this->id, $source, 'small.png');
            $this->fail('The interrupted replacement cannot complete.');
        } catch (RuntimeException $error) {
            $this->assertTrue($observed);
            $this->assertSame('Interrupted after the write.', $error->getMessage());
            $this->assertSame($edits, get_post_meta($this->id, '_wp_attachment_backup_sizes', true));
            $this->assertSame($before, $storage->getSnapshot($this->id));
            $this->assertSame($metadata, wp_get_attachment_metadata($this->id));
            $this->assertSame($count, (new FolderCounterService())->getGlobalSize());
            foreach ($hashes as $path => $hash) {
                $this->assertSame($hash, md5_file($path));
            }
        } finally {
            remove_action('updated_post_meta', $interrupt);
        }
    }

    /**
     * Previously embedded thumbnail URLs serve new pixels even for a smaller upload.
     *
     * @return void
     */
    public function test_smaller_replacement(): void
    {
        $service = new MediaReplacementService();
        $service->replace($this->id, FOLDSNAP_PATH . '/tests/assets/foldsnap-variants.png', 'large.png');
        $before = wp_get_attachment_metadata($this->id);
        $source = FOLDSNAP_PATH . '/tests/assets/foldsnap-media.png';
        $service->replace($this->id, $source, 'small.png');
        $after = wp_get_attachment_metadata($this->id);
        $this->assertArrayHasKey('thumbnail', $before['sizes']);
        foreach ($before['sizes'] as $key => $size) {
            $this->assertSame($size['file'], $after['sizes'][$key]['file']);
            $this->assertFileEquals($source, dirname(get_attached_file($this->id)) . '/' . $size['file']);
        }
    }

    /**
     * Scaling a large upload preserves both the public URL and a full-resolution original.
     *
     * @return void
     */
    public function test_scaled_replacement(): void
    {
        $url       = wp_get_attachment_url($this->id);
        $source    = FOLDSNAP_PATH . '/tests/assets/foldsnap-variants.png';
        $threshold = static fn (): int => 200;
        add_filter('big_image_size_threshold', $threshold);
        try {
            (new MediaReplacementService())->replace($this->id, $source, 'new.png');
        } finally {
            remove_filter('big_image_size_threshold', $threshold);
        }
        $this->assertSame(200, wp_get_attachment_metadata($this->id)['width']);
        $this->assertSame($url, wp_get_attachment_url($this->id));
        $original = wp_get_original_image_path($this->id);
        $this->assertNotSame(get_attached_file($this->id), $original);
        $this->assertFileEquals($source, $original);
        (new MediaReplacementService())->replace($this->id, FOLDSNAP_PATH . '/tests/assets/foldsnap-media.png', 'small.png');
        $this->assertSame($original, wp_get_original_image_path($this->id));
        $this->assertFileEquals(FOLDSNAP_PATH . '/tests/assets/foldsnap-media.png', $original);
    }

    /**
     * A non-image upload keeps the attachment's URL and editorial fields.
     *
     * @return void
     */
    public function test_document(): void
    {
        $document = self::factory()->attachment->create_upload_object(FOLDSNAP_PATH . '/readme.txt');
        do_action('foldsnap_flush_attachment_counters');
        try {
            wp_update_post(['ID' => $document, 'post_content' => 'Description', 'post_excerpt' => 'Caption']);
            $url    = wp_get_attachment_url($document);
            $source = FOLDSNAP_PATH . '/LICENSE.txt';
            (new MediaReplacementService())->replace($document, $source, 'license.txt');
            $this->assertSame($url, wp_get_attachment_url($document));
            $this->assertFileEquals($source, get_attached_file($document));
            $this->assertSame('Caption', get_post($document)->post_excerpt);
            $this->assertSame('Description', get_post($document)->post_content);
            $this->assertSame(filesize($source), wp_get_attachment_metadata($document)['filesize']);
        } finally {
            wp_delete_attachment($document, true);
        }
    }
}
