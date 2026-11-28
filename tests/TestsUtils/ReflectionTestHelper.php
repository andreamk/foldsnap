<?php

/**
 * Reflection helpers for test isolation without production-only APIs.
 *
 * @package FoldSnap\Tests\TestsUtils
 */

declare(strict_types=1);

namespace FoldSnap\Tests\TestsUtils;

use FoldSnap\Core\Controllers\AbstractController;
use FoldSnap\Utils\Classes\AbstractSingleton;
use ReflectionClass;
use ReflectionMethod;

final class ReflectionTestHelper
{
    /**
     * Reset registration when a test starts a new simulated request.
     *
     * @param class-string<AbstractController> $className Controller class.
     *
     * @return void
     */
    public static function resetControllerRegistration(string $className): void
    {
        $property = (new ReflectionClass(AbstractController::class))->getProperty('registered');
        $property->setValue($className::getInstance(), false);
    }

    /**
     * Read a non-public object property.
     *
     * @param object $object       Target object.
     * @param string $propertyName Property name.
     *
     * @return mixed Property value.
     */
    public static function getProperty(object $object, string $propertyName): mixed
    {
        $reflection = new ReflectionClass($object);
        $property   = $reflection->getProperty($propertyName);
        return $property->getValue($object);
    }

    /**
     * Set a non-public object property.
     *
     * @param object $object       Target object.
     * @param string $propertyName Property name.
     * @param mixed  $value        Property value.
     *
     * @return void
     */
    public static function setProperty(object $object, string $propertyName, mixed $value): void
    {
        $reflection = new ReflectionClass($object);
        $property   = $reflection->getProperty($propertyName);
        $property->setValue($object, $value);
    }

    /**
     * Set a non-public static property.
     *
     * @param class-string $className    Target class.
     * @param string       $propertyName Property name.
     * @param mixed        $value        Property value.
     *
     * @return void
     */
    public static function setStaticProperty(string $className, string $propertyName, mixed $value): void
    {
        $reflection = new ReflectionClass($className);
        $property   = $reflection->getProperty($propertyName);
        $property->setValue(null, $value);
    }

    /**
     * Clear only the selected singleton from the shared instance registry.
     *
     * @param class-string<AbstractSingleton> $className Singleton class name.
     *
     * @return void
     */
    public static function resetSingleton(string $className): void
    {
        $property  = (new ReflectionClass(AbstractSingleton::class))->getProperty('instances');
        $instances = $property->getValue();
        unset($instances[$className]);
        $property->setValue(null, $instances);
    }

    /**
     * Invoke a non-public method that accepts no arguments.
     *
     * @param object $object     Target object.
     * @param string $methodName Method name.
     *
     * @return void
     */
    public static function invokeMethod(object $object, string $methodName): void
    {
        $method = new ReflectionMethod($object, $methodName);
        $method->invoke($object);
    }
}
