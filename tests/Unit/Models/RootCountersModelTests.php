<?php

/**
 * Tests for RootCountersModel.
 *
 * @package FoldSnap\Tests\Unit\Models
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Unit\Models;

use FoldSnap\Models\RootCountersModel;
use FoldSnap\Tests\TestsUtils\ReflectionTestHelper;
use WP_UnitTestCase;

class RootCountersModelTests extends WP_UnitTestCase
{
    /**
     * Start each case with empty stored counters and a fresh singleton.
     *
     * @return void
     */
    public function setUp(): void
    {
        parent::setUp();
        delete_option(RootCountersModel::OPTION_NAME);
        ReflectionTestHelper::resetSingleton(RootCountersModel::class);
    }

    /**
     * Remove the stored counters and release the test singleton.
     *
     * @return void
     */
    public function tearDown(): void
    {
        ReflectionTestHelper::resetSingleton(RootCountersModel::class);
        delete_option(RootCountersModel::OPTION_NAME);
        parent::tearDown();
    }

    /**
     * Creating the root counter model initializes missing totals.
     *
     * @return void
     */
    public function test_default_counters(): void
    {
        $model = RootCountersModel::getInstance();

        $this->assertSame(
            [
                'media_count'     => 0,
                'original_size'   => 0,
                'disk_file_count' => 0,
                'disk_size'       => 0,
            ],
            $model->toArray()
        );
    }

    /**
     * Repeated access returns the same root counter model.
     *
     * @return void
     */
    public function test_singleton_identity(): void
    {
        $this->assertSame(RootCountersModel::getInstance(), RootCountersModel::getInstance());
    }

    /**
     * Saved totals survive reloading the root counter model.
     *
     * @return void
     */
    public function test_totals_persistence(): void
    {
        RootCountersModel::getInstance()->setTotals(4, 100, 12, 300);
        ReflectionTestHelper::resetSingleton(RootCountersModel::class);

        $this->assertSame(
            [
                'media_count'     => 4,
                'original_size'   => 100,
                'disk_file_count' => 12,
                'disk_size'       => 300,
            ],
            RootCountersModel::getInstance()->toArray()
        );
    }

    /**
     * Counter adjustments update all metrics and clamp negative totals to zero.
     *
     * @return void
     */
    public function test_counter_adjustment(): void
    {
        $model = RootCountersModel::getInstance();
        $model->setTotals(2, 20, 3, 40);
        $model->adjust(-5, 10, -1, -100);

        $this->assertSame(
            [
                'media_count'     => 0,
                'original_size'   => 30,
                'disk_file_count' => 2,
                'disk_size'       => 0,
            ],
            $model->toArray()
        );
    }
}
