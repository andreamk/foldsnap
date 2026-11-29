<?php

/**
 * Runtime capabilities must remain independent from source import availability.
 *
 * @package FoldSnap\Tests\Unit\Core\TpSupport
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Unit\Core\TpSupport;

use FoldSnap\Core\TpSupport\AbstractTpImportAdapter;
use FoldSnap\Core\TpSupport\AbstractTpSupport;
use FoldSnap\Core\TpSupport\TpSupportRegistry;
use WP_UnitTestCase;

class TpSupportRegistryTests extends WP_UnitTestCase
{
    /**
     * The import catalog lists known sources even when their plugins are absent.
     *
     * @return void
     */
    public function test_import_source_discovery(): void
    {
        $adapters = TpSupportRegistry::getImportAdapters();
        $this->assertSame(
            [
                'filebird',
                'folders',
                'real-media-library',
            ],
            array_map(static fn(AbstractTpImportAdapter $adapter): string => $adapter->getKey(), $adapters)
        );
        $this->assertSame(20, has_action('plugins_loaded', [TpSupportRegistry::getInstance(), 'register']));
    }

    /**
     * An integration registers its hooks once its required product becomes available.
     *
     * @return void
     */
    public function test_runtime_registration(): void
    {
        $support = new class extends AbstractTpSupport {
            public bool $available    = false;
            public int $registrations = 0;

            /**
             * Report the availability configured by the fixture.
             *
             * @return bool
             */
            public function isAvailable(): bool
            {
                return $this->available;
            }

            /**
             * Count registrations so the test can detect duplicate hooks.
             *
             * @return void
             */
            protected function registerHooks(): void
            {
                ++$this->registrations;
            }
        };
        $support->register();
        $this->assertSame(0, $support->registrations);
        $support->available = true;
        $support->register();
        $support->register();
        $this->assertSame(1, $support->registrations);
    }
}
