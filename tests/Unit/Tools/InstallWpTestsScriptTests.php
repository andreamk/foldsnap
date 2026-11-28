<?php

/**
 * Regression tests for the real WordPress test-environment shell installer.
 *
 * @package FoldSnap\Tests\Unit\Tools
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class InstallWpTestsScriptTests extends TestCase
{
    private const PASSWORD = "quote'\"\\dollar\$value\nnext line";

    private string $workspace;

    /**
     * Isolate the real installer from network, database and shared caches.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->workspace = sys_get_temp_dir() . '/foldsnap-installer-' . bin2hex(random_bytes(8));
        foreach (['bin', 'wordpress/wp-includes', 'wordpress-tests-lib/includes', 'wordpress-tests-lib/data'] as $directory) {
            mkdir($this->workspace . '/' . $directory, 0700, true);
        }
        copy(dirname(__DIR__, 3) . '/tools/install-wp-tests.sh', $this->workspace . '/install-wp-tests.sh');
        file_put_contents($this->workspace . '/wordpress/wp-includes/version.php', '<?php // Cached core fixture.');
        file_put_contents($this->workspace . '/config-sample.php', <<<'PHP'
<?php
define( 'DB_NAME', 'database_name_here' );
define( 'DB_USER', 'username_here' );
define( 'DB_PASSWORD', 'password_here' );
define( 'DB_HOST', 'localhost' );
define( 'ABSPATH', dirname( __FILE__ ) . '/src/' );
PHP
        );

        $stub = <<<'BASH'
#!/usr/bin/env bash
set -euo pipefail
command=${0##*/}
printf '%s\n' "$@" >> "$FOLDSNAP_INSTALLER_WORKSPACE/$command.args"
if [[ $command == ${FOLDSNAP_INSTALLER_FAIL_COMMAND:-} ]]; then
    printf 'simulated %s failure\n' "$command" >&2
    exit 23
fi
case $command in
    curl) cp "$FOLDSNAP_INSTALLER_WORKSPACE/config-sample.php" "${@: -1}" ;;
    mysql|mysqladmin) exit 0 ;;
    *) echo 'Unexpected network or archive command' >&2; exit 99 ;;
