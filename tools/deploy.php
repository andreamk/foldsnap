<?php

/**
 * Build a verified plugin distribution and a versioned ZIP from runtime inputs.
 *
 * Usage: php tools/deploy.php [existing-parent-directory] [--skip-build]
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Tools;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Throwable;

/**
 * Builds the FoldSnap plugin distribution.
 */
final class Deploy
{
    private const INCLUDED_FILES = [
        'foldsnap.php',
        'index.php',
        'uninstall.php',
        'readme.txt',
        'LICENSE.txt',
    ];

    private const INCLUDED_DIRECTORIES = [
        'assets/css',
        'assets/images',
        'assets/js',
        'src',
        'views/page',
        'views/parts',
        'languages',
    ];

    private const REQUIRED_SCRIPTS = [
        'assets/js/foldsnap-admin.js',
        'assets/js/foldsnap-admin.asset.php',
        'assets/js/foldsnap-feedback.js',
        'assets/js/foldsnap-feedback.asset.php',
        'assets/js/foldsnap-settings.js',
        'assets/js/foldsnap-settings.asset.php',
        'assets/js/foldsnap-dragdrop.js',
    ];

    private const STAGING_MARKER = '.foldsnap-distribution';

    private readonly string $pluginRoot;
    private readonly string $destination;

    /**
     * Resolve the source and destination before building.
     *
     * @param string|null $parent Requested destination parent.
     */
    private function __construct(?string $parent)
    {
        $this->pluginRoot  = dirname(__DIR__);
        $this->destination = $this->resolveDestination($parent ?? $this->pluginRoot . '/tools/tmp');
    }

    /**
     * Run the deploy command.
     *
     * @param string[] $arguments CLI arguments after the script name.
     *
     * @return int Process exit status.
     */
    public static function run(array $arguments): int
    {
        try {
            $parents = array_values(array_filter($arguments, static fn (string $argument): bool => $argument !== '--skip-build'));
            $deploy  = new self($parents[0] ?? null);
            $deploy->build(!in_array('--skip-build', $arguments, true));
            return 0;
        } catch (Throwable $error) {
            fwrite(STDERR, 'ERROR: ' . $error->getMessage() . "\n");
            return 1;
        }
    }

    /**
     * Build the assets, stage the selected files and create the versioned archive.
     *
     * @param bool $buildFrontend Whether to compile the frontend assets.
     *
     * @return void
     */
    private function build(bool $buildFrontend): void
    {
        if ($buildFrontend) {
            passthru('npm run build --prefix ' . escapeshellarg($this->pluginRoot), $status);
            if ($status !== 0) {
                throw new RuntimeException('Frontend build failed.');
            }
        }

        $files = $this->collectFiles();
        foreach (self::REQUIRED_SCRIPTS as $file) {
            if (!is_file($this->pluginRoot . '/' . $file)) {
                throw new RuntimeException('Missing built asset: ' . $file);
            }
        }
        $this->prepareStaging();
        foreach ($files as $file) {
            $this->copyFile($file);
        }
        $archive = $this->createZip($files);

        echo "Verified distribution: {$this->destination}\n";
        echo "Distribution ZIP: {$archive}\n";
    }

    /**
     * Validate the staging path before replacing any previous output.
     *
     * @param string $parent Existing destination parent directory.
     *
     * @return string Canonical destination.
     */
    private function resolveDestination(string $parent): string
    {
        $resolvedParent = realpath($parent);
        if ($resolvedParent === false || !is_dir($resolvedParent)) {
            throw new RuntimeException('Destination parent must be an existing directory.');
        }
        $destination = $resolvedParent . '/foldsnap';
        $stagingRoot = $this->pluginRoot . '/tools/tmp/';
        if (
            $destination === $this->pluginRoot
            || str_starts_with($this->pluginRoot . '/', $destination . '/')
            || (str_starts_with($destination . '/', $this->pluginRoot . '/') && !str_starts_with($destination . '/', $stagingRoot))
            || is_link($destination)
        ) {
            throw new RuntimeException('Unsafe distribution destination: source overlap or symbolic link.');
        }
        if (file_exists($destination) && (!is_dir($destination) || !is_file($destination . '/' . self::STAGING_MARKER))) {
            throw new RuntimeException('Refusing to replace a directory without a FoldSnap distribution marker.');
        }
        return $destination;
    }

    /**
     * Create a clean staging directory marked as owned by FoldSnap.
     *
     * @return void
     */
    private function prepareStaging(): void
    {
        if (is_dir($this->destination)) {
            $this->removeStagingDirectory();
        }
        $marker = $this->destination . '/' . self::STAGING_MARKER;
        if (!mkdir($this->destination, 0755, true) || file_put_contents($marker, "1\n") === false) {
            throw new RuntimeException('Cannot create distribution staging directory.');
        }
    }

