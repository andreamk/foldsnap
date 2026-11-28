<?php

/**
 * Tests for singleton identity across controllers, models, and views.
 *
 * @package FoldSnap\Tests\Unit\Utils\Classes
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Unit\Utils\Classes;

use FoldSnap\Controllers\Pages\MainPageController;
use FoldSnap\Core\Controllers\Ctrl;
use FoldSnap\Core\Views\View;
use FoldSnap\Models\RootCountersModel;
use FoldSnap\Tests\TestsUtils\SerializableTestSingleton;
use FoldSnap\Utils\Classes\AbstractSingleton;
use Error;
use LogicException;
use WP_UnitTestCase;

class AbstractSingletonTests extends WP_UnitTestCase
{
    /** @return void */
    public function test_serialization_is_available_without_the_optional_guard(): void
    {
        $instance        = SerializableTestSingleton::getInstance();
        $instance->value = 'saved state';

        $restored = unserialize(serialize($instance));

        $this->assertInstanceOf(SerializableTestSingleton::class, $restored);
        $this->assertSame('saved state', $restored->value);
        $this->assertNotSame($instance, $restored);
        $this->assertSame($instance, SerializableTestSingleton::getInstance());
        $instance->value = 'initial';
    }

    /** @return void */
    public function test_controllers_models_and_views_keep_separate_stable_instances(): void
    {
        $classes   = [
            MainPageController::class,
            Ctrl::class,
            RootCountersModel::class,
            View::class,
        ];
        $instances = [];
        foreach ($classes as $class) {
            $instances[$class] = $class::getInstance();
            $this->assertInstanceOf($class, $instances[$class]);
        }

        foreach ($classes as $class) {
            $this->assertSame($instances[$class], $class::getInstance());
        }
        $this->assertCount(count($classes), array_unique(array_map('spl_object_id', $instances)));
    }

    /**
     * @dataProvider nonControllerSingletons
     *
     * @param class-string<AbstractSingleton> $class Singleton class.
     *
     * @return void
     */
    public function test_non_controller_singletons_reject_direct_construction(string $class): void
    {
        $this->expectException(Error::class);
        new $class();
    }

    /**
     * @dataProvider nonControllerSingletons
     *
     * @param class-string<AbstractSingleton> $class Singleton class.
     *
     * @return void
     */
    public function test_non_controller_singletons_reject_cloning(string $class): void
    {
        $this->expectException(Error::class);
        clone $class::getInstance();
    }

    /**
     * @dataProvider nonControllerSingletons
     *
     * @param class-string<AbstractSingleton> $class Singleton class.
     *
     * @return void
     */
    public function test_non_controller_singletons_reject_serialization(string $class): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Serialization is not allowed for this class.');
        serialize($class::getInstance());
    }

    /**
     * @dataProvider nonControllerSingletons
     *
     * @param class-string<AbstractSingleton> $class Singleton class.
     *
     * @return void
     */
    public function test_non_controller_singletons_reject_unserialization(string $class): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Unserialization is not allowed for this class.');
        unserialize(sprintf('O:%d:"%s":0:{}', strlen($class), $class));
    }

    /** @return array<string,array{class-string<AbstractSingleton>}> */
    public static function nonControllerSingletons(): array
    {
        return [
            'counters' => [RootCountersModel::class],
            'views'    => [View::class],
        ];
    }
}