esac
BASH;
        foreach (['curl', 'mysql', 'mysqladmin', 'svn', 'tar'] as $command) {
            $path = $this->workspace . '/bin/' . $command;
            file_put_contents($path, $stub);
            chmod($path, 0700);
        }
    }

    /**
     * Remove only this test's disposable files.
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
     * Evaluate the generated config in PHP to verify lossless credentials.
     *
     * @return void
     */
    public function test_installer_round_trips_special_character_credentials(): void
    {
        [
            $status,
            $output,
        ] = $this->runInstaller('database.test:3307');
        $this->assertSame(0, $status, $output);
        $this->assertStringNotContainsString(self::PASSWORD, $output);

        [
            $configStatus,
            $configOutput,
        ] = $this->runCommand([
            PHP_BINARY,
            '-r',
            'require $argv[1]; echo json_encode([DB_NAME, DB_USER, DB_PASSWORD, DB_HOST, ABSPATH], JSON_THROW_ON_ERROR);',
            $this->workspace . '/wordpress-tests-lib/wp-tests-config.php',
        ]);

        $this->assertSame(0, $configStatus, $configOutput);
        $this->assertSame([
            'fixture_db',
            'fixture_user',
            self::PASSWORD,
            'database.test:3307',
            $this->workspace . '/wordpress/',
        ], json_decode($configOutput, true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * Pass host, port or socket consistently to both database clients.
     *
     * @param string   $host    Configured database host.
     * @param string[] $options Expected connection options.
     *
     * @dataProvider databaseHostProvider
     *
     * @return void
     */
    public function test_installer_passes_database_connection_options(string $host, array $options): void
    {
        [
            $status,
            $output,
        ] = $this->runInstaller($host);

        $this->assertSame(0, $status, $output);
        $this->assertSame(
            array_merge(['--user=fixture_user'], $options, ['--batch', '--skip-column-names', '--execute=SHOW DATABASES']),
            file($this->workspace . '/mysql.args', FILE_IGNORE_NEW_LINES)
        );
        $this->assertSame(
            array_merge(['--user=fixture_user'], $options, ['create', 'fixture_db']),
            file($this->workspace . '/mysqladmin.args', FILE_IGNORE_NEW_LINES)
        );
    }

    /**
     * Cover each supported database host format without a live database.
     *
     * @return array<string, array{string, list<string>}>
     */
    public static function databaseHostProvider(): array
    {
        return [
            'hostname' => [
                'localhost',
                [
                    '--host=localhost',
                    '--protocol=tcp',
                ],
            ],
            'port'     => [
                'database.test:3307',
                [
                    '--host=database.test',
                    '--port=3307',
                    '--protocol=tcp',
                ],
            ],
            'socket'   => [
                'localhost:/tmp/fixture.sock',
                ['--socket=/tmp/fixture.sock'],
            ],
        ];
    }

    /**
     * Generate configuration without invoking either database client.
     *
     * @return void
     */
    public function test_installer_skips_database_creation_when_requested(): void
    {
        [
            $status,
            $output,
        ] = $this->runInstaller('localhost', true);

        $this->assertSame(0, $status, $output);
        $this->assertFileExists($this->workspace . '/wordpress-tests-lib/wp-tests-config.php');
        $this->assertFileDoesNotExist($this->workspace . '/mysql.args');
        $this->assertFileDoesNotExist($this->workspace . '/mysqladmin.args');
    }

    /**
     * Stop at a failing external command and do not log the password.
     *
     * @param string $command Command whose stub must fail.
     *
     * @dataProvider failingCommandProvider
     *
     * @return void
     */
    public function test_installer_propagates_command_failure_without_exposing_password(string $command): void
    {
        [
            $status,
            $output,
        ] = $this->runInstaller('localhost', false, $command);

        $this->assertSame(23, $status, $output);
        $this->assertStringContainsString('simulated ' . $command . ' failure', $output);
        $this->assertStringNotContainsString(self::PASSWORD, $output);
        $this->assertStringNotContainsString('dollar$value', $output);
        if ('mysqladmin' !== $command) {
            $this->assertFileDoesNotExist($this->workspace . '/mysqladmin.args');
        }
        if ('curl' === $command) {
            $this->assertFileDoesNotExist($this->workspace . '/mysql.args');
        }
    }

    /**
     * Cover download, database discovery and database creation failures.
     *
     * @return array<string, array{string}>
     */
    public static function failingCommandProvider(): array
    {
        return [
            'download'          => ['curl'],
            'database lookup'   => ['mysql'],
            'database creation' => ['mysqladmin'],
        ];
    }

    /**
     * Run the copied shell script with isolated paths and a fake password.
     *
     * @param string $host        Database host.
     * @param bool   $skipDb      Skip database creation.
     * @param string $failCommand Command whose stub must fail.
     *
     * @return array{int, string}
     */
    private function runInstaller(string $host, bool $skipDb = false, string $failCommand = ''): array
    {
        return $this->runCommand([
            'bash',
            $this->workspace . '/install-wp-tests.sh',
            'fixture_db',
            'fixture_user',
            '',
            $host,
            '7.1.4',
            $skipDb ? 'true' : 'false',
        ], [
            'TMPDIR'                          => $this->workspace,
            'WP_CORE_DIR'                     => $this->workspace . '/wordpress',
            'WP_TESTS_DIR'                    => $this->workspace . '/wordpress-tests-lib',
            'MYSQL_PWD'                       => self::PASSWORD,
            'PATH'                            => $this->workspace . '/bin:' . getenv('PATH'),
            'FOLDSNAP_INSTALLER_WORKSPACE'    => $this->workspace,
            'FOLDSNAP_INSTALLER_FAIL_COMMAND' => $failCommand,
        ]);
    }

    /**
     * Execute an argv array with combined diagnostics and explicit overrides.
     *
     * @param string[]              $command   Executable and arguments.
     * @param array<string, string> $overrides Environment overrides.
     *
     * @return array{int, string}
     */
    private function runCommand(array $command, array $overrides = []): array
    {
        $environment = getenv();
        $this->assertIsArray($environment);
        $process = proc_open(
            $command,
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
            array_merge($environment, $overrides)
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
