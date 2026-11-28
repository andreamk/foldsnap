<?php

/**
 * Tests for the shared controller registration lifecycle.
 *
 * @package FoldSnap\Tests\Unit\Core\Controllers
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Unit\Core\Controllers;

use FoldSnap\Controllers\EntryPoints\FolderDownloadController;
use FoldSnap\Controllers\EntryPoints\AttachmentEditController;
use FoldSnap\Controllers\Pages\MainPageController;
use FoldSnap\Controllers\EntryPoints\MediaLibraryController;
use FoldSnap\Controllers\REST\RestFolderMutationsController;
use FoldSnap\Controllers\REST\RestFoldersController;
use FoldSnap\Controllers\REST\RestUserPreferencesController;
use FoldSnap\Tests\TestsUtils\RegistrationTestController;
use Error;
use LogicException;
use WP_UnitTestCase;

class AbstractControllerTests extends WP_UnitTestCase
{
    /** @return void */
    public function tearDown(): void
    {
        remove_all_filters('foldsnap_test_controller_value');
        parent::tearDown();
    }

    /**
     * Each concrete class must keep its own correctly typed singleton.
     *
     * @return void
     */
    public function test_each_controller_class_has_its_own_singleton(): void
    {
        $controllerClasses = [
            MainPageController::class,
            MediaLibraryController::class,
            AttachmentEditController::class,
            RestFoldersController::class,
            RestFolderMutationsController::class,
            RestUserPreferencesController::class,
            FolderDownloadController::class,
        ];
        $objectIds         = [];

        foreach ($controllerClasses as $controllerClass) {
            $controller = $controllerClass::getInstance();
            $this->assertInstanceOf($controllerClass, $controller);
            $this->assertSame($controller, $controllerClass::getInstance());
            $objectIds[] = spl_object_id($controller);
        }

        $this->assertCount(count($controllerClasses), array_unique($objectIds));
    }

    /**
     * Repeated registration must not duplicate a controller's effects.
     *
     * @return void
     */
    public function test_repeated_registration_applies_the_controller_filter_once(): void
    {
        $controller = RegistrationTestController::getInstance();

        $this->assertSame(0, apply_filters('foldsnap_test_controller_value', 0));

        $controller->register();
        RegistrationTestController::getInstance()->register();

        $this->assertSame(1, apply_filters('foldsnap_test_controller_value', 0));
    }

    /** @return void */
    public function test_controller_cannot_be_constructed_directly(): void
    {
        $this->expectException(Error::class);

        new RestUserPreferencesController();
    }

    /** @return void */
    public function test_page_controller_cannot_be_cloned(): void
    {
        $this->expectException(Error::class);

        clone MainPageController::getInstance();
    }

    /** @return void */
    public function test_entry_point_controller_cannot_be_serialized(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Serialization is not allowed for this class.');

        serialize(FolderDownloadController::getInstance());
    }

    /** @return void */
    public function test_rest_controller_cannot_be_restored_from_serialized_data(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Unserialization is not allowed for this class.');

        $class = RestUserPreferencesController::class;
        unserialize(sprintf('O:%d:"%s":0:{}', strlen($class), $class));
    }
}
