<?php

/**
 * PHPUnit WordPress test environment installer
 *
 * Reads configuration from tools/phpunit-install-config.json,
 * cleans any previous installation, and runs install-wp-tests.sh
 * to set up WordPress core and the test suite.
 *
 * @package FoldSnap
 */

declare(strict_types=1);

/**
 * Recursively remove a directory and its contents
 *
 * @param string $path Path to remove
 *
 * @return bool True on success
 */
function rrmdir(string $path): bool
{
    if (is_link($path)) {
        return unlink($path);
    }

    if (is_dir($path)) {
        $dh = opendir($path);
        if ($dh === false) {
            return false;
        }
        while (($object = readdir($dh)) !== false) {
            if ($object === '.' || $object === '..') {
                continue;
            }
            rrmdir($path . '/' . $object);
        }
        closedir($dh);
        return @rmdir($path);
    }

    $result = is_writable($path) && unlink($path);
    if (!$result) {
        echo "Cannot remove {$path}\n";
    }
    return $result;
}

echo "\n";

// --keep-cache: reuse WordPress and its test library within the owned test path
// so a restored CI cache survives the install step. Without this flag the
// script always wipes those dirs and re-downloads via SVN, which fails on
// runners that did not install subversion (e.g. on a cache hit).
$arguments = $argv ?? [];
$keepCache = in_array('--keep-cache', array_slice($arguments, 1), true);

$configFile = __DIR__ . '/phpunit-install-config.json';
if (!file_exists($configFile)) {
    echo "Install config file {$configFile} does not exist.\n\n";
    echo "Please create it from phpunit-install-config-sample.json\n";
    exit(1);
}

$json = file_get_contents($configFile);
if ($json === false) {
    echo "Cannot read config file {$configFile}\n";
    exit(1);
}

$config = json_decode($json, true);
if (!is_array($config)) {
    echo "Invalid JSON in config file {$configFile}\n";
    exit(1);
}

$config = array_merge([
    'testPath'   => '',
    'dbHost'     => 'localhost',
    'dbName'     => 'foldsnap_phpunit_tests',
    'dbUser'     => '',
    'dbPassword' => '',
    'wpVersion'  => 'latest',
], $config);

$validatedConfig = [];
foreach ($config as $key => $value) {
    if (!is_string($key) || !is_string($value)) {
        echo "Test configuration must contain string keys and values\n";
        exit(1);
    }
    $validatedConfig[$key] = $value;
}
$config = $validatedConfig;

if (strlen($config['testPath']) === 0) {
    $config['testPath'] = sys_get_temp_dir() . '/foldsnap-phpunit';
}
$config['testPath'] = rtrim($config['testPath'], '\\/');

if (strlen($config['dbUser']) === 0) {
    echo "dbUser cannot be empty\n";
    exit(1);
}

if (strlen($config['dbName']) === 0) {
    echo "dbName cannot be empty\n";
    exit(1);
}

if (!is_dir($config['testPath']) && mkdir($config['testPath'], 0777, true) === false) {
    echo "Cannot create folder {$config['testPath']}\n";
    exit(1);
}

$resolvedPath = realpath($config['testPath']);
if ($resolvedPath === false || $resolvedPath === DIRECTORY_SEPARATOR) {
    echo "Unsafe test environment path\n";
    exit(1);
}
$config['testPath'] = $resolvedPath;
$marker             = $resolvedPath . '/.foldsnap-phpunit-environment';
$markerContents     = "FoldSnap PHPUnit environment\n";
if (is_link($marker) || (file_exists($marker) && (!is_file($marker) || file_get_contents($marker) !== $markerContents))) {
    echo "Invalid test environment ownership marker\n";
    exit(1);
}

// Validate every replacement before removing any previous output.
$removeItems = [
    $config['testPath'] . '/wp-latest.json',
    $config['testPath'] . '/wordpress.tar.gz',
    $config['testPath'] . '/wordpress',
    $config['testPath'] . '/wordpress-tests-lib',
];
foreach ($removeItems as $item) {
    $resolvedItem = realpath($item);
    $source       = dirname(__DIR__);
    if ($resolvedItem !== false && ($resolvedItem === $source || str_starts_with($source . '/', $resolvedItem . '/'))) {
        echo "Test environment overlaps the source repository\n";
        exit(1);
    }
    if ((file_exists($item) || is_link($item)) && !is_file($marker)) {
        echo "Refusing to replace an unowned test environment; select a new dedicated testPath\n";
        exit(1);
    }
}
if (!is_file($marker) && file_put_contents($marker, $markerContents) === false) {
    echo "Cannot mark test environment ownership\n";
    exit(1);
}

if ($keepCache) {
    echo "--keep-cache passed, skipping cleanup of WordPress core and test suite\n";
} else {
    foreach ($removeItems as $item) {
        if (!file_exists($item)) {
            continue;
        }
        echo "REMOVE {$item}\n";
        rrmdir($item);
    }
}

echo "Install test suite on path {$config['testPath']}\n";
echo "Using database {$config['dbName']}\n";

$installArgs = [
    escapeshellarg($config['dbName']),
    escapeshellarg($config['dbUser']),
    escapeshellarg(''),
    escapeshellarg($config['dbHost']),
    escapeshellarg($config['wpVersion']),
];

$command     = 'bash ' . escapeshellarg(__DIR__ . '/install-wp-tests.sh') . ' ' . implode(' ', $installArgs);
$environment = getenv();
if (!is_array($environment)) {
    echo "Cannot read process environment\n";
    exit(1);
}
$environment['TMPDIR']    = $config['testPath'];
$environment['MYSQL_PWD'] = $config['dbPassword'];

$process = proc_open($command, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, null, $environment);
if (!is_resource($process)) {
    echo "Cannot start WordPress test installer\n";
    exit(1);
}
$status = proc_close($process);
exit($status >= 0 ? $status : 1);
