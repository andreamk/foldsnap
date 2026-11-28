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
    /** @return void */
    public function setUp(): void
    {
        parent::setUp();
        delete_option(RootCountersModel::OPTION_NAME);
        ReflectionTestHelper::resetSingleton(RootCountersModel::class);
    }

    /** @return void */
    public function tearDown(): void
    {
        ReflectionTestHelper::resetSingleton(RootCountersModel::class);
        delete_option(RootCountersModel::OPTION_NAME);
        parent::tearDown();
    }

    /** @return void */
    public function test_constructor_self_initializes_defaults(): void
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

    /** @return void */
    public function test_get_instance_returns_the_same_object(): void
    {
        $this->assertSame(RootCountersModel::getInstance(), RootCountersModel::getInstance());
    }

    /** @return void */
    public function test_set_totals_saves_and_reloads_complete_state(): void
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

    /** @return void */
    public function test_adjust_updates_all_fields_and_clamps_at_zero(): void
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
