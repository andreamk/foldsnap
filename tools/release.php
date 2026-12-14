#!/usr/bin/env php
<?php

/**
 * Prepare or publish a FoldSnap release.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

namespace FoldSnap\Tools;

use RuntimeException;
use stdClass;
use Throwable;

final class Release
{
    private const VERSION_FIELDS = [
        'foldsnap.php'                => '~^ \* Version: \K\d+\.\d+\.\d+(?=\r?$)~m',
        'src/constants.php'           => "~^define\\('FOLDSNAP_VERSION', '\\K\\d+\\.\\d+\\.\\d+(?='\\);\\r?$)~m",
        'tools/phpstan/constants.php' => "~^define\\('FOLDSNAP_VERSION', '\\K\\d+\\.\\d+\\.\\d+(?='\\);\\r?$)~m",
        'languages/foldsnap.pot'      => '~^"Project-Id-Version: FoldSnap \K\d+\.\d+\.\d+(?=\\\\n"\r?$)~m',
        'readme.txt'                  => '~^Stable tag: \K\d+\.\d+\.\d+(?=\r?$)~m',
    ];

    /**
     * Dispatch release preparation or publication from the command line.
     *
     * @param string[] $arguments Command-line arguments after the script name.
     *
     * @return int Process exit status.
     */
    public static function run(array $arguments): int
    {
        try {
            $prepare = count($arguments) === 3 && $arguments[0] === '--prepare';
            if (!$prepare && count($arguments) !== 1) {
                throw new RuntimeException('Usage: tools/release.php --prepare VERSION NOTES_FILE | tools/release.php VERSION');
            }
            $version = $arguments[$prepare ? 1 : 0];
            if (!preg_match('~^(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)$~D', $version)) {
                throw new RuntimeException('Expected a release version in X.Y.Z format.');
            }
            $notes = $prepare ? self::readFile($arguments[2]) : null;
            if (!chdir(dirname(__DIR__))) {
                throw new RuntimeException('Cannot enter the project root.');
            }
            if ($notes !== null) {
                self::metadata($version, $notes);
            } else {
                self::publish($version);
            }
            return 0;
        } catch (Throwable $error) {
            fwrite(STDERR, $error->getMessage() . PHP_EOL);
            return 1;
        }
    }

    /**
     * Prepare all version fields together, or verify them and return the committed release notes.
     *
     * @param string      $version Release version.
     * @param string|null $notes   WordPress changelog section during preparation.
     *
     * @return string Release bullets for GitHub.
     */
    private static function metadata(string $version, ?string $notes = null): string
    {
        $original = [];
        $updated  = [];
        foreach (self::VERSION_FIELDS as $file => $pattern) {
            $original[$file] = self::readFile($file);
            $updated[$file]  = preg_replace($pattern, $version, $original[$file], -1, $count);
            if ($updated[$file] === null || $count !== 1) {
                throw new RuntimeException('Missing or ambiguous version field in ' . $file);
            }
        }

        $readme = $updated['readme.txt'];
        $header = '== Changelog ==';
        $count  = preg_match_all('~^== Changelog ==[ \t]*\r?$.*?(?=^== [^=\r\n]+ ==[ \t]*\r?$|\z)~ms', $readme, $sections, PREG_OFFSET_CAPTURE);
        if ($count === false || $count > 1) {
            throw new RuntimeException('Ambiguous Changelog section in readme.txt.');
        }
        [
            $section,
            $offset,
        ] = $sections[0][0] ?? [
            '',
            strlen($readme),
        ];

        // Keep historical entries in the readme and publish only the newest one.
        $entries = preg_split('/(?=^= [^=\r\n]+ =[ \t]*\r?$)/m', trim(substr($section, strlen($header))), -1, PREG_SPLIT_NO_EMPTY);
        if ($entries === false) {
            throw new RuntimeException('Cannot read the changelog entries.');
        }
        $current = $entries[0] ?? '';
        if (str_starts_with($current, "= $version =")) {
            array_shift($entries);
        }
        $lines = preg_split('/\R(?:[ \t]*\R)*/', trim($notes ?? "$header\n\n$current"), -1, PREG_SPLIT_NO_EMPTY);
        if ($lines === false || array_shift($lines) !== $header || array_shift($lines) !== "= $version =" || $lines === []) {
            throw new RuntimeException('Expected one WordPress Changelog entry for ' . $version);
        }
        foreach ($lines as $line) {
            if (!preg_match('/^\* \[(?:NEW|UPD|FIX)\] \S/', $line)) {
                throw new RuntimeException('Expected a [NEW], [UPD] or [FIX] changelog bullet: ' . $line);
            }
        }
        $bullets = implode("\n", $lines);
        if ($notes !== null) {
            $history               = rtrim(implode('', $entries));
            $before                = rtrim(substr($readme, 0, $offset));
            $after                 = ltrim(substr($readme, $offset + strlen($section)));
            $updated['readme.txt'] = ($before === '' ? '' : $before . "\n\n") . "$header\n\n= $version =\n$bullets\n"
                . ($history === '' ? '' : "\n" . $history . "\n")
                . ($after === '' ? '' : "\n" . $after);
        }

        foreach (['package.json', 'package-lock.json'] as $file) {
            $original[$file] = self::readFile($file);
            $manifest        = json_decode($original[$file], false, 512, JSON_THROW_ON_ERROR);
            if (!$manifest instanceof stdClass) {
                throw new RuntimeException('Invalid JSON manifest in ' . $file);
            }
            $rootPackage = $manifest;
            if ($file === 'package-lock.json') {
                $packages    = $manifest->packages ?? null;
                $rootPackage = $packages instanceof stdClass ? ($packages->{''} ?? null) : null;
                if (!$rootPackage instanceof stdClass) {
                    throw new RuntimeException('Missing root package in ' . $file);
                }
            }
            if (($manifest->version ?? null) === $version && ($rootPackage->version ?? null) === $version) {
                continue;
            }
            $manifest->version    = $version;
            $rootPackage->version = $version;
            $updated[$file]       = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        }

        // Validate every input first and restore previous files if a write fails.
        $written = [];
        try {
            foreach ($updated as $file => $text) {
                if ($original[$file] === $text) {
                    continue;
                }
                if ($notes === null) {
                    throw new RuntimeException('Release metadata differs in ' . $file);
                }
                self::replaceFile($file, $text);
                $written[] = $file;
            }
        } catch (Throwable $error) {
            foreach (array_reverse($written) as $file) {
                self::replaceFile($file, $original[$file]);
            }
            throw $error;
        }
        return $bullets;
    }

    /**
     * Publish the already prepared commit and package built by Deploy.
     *
     * @param string $version Release version.
     *
     * @return void
     */
    private static function publish(string $version): void
    {
        if (self::command(['git', 'branch', '--show-current'], true) !== 'main') {
            throw new RuntimeException('Releases must run from main after merging the release pull request.');
        }
        if (self::command(['git', 'status', '--porcelain', '--untracked-files=normal'], true) !== '') {
            throw new RuntimeException('The release requires a clean working tree.');
        }

        $notes = self::metadata($version);
        $head  = self::command(['git', 'rev-parse', 'HEAD'], true);
        $tag   = 'v' . $version;
        $ref   = 'refs/tags/' . $tag;
        self::verifyMain($head);
        $localTag = self::command(['git', 'tag', '--list', $tag], true);
        if ($localTag !== '' && self::command(['git', 'rev-parse', $ref . '^{commit}'], true) !== $head) {
            throw new RuntimeException("Local tag $tag points to another commit.");
        }
        $remoteTag = self::remoteTag($ref);
        if ($remoteTag !== '' && $remoteTag !== $head) {
            throw new RuntimeException("Remote tag $tag points to another commit.");
        }
        self::command(['gh', '--version'], true);

        echo "Running quality checks\n";
        self::command(['composer', 'fullcheck']);
        self::command([PHP_BINARY, 'tools/deploy.php', '--skip-build']);
        $zip = 'tools/tmp/foldsnap-' . $version . '.zip';
        self::command(['unzip', '-tq', $zip]);
        $hash = hash_file('sha256', $zip);
        if ($hash === false || file_put_contents($zip . '.sha256', $hash . '  ' . basename($zip) . "\n") === false) {
            throw new RuntimeException('Cannot write the ZIP checksum.');
        }

        self::verifyMain($head);
        self::command(['git', 'diff', '--quiet', 'HEAD', '--']);
        if ($remoteTag === '') {
            if ($localTag === '') {
                self::command(['git', 'tag', '-a', $tag, $head, '-m', 'Release ' . $version]);
            }
            self::command(['git', 'push', 'origin', $ref]);
        }
        if (self::remoteTag($ref) !== $head) {
            throw new RuntimeException('Remote release tag must match the packaged commit.');
        }
        self::command(
            [
                'gh',
                'release',
                'create',
                $tag,
                $zip,
                $zip . '.sha256',
                '--verify-tag',
                '--title',
                'foldsnap ' . $version,
                '--notes-file',
                '-',
            ],
            input: $notes . "\n"
        );
        self::command(['rm', '-rf', 'tools/tmp/foldsnap']);
    }

    /**
     * Verify that the release commit matches local and remote main.
     *
     * @param string $head Prepared commit.
     *
     * @return void
     */
    private static function verifyMain(string $head): void
    {
        $remote = self::command(['git', 'ls-remote', '--exit-code', 'origin', 'refs/heads/main'], true);
        if ($remote !== $head . "\trefs/heads/main" || self::command(['git', 'rev-parse', 'HEAD'], true) !== $head) {
            throw new RuntimeException('Local main must match origin/main before publishing.');
        }
    }

    /**
     * Resolve annotated and lightweight tags to their commit.
     *
     * @param string $ref Full tag reference.
     *
     * @return string Remote commit, or an empty string when the tag is absent.
     */
    private static function remoteTag(string $ref): string
    {
        $output = self::command(['git', 'ls-remote', '--tags', 'origin', $ref, $ref . '^{}'], true);
        $refs   = [];
        foreach (explode("\n", $output) as $line) {
            if ($line !== '') {
                [
                    $hash,
                    $name,
                ]            = explode("\t", $line, 2);
                $refs[$name] = $hash;
            }
        }
        return $refs[$ref . '^{}'] ?? $refs[$ref] ?? '';
    }

    /**
     * Run a release command and optionally capture its output.
     *
     * @param list<string> $arguments Program and its arguments.
     * @param bool         $capture   Return standard output when needed for a comparison.
     * @param string|null  $input     Optional standard input.
     *
     * @return string Captured output.
     */
    private static function command(array $arguments, bool $capture = false, ?string $input = null): string
    {
        $process = proc_open($arguments, [$input === null ? STDIN : ['pipe', 'r'], $capture ? ['pipe', 'w'] : STDOUT, STDERR], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start ' . $arguments[0]);
        }
        $written = null;
        if ($input !== null) {
            $written = fwrite($pipes[0], $input);
            fclose($pipes[0]);
        }
        $output = '';
        if ($capture) {
            $output = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
        }
        if (proc_close($process) !== 0 || $output === false || ($input !== null && $written !== strlen($input))) {
            throw new RuntimeException('Command failed: ' . implode(' ', array_slice($arguments, 0, 2)));
        }
        return trim($output);
    }

    /**
     * Read a release input file or report a read failure.
     *
     * @param string $file Input file.
     *
     * @return string File contents.
     */
    private static function readFile(string $file): string
    {
        $text = file_get_contents($file);
        if ($text === false) {
            throw new RuntimeException('Cannot read ' . $file);
        }
        return $text;
    }

    /**
     * Replace one validated file atomically, preserving its permissions.
     *
     * @param string $file Target file.
     * @param string $text New contents.
     *
     * @return void
     */
    private static function replaceFile(string $file, string $text): void
    {
        $temp = tempnam(dirname($file), '.release-');
        if ($temp === false) {
            throw new RuntimeException('Cannot stage ' . $file);
        }
        try {
            $mode = fileperms($file);
            if ($mode === false || file_put_contents($temp, $text) !== strlen($text) || !chmod($temp, $mode & 0777) || !rename($temp, $file)) {
                throw new RuntimeException('Cannot update ' . $file);
            }
        } finally {
            if (is_file($temp)) {
                unlink($temp);
            }
        }
    }
}

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

exit(Release::run(array_slice($argv ?? [], 1)));
