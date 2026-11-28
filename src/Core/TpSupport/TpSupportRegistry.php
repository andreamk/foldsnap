<?php

/**
 * Explicit third-party catalog with independent runtime and import capabilities.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Core\TpSupport;

use FoldSnap\TpSupport\BeaverBuilder\BeaverBuilderSupport;
use FoldSnap\TpSupport\Brizy\BrizySupport;
use FoldSnap\TpSupport\Elementor\ElementorSupport;
use FoldSnap\TpSupport\FileBird\FileBirdImportAdapter;
use FoldSnap\TpSupport\Folders\FoldersImportAdapter;
use FoldSnap\TpSupport\MailPoet\MailPoetSupport;
use FoldSnap\TpSupport\RealMediaLibrary\RealMediaLibraryImportAdapter;
use FoldSnap\TpSupport\SeedProd\SeedProdSupport;
use FoldSnap\TpSupport\ZionBuilder\ZionBuilderSupport;
use FoldSnap\Utils\Classes\AbstractSingleton;

final class TpSupportRegistry extends AbstractSingleton
{
    /** @var list<AbstractTpSupport> */
    private readonly array $supports;

    /**
     * Initialize runtime capabilities without inspecting import storage.
     */
    protected function __construct()
    {
        $this->supports = [
            new ElementorSupport(),
            new BeaverBuilderSupport(),
            new SeedProdSupport(),
            new BrizySupport(),
            new ZionBuilderSupport(),
            new MailPoetSupport(),
        ];
    }

    /**
     * Called after all active plugins have loaded.
     *
     * @return void
     */
    public function register(): void
    {
        foreach ($this->supports as $support) {
            $support->register();
        }
    }

    /**
     * Import readers remain usable even when source products are uninstalled.
     *
     * @return list<AbstractTpImportAdapter>
     */
    public static function getImportAdapters(): array
    {
        return [
            new FileBirdImportAdapter(),
            new FoldersImportAdapter(),
            new RealMediaLibraryImportAdapter(),
        ];
    }
}
