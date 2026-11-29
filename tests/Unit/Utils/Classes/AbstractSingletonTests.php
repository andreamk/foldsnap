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
    /**
     * A singleton without the optional guard supports serialization.
     *
     * @return void
     */
    public function test_optional_serialization_guard(): void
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

    /**
     * Each controller, model and view retains its own singleton instance.
     *
     * @return void
     */
    public function test_singleton_instances(): void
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
     * Guarded singletons reject direct construction.
     *
     * @dataProvider nonControllerSingletons
     *
     * @param class-string<AbstractSingleton> $class Singleton class.
     *
     * @return void
     */
    public function test_direct_construction(string $class): void
    {
        $this->expectException(Error::class);
        new $class();
    }

    /**
     * Guarded singletons reject cloning.
     *
     * @dataProvider nonControllerSingletons
     *
     * @param class-string<AbstractSingleton> $class Singleton class.
     *
     * @return void
     */
    public function test_cloning(string $class): void
    {
        $this->expectException(Error::class);
        clone $class::getInstance();
    }

    /**
     * Guarded singletons reject serialization.
     *
     * @dataProvider nonControllerSingletons
     *
     * @param class-string<AbstractSingleton> $class Singleton class.
     *
     * @return void
     */
    public function test_serialization(string $class): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Serialization is not allowed for this class.');
        serialize($class::getInstance());
    }

    /**
     * Guarded singletons reject unserialization.
     *
     * @dataProvider nonControllerSingletons
     *
     * @param class-string<AbstractSingleton> $class Singleton class.
     *
     * @return void
     */
    public function test_unserialization(string $class): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Unserialization is not allowed for this class.');
        unserialize(sprintf('O:%d:"%s":0:{}', strlen($class), $class));
    }

    /**
     * List the guarded singleton classes used by the construction tests.
     *
     * @return array<string,array{class-string<AbstractSingleton>}>
     */
    public static function nonControllerSingletons(): array
    {
        return [
            'counters' => [RootCountersModel::class],
            'views'    => [View::class],
        ];
    }
}
