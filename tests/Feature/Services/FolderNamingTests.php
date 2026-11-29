<?php

/**
 * Tests for folder naming through the repository
 *
 * Exercises cleanup and sibling uniqueness against the real taxonomy.
 *
 * @package FoldSnap\Tests\Feature\Services
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Feature\Services;

use FoldSnap\Services\TaxonomyService;
use FoldSnap\Services\FolderRepository;
use FoldSnap\Services\FolderCounterService;
use InvalidArgumentException;
use WP_UnitTestCase;

class FolderNamingTests extends WP_UnitTestCase
{
    private FolderRepository $repository;

    /**
     * Set up test environment
     *
     * @return void
     */
    public function setUp(): void
    {
        parent::setUp();
        TaxonomyService::register();
        $this->repository = new FolderRepository(new FolderCounterService());
    }

    /**
     * Test sanitize strips Excel-injection leading characters
     *
     * @return void
     */
    public function test_sanitize_strips_excel_injection_prefix(): void
    {
        $this->assertSame('SUM(1+1)', $this->repository->create('=SUM(1+1)')->getName());
        $this->assertSame('cmd', $this->repository->create('+cmd')->getName());
        $this->assertSame('user', $this->repository->create('@user')->getName());
    }

    /**
     * Test sanitize strips ASCII control characters embedded in the name
     *
     * @return void
     */
    public function test_control_characters(): void
    {
        $this->assertSame('hello', $this->repository->create("hel\x01lo")->getName());
    }

    /**
     * Test sanitize throws when input becomes empty after cleanup
     *
     * @return void
     */
    public function test_empty_sanitized_name(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->repository->create('   ')->getName();
    }

    /**
     * Test sanitize caps names longer than the max length
     *
     * @return void
     */
    public function test_long_names(): void
    {
        $long   = str_repeat('a', 250);
        $result = $this->repository->create($long)->getName();
        $this->assertSame(200, mb_strlen($result));
    }

    /**
     * Test ensureUnique returns the name unchanged when no siblings exist
     *
     * @return void
     */
    public function test_unique_name_without_siblings(): void
    {
        $this->assertSame(
            'Photos',
            $this->repository->create('Photos', 0)->getName()
        );
    }

    /**
     * Test ensureUnique returns the name when only numbered siblings exist
     *
     * "Photos (3)" alone is not a conflict for "Photos" — the original wins.
     *
     * @return void
     */
    public function test_numbered_siblings(): void
    {
        $this->createTerm('Photos (3)');
        $this->assertSame(
            'Photos',
            $this->repository->create('Photos', 0)->getName()
        );
    }

    /**
     * Test ensureUnique appends "(2)" when only an exact match exists
     *
     * @return void
     */
    public function test_exact_name_collision(): void
    {
        $this->createTerm('Photos');
        $this->assertSame(
            'Photos (2)',
            $this->repository->create('Photos', 0)->getName()
        );
    }

    /**
     * Test ensureUnique picks max suffix + 1 across exact and numbered matches
     *
     * Exact "Photos" + "Photos (3)" + "Photos (5)" → result "Photos (6)".
     *
     * @return void
     */
    public function test_suffix_sequence(): void
    {
        $this->createTerm('Photos');
        $this->createTerm('Photos (3)');
        $this->createTerm('Photos (5)');
        $this->assertSame(
            'Photos (6)',
            $this->repository->create('Photos', 0)->getName()
        );
    }

    /**
     * Test ensureUnique excludes the term being renamed (self) from the check
     *
     * @return void
     */
    public function test_self_exclusion(): void
    {
        $termId = $this->createTerm('Photos');
        $this->assertSame(
            'Photos',
            $this->repository->update($termId, 'Photos')->getName()
        );
    }

    /**
     * Test ensureUnique is scoped to the given parent
     *
     * Same name under a different parent does not count as a conflict.
     *
     * @return void
     */
    public function test_sibling_scope(): void
    {
        $parent = $this->createTerm('Parent');
        $this->createTerm('Photos', ['parent' => $parent]);
        $this->assertSame(
            'Photos',
            $this->repository->create('Photos', 0)->getName()
        );
    }

    /**
     * Test ensureUnique compares names case-insensitively
     *
     * @return void
     */
    public function test_case_insensitive_collision(): void
    {
        $this->createTerm('Photos');
        $this->assertSame(
            'photos (2)',
            $this->repository->create('photos', 0)->getName()
        );
    }

    /**
     * Insert a taxonomy term and return its ID
     *
     * @param string               $name Term name.
     * @param array<string, mixed> $args Optional wp_insert_term args.
     *
     * @return int Term ID.
     */
    private function createTerm(string $name, array $args = []): int
    {
        $result = wp_insert_term($name, TaxonomyService::TAXONOMY_NAME, $args);
        return (int) $result['term_id'];
    }
}
