<?php

/**
 * Regression tests for compiled script manifests.
 *
 * @package FoldSnap\Tests\Unit\Core\Views
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Unit\Core\Views;

use FoldSnap\Core\Views\Assets;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class AssetsTests extends TestCase
{
    private string $handle;
    private string $manifestPath;

    /**
     * Reserve a unique manifest name without touching either built entry.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->handle       = 'foldsnap-test-' . bin2hex(random_bytes(8));
        $this->manifestPath = FOLDSNAP_PATH . '/assets/js/' . $this->handle . '.asset.php';
    }

    /**
     * Remove the disposable manifest after success or failure.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        if (is_file($this->manifestPath)) {
            unlink($this->manifestPath);
        }
        parent::tearDown();
    }

    /**
     * Return the manifest's dependencies and version unchanged.
     *
     * @return void
     */
    public function test_getScriptData_returns_valid_manifest(): void
    {
        $manifest = [
            'dependencies' => [
                'wp-element',
                'wp-i18n',
            ],
            'version'      => 'fixture-hash',
        ];
        $this->writeManifest($manifest);

        $this->assertSame($manifest, Assets::getScriptData($this->handle));
    }

    /**
     * Scripts without WordPress imports may have an empty dependency list.
     *
     * @return void
     */
    public function test_getScriptData_accepts_empty_dependencies(): void
    {
        $manifest = [
            'dependencies' => [],
            'version'      => 'fixture-hash',
        ];
        $this->writeManifest($manifest);

        $this->assertSame($manifest, Assets::getScriptData($this->handle));
    }

    /**
     * Fail explicitly when a compiled manifest is absent.
     *
     * @return void
     */
    public function test_getScriptData_rejects_missing_manifest(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('is missing or unreadable.');

        Assets::getScriptData($this->handle);
    }

    /**
     * Reject malformed build output before passing it to WordPress.
     *
     * @param mixed  $manifest Manifest return value.
     * @param string $message  Expected validation diagnostic.
     *
     * @dataProvider invalidManifestProvider
     *
     * @return void
     */
    public function test_getScriptData_rejects_invalid_manifest(mixed $manifest, string $message): void
    {
        $this->writeManifest($manifest);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);

        Assets::getScriptData($this->handle);
    }

    /**
     * Supply invalid structures and invalid dependency elements.
     *
     * @return array<string, array{mixed, string}>
     */
    public static function invalidManifestProvider(): array
    {
        $structureError  = 'has invalid dependencies or version.';
        $dependencyError = 'contains an invalid dependency.';

        return [
            'not an array'         => [
                false,
                $structureError,
            ],
            'missing dependencies' => [
                ['version' => 'hash'],
                $structureError,
            ],
            'missing version'      => [
                ['dependencies' => []],
                $structureError,
            ],
            'dependencies scalar'  => [
                [
                    'dependencies' => 'wp-element',
                    'version'      => 'hash',
                ],
                $structureError,
            ],
            'version numeric'      => [
                [
                    'dependencies' => [],
                    'version'      => 123,
                ],
                $structureError,
            ],
            'version empty'        => [
                [
                    'dependencies' => [],
                    'version'      => '',
                ],
                $structureError,
            ],
            'dependency empty'     => [
                [
                    'dependencies' => [
                        'wp-element',
                        '',
                    ],
                    'version'      => 'hash',
                ],
                $dependencyError,
            ],
            'dependency numeric'   => [
                [
                    'dependencies' => [123],
                    'version'      => 'hash',
                ],
                $dependencyError,
            ],
        ];
    }

    /**
     * Write a manifest that returns the requested fixture value.
     *
     * @param mixed $manifest Manifest return value.
     *
     * @return void
     */
    private function writeManifest(mixed $manifest): void
    {
        file_put_contents($this->manifestPath, '<?php return ' . var_export($manifest, true) . ';');
    }
}
