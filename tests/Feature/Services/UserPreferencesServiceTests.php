<?php

/**
 * Tests for UserPreferencesService
 *
 * @package FoldSnap\Tests\Feature\Services
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Feature\Services;

use FoldSnap\Services\UserPreferencesService;
use InvalidArgumentException;
use WP_UnitTestCase;

class UserPreferencesServiceTests extends WP_UnitTestCase
{
    private UserPreferencesService $service;
    private int $userId;

    /**
     * Set up test environment
     *
     * @return void
     */
    public function setUp(): void
    {
        parent::setUp();

        $this->service = new UserPreferencesService();
        $this->userId  = self::factory()->user->create(['role' => 'administrator']);
    }

    /**
     * Test isKnownKey accepts schema keys and rejects unknown ones
     *
     * @return void
     */
    public function test_known_keys(): void
    {
        $this->assertTrue($this->service->isKnownKey('expandedFolders'));
        $this->assertTrue($this->service->isKnownKey('allMedia'));
        $this->assertTrue($this->service->isKnownKey('sidebarWidth'));
        $this->assertTrue($this->service->isKnownKey('selectedFolderId'));
        $this->assertFalse($this->service->isKnownKey('nonexistent'));
    }

    /**
     * Test getAll returns defaults for a user with no stored preferences
     *
     * @return void
     */
    public function test_default_preferences(): void
    {
        $all = $this->service->getAll($this->userId);

        $this->assertSame([0], $all['expandedFolders']);
        $this->assertSame(300, $all['sidebarWidth']);
        $this->assertFalse($all['allMedia']);
        $this->assertTrue($all['showMediaCount']);
        $this->assertTrue($all['showSize']);
        $this->assertTrue($all['includeSubfolders']);
        $this->assertFalse($all['useDiskSize']);
        $this->assertTrue($all['showFoldersInContent']);
        $this->assertSame(0, $all['selectedFolderId']);
    }

    /**
     * Test set then get roundtrip for an int_array preference
     *
     * @return void
     */
    public function test_folder_list_roundtrip(): void
    {
        $ok = $this->service->set($this->userId, 'expandedFolders', [3, 7, 12]);

        $this->assertTrue($ok);
        $this->assertSame([3, 7, 12], $this->service->get($this->userId, 'expandedFolders'));
    }

    /**
     * Test set then get roundtrip for a bool preference
     *
     * @return void
     */
    public function test_boolean_roundtrip(): void
    {
        $ok = $this->service->set($this->userId, 'allMedia', true);

        $this->assertTrue($ok);
        $this->assertTrue($this->service->get($this->userId, 'allMedia'));
    }

    /**
     * A user can hide folder cards independently of other users.
     *
     * @return void
     */
    public function test_folder_card_preference(): void
    {
        $otherUserId = self::factory()->user->create(['role' => 'administrator']);
        $this->assertTrue($this->service->set($this->userId, 'showFoldersInContent', false));
        $this->assertFalse((new UserPreferencesService())->get($this->userId, 'showFoldersInContent'));
        $this->assertTrue($this->service->get($otherUserId, 'showFoldersInContent'));
    }

    /**
     * Test getAll fills missing keys with their declared defaults
     *
     * @return void
     */
    public function test_partial_preferences(): void
    {
        $this->service->set($this->userId, 'allMedia', true);

        $all = $this->service->getAll($this->userId);

        $this->assertTrue($all['allMedia']);
        $this->assertSame([0], $all['expandedFolders']);
    }

    /**
     * Test that setting one preference does not erase others
     *
     * @return void
     */
    public function test_independent_updates(): void
    {
        $this->service->set($this->userId, 'expandedFolders', [1, 2]);
        $this->service->set($this->userId, 'allMedia', true);

        $all = $this->service->getAll($this->userId);

        $this->assertSame([1, 2], $all['expandedFolders']);
        $this->assertTrue($all['allMedia']);
    }

    /**
     * Test set throws InvalidArgumentException on a key not in the schema
     *
     * @return void
     */
    public function test_unknown_write_key(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->service->set($this->userId, 'totallyMadeUp', 1);
    }

    /**
     * Test get throws InvalidArgumentException on a key not in the schema
     *
     * @return void
     */
    public function test_unknown_read_key(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->service->get($this->userId, 'totallyMadeUp');
    }

    /**
     * Unrecognized boolean strings are stored as false
     *
     * @return void
     */
    public function test_unrecognized_boolean(): void
    {
        $ok = $this->service->set($this->userId, 'showMediaCount', 'banana');

        $this->assertTrue($ok);
        $this->assertFalse($this->service->get($this->userId, 'showMediaCount'));
    }

    /**
     * A null boolean preference is stored as false
     *
     * @return void
     */
    public function test_null_boolean(): void
    {
        $ok = $this->service->set($this->userId, 'showMediaCount', null);

        $this->assertTrue($ok);
        $this->assertFalse($this->service->get($this->userId, 'showMediaCount'));
    }

    /**
     * Test bool coercion accepts the string 'true'
     *
     * @return void
     */
    public function test_boolean_string(): void
    {
        $ok = $this->service->set($this->userId, 'allMedia', 'true');

        $this->assertTrue($ok);
        $this->assertTrue($this->service->get($this->userId, 'allMedia'));
    }

    /**
     * Test int_array silently filters non-numeric and negative entries (0 is valid: it is Root's ID)
     *
     * @return void
     */
    public function test_filtered_folder_ids(): void
    {
        $ok = $this->service->set($this->userId, 'expandedFolders', [1, 'abc', 0, -3, '5']);

        $this->assertTrue($ok);
        $this->assertSame([1, 0, 5], $this->service->get($this->userId, 'expandedFolders'));
    }

    /**
     * Test int_array deduplicates repeated values
     *
     * @return void
     */
    public function test_unique_folder_ids(): void
    {
        $ok = $this->service->set($this->userId, 'expandedFolders', [1, 2, 1, 3, 2]);

        $this->assertTrue($ok);
        $this->assertSame([1, 2, 3], $this->service->get($this->userId, 'expandedFolders'));
    }

    /**
     * Test int_array rejects a non-array root value
     *
     * @return void
     */
    public function test_invalid_folder_list(): void
    {
        $ok = $this->service->set($this->userId, 'expandedFolders', 'not an array');

        $this->assertFalse($ok);
    }

    /**
     * Test int_array can be cleared by storing an empty array
     *
     * @return void
     */
    public function test_empty_folder_list(): void
    {
        $this->service->set($this->userId, 'expandedFolders', [1, 2, 3]);
        $ok = $this->service->set($this->userId, 'expandedFolders', []);

        $this->assertTrue($ok);
        $this->assertSame([], $this->service->get($this->userId, 'expandedFolders'));
    }

    /**
     * Test int coercion accepts a numeric value within range
     *
     * @return void
     */
    public function test_valid_sidebar_width(): void
    {
        $ok = $this->service->set($this->userId, 'sidebarWidth', 320);

        $this->assertTrue($ok);
        $this->assertSame(320, $this->service->get($this->userId, 'sidebarWidth'));
    }

    /**
     * Test int coercion clamps a value below the declared min
     *
     * @return void
     */
    public function test_minimum_sidebar_width(): void
    {
        $ok = $this->service->set($this->userId, 'sidebarWidth', 100);

        $this->assertTrue($ok);
        $this->assertSame(200, $this->service->get($this->userId, 'sidebarWidth'));
    }

    /**
     * Test int coercion clamps a value above the declared max
     *
     * @return void
     */
    public function test_maximum_sidebar_width(): void
    {
        $ok = $this->service->set($this->userId, 'sidebarWidth', 9000);

        $this->assertTrue($ok);
        $this->assertSame(600, $this->service->get($this->userId, 'sidebarWidth'));
    }

    /**
     * Numeric strings are truncated to an integer
     *
     * @return void
     */
    public function test_decimal_sidebar_width(): void
    {
        $ok = $this->service->set($this->userId, 'sidebarWidth', '350.9');

        $this->assertTrue($ok);
        $this->assertSame(350, $this->service->get($this->userId, 'sidebarWidth'));
    }

    /**
     * A non-numeric width is sanitized and clamped to the minimum
     *
     * @return void
     */
    public function test_non_numeric_width(): void
    {
        $ok = $this->service->set($this->userId, 'sidebarWidth', 'wide');

        $this->assertTrue($ok);
        $this->assertSame(UserPreferencesService::SIDEBAR_WIDTH_MIN, $this->service->get($this->userId, 'sidebarWidth'));
    }

    /**
     * Test selectedFolderId roundtrip with Root (0)
     *
     * @return void
     */
    public function test_root_selection(): void
    {
        $ok = $this->service->set($this->userId, 'selectedFolderId', 0);

        $this->assertTrue($ok);
        $this->assertSame(0, $this->service->get($this->userId, 'selectedFolderId'));
    }

    /**
     * Test selectedFolderId rejects negative IDs (clamped to min)
     *
     * @return void
     */
    public function test_negative_selection(): void
    {
        $ok = $this->service->set($this->userId, 'selectedFolderId', -5);

        $this->assertTrue($ok);
        $this->assertSame(0, $this->service->get($this->userId, 'selectedFolderId'));
    }

    /**
     * Test that two users have independent preference storage
     *
     * @return void
     */
    public function test_user_isolation(): void
    {
        $otherUserId = self::factory()->user->create(['role' => 'administrator']);

        $this->service->set($this->userId, 'expandedFolders', [9, 9, 9]);
        $this->service->set($this->userId, 'showSize', false);
        $this->assertFalse($this->service->get($this->userId, 'showSize'));
        $this->assertTrue($this->service->get($otherUserId, 'showSize'));

        $this->assertSame([9], $this->service->get($this->userId, 'expandedFolders'));
        $this->assertSame([0], $this->service->get($otherUserId, 'expandedFolders'));
    }

    /**
     * Pins are personal and survive writes to other preferences.
     *
     * @return void
     */
    public function test_pinned_folders(): void
    {
        $other = self::factory()->user->create(['role' => 'editor']);
        $this->assertTrue($this->service->set($this->userId, 'pinnedFolders', [7, 0, 4, -1, 7]));
        $this->assertTrue($this->service->set($this->userId, 'allMedia', true));
        $this->assertSame([7, 4], $this->service->getAll($this->userId)['pinnedFolders']);
        $this->assertSame([], $this->service->get($other, 'pinnedFolders'));
    }
}
