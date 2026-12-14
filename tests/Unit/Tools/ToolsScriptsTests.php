<?php

/**
 * Regression tests for distribution and test-environment entry points.
 *
 * @package FoldSnap\Tests\Unit\Tools
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ZipArchive;

class ToolsScriptsTests extends TestCase
{
    private string $workspace;

    /**
     * Create a disposable repository fixture.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->workspace = sys_get_temp_dir() . '/foldsnap-tools-' . bin2hex(random_bytes(8));
        mkdir($this->workspace . '/foldsnap/tools', 0700, true);
        copy(dirname(__DIR__, 3) . '/tools/deploy.php', $this->workspace . '/foldsnap/tools/deploy.php');
        file_put_contents($this->workspace . '/foldsnap/preserve.txt', 'source must survive');
    }

    /**
     * Remove only the disposable fixture, without following symbolic links.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->workspace, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isDir() && !$item->isLink()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($this->workspace);
        parent::tearDown();
    }

    /**
     * Reject a parent whose appended plugin slug resolves to the source itself.
     *
     * @return void
     */
    public function test_repository_destination(): void
    {
        [
            $status,
            $output,
        ] = $this->runTool('deploy.php', [$this->workspace]);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('Unsafe distribution destination', $output);
        $this->assertSame('source must survive', file_get_contents($this->workspace . '/foldsnap/preserve.txt'));
    }

    /**
     * Reject output nested in application source.
     *
     * @return void
     */
    public function test_nested_destination(): void
    {
        [
            $status,
            $output,
        ] = $this->runTool('deploy.php', [$this->workspace . '/foldsnap']);
        $this->assertSame(1, $status);
        $this->assertStringContainsString('Unsafe distribution destination', $output);
    }

    /**
     * Preserve an existing unrelated destination directory.
     *
     * @return void
     */
    public function test_unowned_destination(): void
    {
        mkdir($this->workspace . '/staging/foldsnap', 0700, true);
        file_put_contents($this->workspace . '/staging/foldsnap/keep.txt', 'unrelated');
        [
            $status,
            $output,
        ] = $this->runTool('deploy.php', [$this->workspace . '/staging']);
        $this->assertSame(1, $status);
        $this->assertStringContainsString('without a FoldSnap distribution marker', $output);
        $this->assertSame('unrelated', file_get_contents($this->workspace . '/staging/foldsnap/keep.txt'));
    }

    /**
     * Refuse destination symlinks without modifying their targets.
     *
     * @return void
     */
    public function test_symlink_destination(): void
    {
        mkdir($this->workspace . '/staging');
        symlink($this->workspace . '/foldsnap', $this->workspace . '/staging/foldsnap');
        [
            $status,
            $output,
        ] = $this->runTool('deploy.php', [$this->workspace . '/staging']);
        $this->assertSame(1, $status);
        $this->assertStringContainsString('symbolic link', $output);
        $this->assertSame('source must survive', file_get_contents($this->workspace . '/foldsnap/preserve.txt'));
    }

    /**
     * Package only runtime files and permit replacement of owned staging output.
     *
     * @return void
     */
    public function test_distribution_contents(): void
    {
        $this->prepareDistribution();
        [
            $status,
            $output,
        ] = $this->runTool('deploy.php', [$this->workspace . '/staging', '--skip-build']);
        $this->assertSame(0, $status, $output);
        $destination = $this->workspace . '/staging/foldsnap';
        $this->assertSame('<?php // fixture', file_get_contents($destination . '/src/Runtime.php'));
        $this->assertFileExists($destination . '/assets/js/foldsnap-admin.js');
        $this->assertFileExists($destination . '/LICENSE.txt');
        $this->assertFileDoesNotExist($destination . '/.env');
        $this->assertFileDoesNotExist($destination . '/eslint.config.cjs');
        $this->assertDirectoryDoesNotExist($destination . '/views/js');
        $archive = new ZipArchive();
        $this->assertTrue($archive->open($this->workspace . '/staging/foldsnap-1.2.3.zip'));
        $this->assertNotFalse($archive->locateName('foldsnap/foldsnap.php'));
        $this->assertNotFalse($archive->locateName('foldsnap/readme.txt'));
        $this->assertNotFalse($archive->locateName('foldsnap/src/Runtime.php'));
        $this->assertNotFalse($archive->locateName('foldsnap/languages/foldsnap.pot'));
        $this->assertNotFalse($archive->locateName('foldsnap/assets/images/foldsnap-admin.svg'));
        $this->assertFalse($archive->locateName('foldsnap/.foldsnap-distribution'));
        $this->assertFalse($archive->locateName('foldsnap/.env'));
        $this->assertFalse($archive->locateName('foldsnap/tests/RuntimeTests.php'));
        $this->assertFalse($archive->locateName('foldsnap/tools/deploy.php'));
        $this->assertNotFalse($archive->locateName('foldsnap/assets/js/new-feature.js'));
        $this->assertNotFalse($archive->locateName('foldsnap/assets/images/icon.webp'));
        $this->assertFalse($archive->locateName('foldsnap/CHANGELOG.md'));
        $this->assertTrue($archive->addFromString('foldsnap/stale.txt', 'old build'));
        $archive->close();
        file_put_contents($destination . '/stale.txt', 'old build');
        [
            $status,
            $output,
        ] = $this->runTool('deploy.php', [$this->workspace . '/staging', '--skip-build']);
        $this->assertSame(0, $status, $output);
        $this->assertFileDoesNotExist($destination . '/stale.txt');
        $this->assertTrue($archive->open($this->workspace . '/staging/foldsnap-1.2.3.zip'));
        $this->assertFalse($archive->locateName('foldsnap/stale.txt'));
        $archive->close();
    }

    /**
     * Missing frontend entry points stop deployment before staging.
     *
     * @return void
     */
    public function test_missing_entry_points(): void
    {
        $this->prepareDistribution();
        unlink($this->workspace . '/foldsnap/assets/js/foldsnap-settings.asset.php');
        [
            $status,
            $output,
        ] = $this->runTool('deploy.php', [$this->workspace . '/staging', '--skip-build']);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('Missing built asset: assets/js/foldsnap-settings.asset.php', $output);
        $this->assertDirectoryDoesNotExist($this->workspace . '/staging/foldsnap');
    }

    /**
     * Reject common credential patterns even within an allowed runtime file.
     *
     * @return void
     */
    public function test_credential_scan(): void
    {
        $this->prepareDistribution();
        file_put_contents($this->workspace . '/foldsnap/src/Runtime.php', 'ghp_' . str_repeat('a', 36));
        [
            $status,
            $output,
        ] = $this->runTool('deploy.php', [$this->workspace . '/staging', '--skip-build']);
        $this->assertSame(1, $status);
        $this->assertStringContainsString('Potential credential', $output);
        $this->assertStringNotContainsString(str_repeat('a', 36), $output);
    }

    /**
     * Propagate installation failures and keep credentials out of output and argv.
     *
     * @return void
     */
    public function test_installer_failure(): void
    {
        $this->prepareInstaller(23);
        [
            $status,
            $output,
        ] = $this->runTool('phpunit-install.php', ['--keep-cache']);
        $this->assertSame(23, $status);
        $this->assertStringContainsString('installer invoked', $output);
        $this->assertStringNotContainsString('private-test-password', $output);
    }

    /**
     * Preserve a successful installer exit status.
     *
     * @return void
     */
    public function test_installer_success(): void
    {
        $this->prepareInstaller(0);
        [
            $status,
            $output,
        ] = $this->runTool('phpunit-install.php', ['--keep-cache']);
        $this->assertSame(0, $status, $output);
        $this->assertStringNotContainsString('private-test-password', $output);
    }

    /**
     * Preserve unrelated WordPress files before invoking any installer subprocess.
     *
     * @return void
     */
    public function test_unowned_installation(): void
    {
        $this->prepareInstaller(0);
        unlink($this->workspace . '/cache/.foldsnap-phpunit-environment');
        mkdir($this->workspace . '/cache/wordpress');
        file_put_contents($this->workspace . '/cache/wordpress/keep.txt', 'unrelated site');

        [
            $status,
            $output,
        ] = $this->runTool('phpunit-install.php', []);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('unowned test environment', $output);
        $this->assertStringNotContainsString('installer invoked', $output);
        $this->assertSame('unrelated site', file_get_contents($this->workspace . '/cache/wordpress/keep.txt'));
        $this->assertFileDoesNotExist($this->workspace . '/cache/.foldsnap-phpunit-environment');
    }

    /**
     * Remove cache symlinks without traversing their external targets.
     *
     * @return void
     */
    public function test_symlink_cleanup(): void
    {
        $this->prepareInstaller(0);
        mkdir($this->workspace . '/cache/wordpress/nested', 0700, true);
        mkdir($this->workspace . '/preserved');
        file_put_contents($this->workspace . '/preserved/keep.txt', 'unrelated data');
        symlink($this->workspace . '/preserved', $this->workspace . '/cache/wordpress/nested/link');
        symlink($this->workspace . '/preserved', $this->workspace . '/cache/wordpress-tests-lib');

        [
            $status,
            $output,
        ] = $this->runTool('phpunit-install.php', []);

        $this->assertSame(0, $status, $output);
        $this->assertSame('unrelated data', file_get_contents($this->workspace . '/preserved/keep.txt'));
        $this->assertDirectoryDoesNotExist($this->workspace . '/cache/wordpress');
        $this->assertFalse(is_link($this->workspace . '/cache/wordpress-tests-lib'));
    }

    /**
     * Reject development branches before building or publishing a release.
     *
     * @return void
     */
    public function test_release_branch(): void
    {
        $source = $this->workspace . '/foldsnap';
        copy(dirname(__DIR__, 3) . '/tools/release.php', $source . '/tools/release.php');
        exec('git init --quiet --initial-branch=develop ' . escapeshellarg($source), $lines, $status);
        $this->assertSame(0, $status);

        [
            $status,
            $output,
        ] = $this->runTool('release.php', ['1.2.3']);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('Releases must run from main', $output);
        $this->assertStringNotContainsString('Running quality checks', $output);
        $this->assertDirectoryDoesNotExist($source . '/tools/tmp');
        $this->assertFileDoesNotExist($source . '/.git/refs/tags/v1.2.3');
    }

    /**
     * Release preparation preserves the WordPress changelog entries.
     *
     * @return void
     */
    public function test_changelog_roundtrip(): void
    {
        $this->prepareDistribution();
        $source = $this->prepareReleaseDriver();
        file_put_contents(
            $source . '/readme.txt',
            "Stable tag: 1.2.3\n\n== Description ==\n\nDescription.\n\n"
            . "== Changelog ==\n\n= 1.2.3 =\n* Old notes.\n\n== Screenshots ==\n\nScreenshot.\n"
        );
        $notes   = $this->workspace . '/notes.txt';
        $section = "== Changelog ==\n\n= 2.3.4 =\n* [NEW] First change.\n* [UPD] Second change.\n* [FIX] Third change.\n";
        file_put_contents($notes, $section);
        [
            $status,
            $output,
        ] = $this->runTool('release.php', ['--prepare', '2.3.4', $notes]);

        $this->assertSame(0, $status, $output);
        $expected = "Stable tag: 2.3.4\n\n== Description ==\n\nDescription.\n\n" . $section
            . "\n= 1.2.3 =\n* Old notes.\n\n== Screenshots ==\n\nScreenshot.\n";
        $this->assertSame($expected, file_get_contents($source . '/readme.txt'));

        // Preparing the same release again must not duplicate either version.
        [
            $status,
            $output,
        ] = $this->runTool('release.php', ['--prepare', '2.3.4', $notes]);
        $this->assertSame(0, $status, $output);
        $this->assertSame($expected, file_get_contents($source . '/readme.txt'));
        foreach (['foldsnap.php', 'src/constants.php', 'tools/phpstan/constants.php', 'languages/foldsnap.pot'] as $file) {
            $this->assertStringContainsString('2.3.4', (string) file_get_contents($source . '/' . $file), $file);
        }
        foreach (['package.json', 'package-lock.json'] as $file) {
            $manifest = json_decode((string) file_get_contents($source . '/' . $file), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('2.3.4', $manifest['version']);
            if ($file === 'package-lock.json') {
                $this->assertSame('2.3.4', $manifest['packages']['']['version']);
            }
            file_put_contents($source . '/' . $file, json_encode($manifest, JSON_THROW_ON_ERROR));
        }

        $this->prepareReleaseGit();
        $bin = $this->workspace . '/bin';
        mkdir($bin);
        file_put_contents($bin . '/composer', "#!/bin/sh\nexit 0\n");
        file_put_contents($bin . '/gh', "#!/bin/sh\n" . 'if [ "$1" = release ]; then cat > "$NOTES_CAPTURE"; fi' . "\n");
        chmod($bin . '/composer', 0700);
        chmod($bin . '/gh', 0700);
        [
            $status,
            $output,
        ] = $this->runTool('release.php', ['2.3.4'], [
            'PATH'          => $bin . PATH_SEPARATOR . getenv('PATH'),
            'NOTES_CAPTURE' => $this->workspace . '/published-notes',
        ]);
        $this->assertSame(0, $status, $output);
        $this->assertSame("* [NEW] First change.\n* [UPD] Second change.\n* [FIX] Third change.\n", file_get_contents($this->workspace . '/published-notes'));
    }

    /**
     * A release cannot reuse a remote tag pointing to a different commit.
     *
     * @return void
     */
    public function test_conflicting_release_tag(): void
    {
        $source = $this->prepareReleaseDriver();
        $this->prepareReleaseGit();
        $this->git('tag -a v1.2.3 -m Initial');
        $this->git('commit --allow-empty --quiet -m Review');
        $this->git('push --quiet origin main refs/tags/v1.2.3');
        $this->git('tag -d v1.2.3');
        $bin = $this->workspace . '/bin';
        mkdir($bin);
        file_put_contents($bin . '/gh', "#!/bin/sh\nexit 99\n");
        chmod($bin . '/gh', 0700);

        [
            $status,
            $output,
        ] = $this->runTool('release.php', ['1.2.3'], [
            'PATH' => $bin . PATH_SEPARATOR . getenv('PATH'),
        ]);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('Remote tag v1.2.3 points to another commit', $output);
        $this->assertStringNotContainsString('Running quality checks', $output);
        $this->assertFileDoesNotExist($source . '/tools/tmp/foldsnap-1.2.3.zip');
    }

    /**
     * An extraction failure preserves the existing translation template.
     *
     * @return void
     */
    public function test_failed_pot_extraction(): void
    {
        $source = $this->workspace . '/foldsnap';
        $bin    = $this->workspace . '/bin';
        mkdir($bin);
        mkdir($source . '/languages');
        $template = $source . '/languages/foldsnap.pot';
        file_put_contents($template, 'existing translations');
        copy(dirname(__DIR__, 3) . '/tools/generate-pot.sh', $source . '/tools/generate-pot.sh');
        file_put_contents($source . '/tools/deploy.php', '<?php mkdir($argv[1] . "/foldsnap");');
        file_put_contents(
            $bin . '/wp',
            "#!/usr/bin/env bash\n"
            . '[[ $1 == i18n && $2 == make-pot && -d $3 ]] || exit 99' . "\n"
            . 'printf "partial output" > "$4"' . "\n"
            . "exit 17\n"
        );
        chmod($bin . '/wp', 0700);

        [$status] = $this->runTool('generate-pot.sh', [], [
            'PATH'   => $bin . PATH_SEPARATOR . getenv('PATH'),
            'TMPDIR' => $this->workspace,
        ]);

        $this->assertSame(17, $status);
        $this->assertSame('existing translations', file_get_contents($template));
        $this->assertSame([], glob($this->workspace . '/foldsnap-pot.*'));
    }

    /**
     * Supply minimal runtime assets without a build.
     *
     * @return void
     */
    private function prepareDistribution(): void
    {
        $source = $this->workspace . '/foldsnap';
        mkdir($this->workspace . '/staging');
        foreach (['src', 'views/page', 'views/parts', 'views/js', 'assets/css', 'assets/images', 'assets/js', 'languages', 'tests'] as $directory) {
            mkdir($source . '/' . $directory, 0700, true);
        }
        foreach (
            [
                'foldsnap.php',
                'index.php',
                'uninstall.php',
                'readme.txt',
                'LICENSE.txt',
                'CHANGELOG.md',
                'assets/css/foldsnap-admin.css',
                'assets/css/foldsnap-settings.css',
                'assets/css/foldsnap-tooltip.css',
                'assets/images/foldsnap-admin.svg',
                'assets/images/icon.webp',
                'assets/js/new-feature.js',
                'languages/foldsnap.pot',
                'tests/RuntimeTests.php',
                '.env',
                'eslint.config.cjs',
            ] as $file
        ) {
            file_put_contents($source . '/' . $file, 'fixture');
        }
        file_put_contents($source . '/foldsnap.php', "<?php\n/**\n * Version: 1.2.3\n */\n");
        file_put_contents($source . '/src/Runtime.php', '<?php // fixture');
        file_put_contents($source . '/views/js/development.js', 'development source');
        $scripts = [
            'foldsnap-admin.js',
            'foldsnap-admin.asset.php',
            'foldsnap-feedback.js',
            'foldsnap-feedback.asset.php',
            'foldsnap-settings.js',
            'foldsnap-settings.asset.php',
            'foldsnap-dragdrop.js',
        ];
        foreach ($scripts as $file) {
            file_put_contents($source . '/assets/js/' . $file, 'compiled fixture');
        }
    }

    /**
     * Supply the version fields and existing notes consumed by the release driver.
     *
     * @return string Fixture checkout.
     */
    private function prepareReleaseDriver(): string
    {
        $source = $this->workspace . '/foldsnap';
        copy(dirname(__DIR__, 3) . '/tools/release.php', $source . '/tools/release.php');
        foreach (['src', 'tools/phpstan', 'languages', 'tools/tmp'] as $directory) {
            if (!is_dir($source . '/' . $directory)) {
                mkdir($source . '/' . $directory);
            }
        }
        file_put_contents($source . '/foldsnap.php', "<?php\n/**\n * Version: 1.2.3\n */\n");
        foreach (['src/constants.php', 'tools/phpstan/constants.php'] as $file) {
            file_put_contents($source . '/' . $file, "<?php\ndefine('FOLDSNAP_VERSION', '1.2.3');\n");
        }
        file_put_contents($source . '/readme.txt', "Stable tag: 1.2.3\n\n== Changelog ==\n\n= 1.2.3 =\n* [NEW] Existing notes.\n");
        file_put_contents($source . '/languages/foldsnap.pot', '"Project-Id-Version: FoldSnap 1.2.3\\n"' . "\n");
        file_put_contents($source . '/package.json', '{"version":"1.2.3"}');
        file_put_contents($source . '/package-lock.json', '{"version":"1.2.3","packages":{"":{"version":"1.2.3"}}}');
        return $source;
    }

    /**
     * Create a reviewed main branch with a disposable local remote.
     *
     * @return void
     */
    private function prepareReleaseGit(): void
    {
        $origin = $this->workspace . '/origin.git';
        $this->git('init --bare --quiet ' . escapeshellarg($origin));
        $this->git('init --quiet --initial-branch=main');
        $this->git('config user.name FoldSnap');
        $this->git('config user.email fixture@example.invalid');
        $this->git('add .');
        $this->git('commit --quiet -m Initial');
        $this->git('remote add origin ' . escapeshellarg($origin));
        $this->git('push --quiet origin main');
    }

    /**
     * Run a fixed Git fixture command in the disposable checkout.
     *
     * @param string $arguments Shell arguments for Git.
     *
     * @return void
     */
    private function git(string $arguments): void
    {
        exec('git -C ' . escapeshellarg($this->workspace . '/foldsnap') . ' ' . $arguments . ' 2>&1', $output, $status);
        $this->assertSame(0, $status, implode("\n", $output));
    }

    /**
     * Replace network/database setup with a subprocess that checks the boundary.
     *
     * @param int $status Requested subprocess status.
     *
     * @return void
     */
    private function prepareInstaller(int $status): void
    {
        $tools = $this->workspace . '/foldsnap/tools';
        mkdir($this->workspace . '/cache', 0700, true);
        file_put_contents($this->workspace . '/cache/.foldsnap-phpunit-environment', "FoldSnap PHPUnit environment\n");
        copy(dirname(__DIR__, 3) . '/tools/phpunit-install.php', $tools . '/phpunit-install.php');
        $config = [
            'testPath'   => $this->workspace . '/cache',
            'dbHost'     => 'localhost',
            'dbName'     => 'foldsnap_phpunit_tests',
            'dbUser'     => 'fixture',
            'dbPassword' => 'private-test-password',
            'wpVersion'  => '7.1.4',
        ];
        file_put_contents($tools . '/phpunit-install-config.json', json_encode($config, JSON_THROW_ON_ERROR));
        file_put_contents(
            $tools . '/install-wp-tests.sh',
            "#!/usr/bin/env bash\n"
            . '[[ $3 == "" && $MYSQL_PWD == "private-test-password" ]] || exit 99' . "\n"
            . "echo 'installer invoked'\nexit " . $status . "\n"
        );
    }

    /**
     * Execute a copied tool with combined diagnostic output.
     *
     * @param string                     $tool        Script name.
     * @param string[]                   $arguments   CLI arguments.
     * @param array<string, string>|null $environment Subprocess environment, or null to inherit.
     *
     * @return array{int, string} Exit status and output.
     */
    private function runTool(string $tool, array $arguments, ?array $environment = null): array
    {
        $process = proc_open(
            array_merge([str_ends_with($tool, '.sh') ? 'bash' : PHP_BINARY, $this->workspace . '/foldsnap/tools/' . $tool], $arguments),
            [
                0 => [
                    'pipe',
                    'r',
                ],
                1 => [
                    'pipe',
                    'w',
                ],
                2 => [
                    'redirect',
                    1,
                ],
            ],
            $pipes,
            null,
            $environment
        );
        $this->assertIsResource($process);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $this->assertIsString($output);
        return [
            proc_close($process),
            $output,
        ];
    }
}
