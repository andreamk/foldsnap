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
    /** @return void */
    public function test_import_catalog_does_not_require_installed_source_plugins(): void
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

    /** @return void */
    public function test_runtime_registration_waits_for_availability_and_runs_once(): void
    {
        $support = new class extends AbstractTpSupport {
            public bool $available    = false;
            public int $registrations = 0;

            /** @return bool */
            public function isAvailable(): bool
            {
                return $this->available;
            }

            /** @return void */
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