    /**
     * Remove the validated staging directory without following links.
     *
     * @return void
     */
    private function removeStagingDirectory(): void
    {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->destination, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if (!$item instanceof SplFileInfo) {
                throw new RuntimeException('Invalid directory entry.');
            }
            if ($item->isDir() && !$item->isLink()) {
                if (!rmdir($item->getPathname())) {
                    throw new RuntimeException('Cannot remove distribution directory.');
                }
            } elseif (!unlink($item->getPathname())) {
                throw new RuntimeException('Cannot remove distribution file.');
            }
        }
        if (!rmdir($this->destination)) {
            throw new RuntimeException('Cannot remove distribution root.');
        }
    }

    /**
     * Expand the inclusion lists into paths relative to the plugin root.
     *
     * @return string[] Distribution files.
     */
    private function collectFiles(): array
    {
        $files = self::INCLUDED_FILES;
        foreach (self::INCLUDED_DIRECTORIES as $tree) {
            $directory = $this->pluginRoot . '/' . $tree;
            if (is_link($directory)) {
                throw new RuntimeException('Symbolic link in distribution tree: ' . $tree);
            }
            $entries = new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS);
            foreach (new RecursiveIteratorIterator($entries, RecursiveIteratorIterator::SELF_FIRST) as $item) {
                if (!$item instanceof SplFileInfo) {
                    throw new RuntimeException('Invalid distribution entry.');
                }
                $relative = substr($item->getPathname(), strlen($this->pluginRoot) + 1);
                if ($item->isLink()) {
                    throw new RuntimeException('Symbolic link in distribution tree: ' . $relative);
                }
                if (!$item->isDir()) {
                    $files[] = $relative;
                }
            }
        }
        return $files;
    }

    /**
     * Check a runtime file and copy it into staging.
     *
     * @param string $relative Path relative to the plugin root.
     *
     * @return void
     */
    private function copyFile(string $relative): void
    {
        $file = $this->pluginRoot . '/' . $relative;
        if (realpath($file) !== $file || !is_file($file)) {
            throw new RuntimeException('Invalid distribution input: ' . $relative);
        }
        $contents = file_get_contents($file);
        if ($contents === false) {
            throw new RuntimeException('Cannot read distribution input: ' . $relative);
        }
        if (preg_match('/-----BEGIN (?:[A-Z ]+ )?PRIVATE KEY-----|gh[pousr]_[A-Za-z0-9]{30,}|github_pat_[A-Za-z0-9_]{40,}|AKIA[0-9A-Z]{16}/', $contents)) {
            throw new RuntimeException('Potential credential in distribution input: ' . $relative);
        }
        $target = $this->destination . '/' . $relative;
        if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0755, true)) {
            throw new RuntimeException('Cannot create distribution directory.');
        }
        if (!copy($file, $target) || hash_file('sha256', $file) !== hash_file('sha256', $target)) {
            throw new RuntimeException('Distribution copy failed integrity check: ' . $relative);
        }
    }

    /**
     * Package the selected files under the plugin directory.
     *
     * @param string[] $files Paths relative to the plugin root.
     *
     * @return string Archive path beside the distribution directory.
     */
    private function createZip(array $files): string
    {
        $header = file_get_contents($this->destination . '/foldsnap.php');
        if ($header === false || !preg_match('/^\s*\*\s*Version:\s*(\d+\.\d+\.\d+)\s*$/m', $header, $matches)) {
            throw new RuntimeException('Cannot read the plugin version for ZIP packaging.');
        }
        $parent  = dirname($this->destination);
        $archive = $parent . '/foldsnap-' . $matches[1] . '.zip';
        if (is_link($archive) || (file_exists($archive) && !is_file($archive))) {
            throw new RuntimeException('Unsafe ZIP destination: symbolic link or non-file.');
        }
        // Start fresh so a repeated deployment cannot retain removed files.
        if (is_file($archive) && !unlink($archive)) {
            throw new RuntimeException('Cannot replace the previous distribution ZIP.');
        }
        $entries = array_map(static fn (string $file): string => escapeshellarg('foldsnap/' . $file), $files);
        passthru(
            'cd ' . escapeshellarg($parent)
            . ' && zip --quiet -MM -nw ' . escapeshellarg($archive) . ' -- ' . implode(' ', $entries),
            $status
        );
        if ($status !== 0) {
            throw new RuntimeException('Cannot create the distribution ZIP.');
        }
        return $archive;
    }
}

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

exit(Deploy::run(array_slice($argv ?? [], 1)));
