<?php

/**
 * Tests for SanitizeInput utility class
 *
 * @package FoldSnap\Tests\Unit\Utils
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Unit\Utils;

use FoldSnap\Utils\SanitizeInput;
use FoldSnap\Utils\Sanitize;
use WP_UnitTestCase;

class SanitizeInputTests extends WP_UnitTestCase
{
    /** @var string[] */
    private array $serverKeysToClean = [];

    /** @var string[] */
    private array $getKeysToClean = [];

    /** @var string[] */
    private array $postKeysToClean = [];

    /**
     * Tear down test environment
     *
     * @return void
     */
    public function tearDown(): void
    {
        foreach ($this->serverKeysToClean as $key) {
            unset($_SERVER[$key]);
        }

        foreach ($this->getKeysToClean as $key) {
            unset($_GET[$key]);
        }

        foreach ($this->postKeysToClean as $key) {
            unset($_POST[$key]);
        }

        $this->serverKeysToClean = [];
        $this->getKeysToClean    = [];
        $this->postKeysToClean   = [];

        parent::tearDown();
    }

    /**
     * Request fields carry one layer of WordPress slashes, environment values carry none.
     *
     * @return void
     */
    public function test_request_slashes(): void
    {
        $key     = 'foldsnap_test_slashes';
        $value   = "Sam's photos in C:\\photos";
        $slashed = wp_slash($value);

        $_GET[$key]    = $slashed;
        $_POST[$key]   = ['name' => $slashed];
        $_COOKIE[$key] = $slashed;
        $_SERVER[$key] = $slashed;
        $_ENV[$key]    = $value;
        try {
            $this->assertSame($value, SanitizeInput::str(INPUT_GET, $key));
            $this->assertSame($value, SanitizeInput::str(INPUT_POST, [$key, 'name']));
            $this->assertSame($value, SanitizeInput::str(SanitizeInput::INPUT_REQUEST, [$key, 'name']));
            $this->assertSame($value, SanitizeInput::str(INPUT_COOKIE, $key));
            $this->assertSame($value, SanitizeInput::str(INPUT_SERVER, $key));
            $this->assertSame($value, SanitizeInput::str(INPUT_ENV, $key));
        } finally {
            unset($_GET[$key], $_POST[$key], $_COOKIE[$key], $_SERVER[$key], $_ENV[$key]);
        }
    }

    /**
     * Nonce fields use plain-text sanitization after request slashes are removed once.
     *
     * @return void
     */
    public function test_nonce_sanitization(): void
    {
        $key                     = 'foldsnap_test_nonce';
        $this->postKeysToClean[] = $key;
        $_POST[$key]             = wp_slash('<b>sample\\token</b>');
        $this->assertSame('sample\\token', SanitizeInput::nonce(INPUT_POST, $key));
        $_POST[$key] = ['unexpected'];
        $this->assertSame('', SanitizeInput::nonce(INPUT_POST, $key));
    }

    /**
     * Test INPUT_REQUEST constant value
     *
     * @return void
     */
    public function test_request_constant(): void
    {
        $this->assertSame(10000, SanitizeInput::INPUT_REQUEST);
    }

    /**
     * Test str returns default when variable not exists
     *
     * @return void
     */
    public function test_missing_string(): void
    {
        $this->assertSame('', SanitizeInput::str(INPUT_GET, 'nonexistent_var_xyz'));
    }

    /**
     * Test str returns custom default when variable not exists
     *
     * @return void
     */
    public function test_custom_string_default(): void
    {
        $this->assertSame('fallback', SanitizeInput::str(INPUT_GET, 'nonexistent_var_xyz', 'fallback'));
    }

    /**
     * Test str reads from SERVER superglobal
     *
     * @return void
     */
    public function test_server_string(): void
    {
        $_SERVER['FOLDSNAP_TEST_STR'] = 'hello world';
        $this->serverKeysToClean[]    = 'FOLDSNAP_TEST_STR';

        $this->assertSame('hello world', SanitizeInput::str(INPUT_SERVER, 'FOLDSNAP_TEST_STR'));
    }

    /**
     * Test str sanitizes control characters from SERVER
     *
     * @return void
     */
    public function test_server_control_characters(): void
    {
        $_SERVER['FOLDSNAP_TEST_CTRL'] = "hello\x00world";
        $this->serverKeysToClean[]     = 'FOLDSNAP_TEST_CTRL';

        $this->assertSame('helloworld', SanitizeInput::str(INPUT_SERVER, 'FOLDSNAP_TEST_CTRL'));
    }

    /**
     * Test str applies flags from SERVER
     *
     * @return void
     */
    public function test_server_string_flags(): void
    {
        $_SERVER['FOLDSNAP_TEST_TRIM'] = '  spaced  ';
        $this->serverKeysToClean[]     = 'FOLDSNAP_TEST_TRIM';

        $this->assertSame('spaced', SanitizeInput::str(INPUT_SERVER, 'FOLDSNAP_TEST_TRIM', '', Sanitize::STRIP_TRIM));
    }

    /**
     * Test str returns default for missing SERVER variable
     *
     * @return void
     */
    public function test_missing_server_string(): void
    {
        $this->assertSame('default', SanitizeInput::str(INPUT_SERVER, 'FOLDSNAP_NONEXISTENT_XYZ', 'default'));
    }

    /**
     * The input sanitizer reads a hexadecimal color from the query string.
     *
     * @return void
     */
    public function test_query_color(): void
    {
        $_GET['color']          = '#AbC';
        $this->getKeysToClean[] = 'color';

        $this->assertSame('#AbC', SanitizeInput::hexColor(INPUT_GET, 'color', '#000'));
    }

    /**
     * The input sanitizer reads a hexadecimal color from a nested form field.
     *
     * @return void
     */
    public function test_nested_post_color(): void
    {
        $_POST['style']          = ['color' => '#12AB34'];
        $this->postKeysToClean[] = 'style';

        $this->assertSame('#12AB34', SanitizeInput::hexColor(SanitizeInput::INPUT_REQUEST, ['style', 'color']));
    }

    /**
     * Missing or invalid colors fall back to the supplied default.
     *
     * @return void
     */
    public function test_color_defaults(): void
    {
        $this->assertSame('', SanitizeInput::hexColor(INPUT_GET, 'color'));
        $this->assertSame('#123', SanitizeInput::hexColor(INPUT_GET, 'color', '#123'));

        $_GET['color']          = 'not-a-color';
        $this->getKeysToClean[] = 'color';
        $this->assertSame('#123', SanitizeInput::hexColor(INPUT_GET, 'color', '#123'));

        $_GET['color'] = ['#abc'];
        $this->assertSame('#123', SanitizeInput::hexColor(INPUT_GET, 'color', '#123'));
    }

    /**
     * Test strictStr returns default when variable not exists
     *
     * @return void
     */
    public function test_missing_strict_string(): void
    {
        $this->assertSame('', SanitizeInput::strictStr(INPUT_GET, 'nonexistent_var_xyz'));
    }

    /**
     * Test strictStr returns custom default when variable not exists
     *
     * @return void
     */
    public function test_custom_strict_default(): void
    {
        $this->assertSame('fallback', SanitizeInput::strictStr(INPUT_GET, 'nonexistent_var_xyz', 'fallback'));
    }

    /**
     * Test strictStr reads from SERVER and strips special chars
     *
     * @return void
     */
    public function test_strict_server_string(): void
    {
        $_SERVER['FOLDSNAP_TEST_STRICT'] = 'hello!@#world';
        $this->serverKeysToClean[]       = 'FOLDSNAP_TEST_STRICT';

        $this->assertSame('helloworld', SanitizeInput::strictStr(INPUT_SERVER, 'FOLDSNAP_TEST_STRICT'));
    }

    /**
     * Test strictStr with extra accepted chars from SERVER
     *
     * @return void
     */
    public function test_extra_server_characters(): void
    {
        $_SERVER['FOLDSNAP_TEST_EXTRA'] = 'file-name_v2.txt';
        $this->serverKeysToClean[]      = 'FOLDSNAP_TEST_EXTRA';

        $this->assertSame('file-name_v2.txt', SanitizeInput::strictStr(INPUT_SERVER, 'FOLDSNAP_TEST_EXTRA', '', '-_.'));
    }

    /**
     * Test strictStr returns default when result is empty after sanitization
     *
     * @return void
     */
    public function test_empty_strict_string(): void
    {
        $_SERVER['FOLDSNAP_TEST_EMPTY'] = '!@#$%';
        $this->serverKeysToClean[]      = 'FOLDSNAP_TEST_EMPTY';

        $this->assertSame('fallback', SanitizeInput::strictStr(INPUT_SERVER, 'FOLDSNAP_TEST_EMPTY', 'fallback'));
    }

    /**
     * Test toInt returns default when variable not exists
     *
     * @return void
     */
    public function test_missing_integer(): void
    {
        $this->assertSame(0, SanitizeInput::toInt(INPUT_GET, 'nonexistent_var_xyz'));
    }

    /**
     * Test toInt returns custom default when variable not exists
     *
     * @return void
     */
    public function test_custom_integer_default(): void
    {
        $this->assertSame(-1, SanitizeInput::toInt(INPUT_GET, 'nonexistent_var_xyz', -1));
    }

    /**
     * Test toInt reads integer from SERVER
     *
     * @return void
     */
    public function test_server_integer(): void
    {
        $_SERVER['FOLDSNAP_TEST_INT'] = '42';
        $this->serverKeysToClean[]    = 'FOLDSNAP_TEST_INT';

        $this->assertSame(42, SanitizeInput::toInt(INPUT_SERVER, 'FOLDSNAP_TEST_INT'));
    }

    /**
     * Test toInt returns default for non numeric SERVER value
     *
     * @return void
     */
    public function test_non_numeric_integer(): void
    {
        $_SERVER['FOLDSNAP_TEST_NAN'] = 'abc';
        $this->serverKeysToClean[]    = 'FOLDSNAP_TEST_NAN';

        $this->assertSame(0, SanitizeInput::toInt(INPUT_SERVER, 'FOLDSNAP_TEST_NAN'));
    }

    /**
     * Test toBool returns default when variable not exists
     *
     * @return void
     */
    public function test_missing_boolean(): void
    {
        $this->assertFalse(SanitizeInput::toBool(INPUT_GET, 'nonexistent_var_xyz'));
    }

    /**
     * Test toBool returns custom default when variable not exists
     *
     * @return void
     */
    public function test_custom_boolean_default(): void
    {
        $this->assertTrue(SanitizeInput::toBool(INPUT_GET, 'nonexistent_var_xyz', true));
    }

    /**
     * Test toBool reads true value from SERVER
     *
     * @return void
     */
    public function test_true_server_flag(): void
    {
        $_SERVER['FOLDSNAP_TEST_BOOL'] = 'true';
        $this->serverKeysToClean[]     = 'FOLDSNAP_TEST_BOOL';

        $this->assertTrue(SanitizeInput::toBool(INPUT_SERVER, 'FOLDSNAP_TEST_BOOL'));
    }

    /**
     * Test toBool reads false value from SERVER
     *
     * @return void
     */
    public function test_false_server_flag(): void
    {
        $_SERVER['FOLDSNAP_TEST_BOOL_F'] = 'false';
        $this->serverKeysToClean[]       = 'FOLDSNAP_TEST_BOOL_F';

        $this->assertFalse(SanitizeInput::toBool(INPUT_SERVER, 'FOLDSNAP_TEST_BOOL_F'));
    }

    /**
     * Test strictArray returns default when variable not exists in GET
     *
     * @return void
     */
    public function test_missing_array(): void
    {
        $this->assertSame([], SanitizeInput::strictArray(INPUT_GET, 'nonexistent_var_xyz'));
    }

    /**
     * Test strictArray returns custom default when variable not exists
     *
     * @return void
     */
    public function test_custom_array_default(): void
    {
        $default = ['fallback'];

        $this->assertSame($default, SanitizeInput::strictArray(INPUT_GET, 'nonexistent_var_xyz', $default));
    }

    /**
     * Test strictArray reads and sanitizes array from GET
     *
     * @return void
     */
    public function test_query_array(): void
    {
        $_GET['foldsnap_test_arr'] = [
            'hello!',
            'world@',
        ];
        $this->getKeysToClean[]    = 'foldsnap_test_arr';

        $this->assertSame(['hello', 'world'], SanitizeInput::strictArray(INPUT_GET, 'foldsnap_test_arr'));
    }

    /**
     * Test strictArray reads from POST
     *
     * @return void
     */
    public function test_post_array(): void
    {
        $_POST['foldsnap_test_arr'] = ['test123'];
        $this->postKeysToClean[]    = 'foldsnap_test_arr';

        $this->assertSame(['test123'], SanitizeInput::strictArray(INPUT_POST, 'foldsnap_test_arr'));
    }

    /**
     * Test strictArray returns default when value is not array
     *
     * @return void
     */
    public function test_non_array_value(): void
    {
        $_GET['foldsnap_test_str'] = 'not_an_array';
        $this->getKeysToClean[]    = 'foldsnap_test_str';

        $this->assertSame([], SanitizeInput::strictArray(INPUT_GET, 'foldsnap_test_str'));
    }

    /**
     * Test strictArray with extra accepted chars
     *
     * @return void
     */
    public function test_extra_array_characters(): void
    {
        $_GET['foldsnap_test_ext'] = [
            'file-1.txt',
            'dir/path',
        ];
        $this->getKeysToClean[]    = 'foldsnap_test_ext';

        $expected = [
            'file-1.txt',
            'dirpath',
        ];

        $this->assertSame($expected, SanitizeInput::strictArray(INPUT_GET, 'foldsnap_test_ext', [], '-.'));
    }

    /**
     * Test strictArray with INPUT_REQUEST reads from GET
     *
     * @return void
     */
    public function test_combined_request_array(): void
    {
        $_GET['foldsnap_test_req'] = ['from get'];
        $this->getKeysToClean[]    = 'foldsnap_test_req';

        $this->assertSame(['from get'], SanitizeInput::strictArray(SanitizeInput::INPUT_REQUEST, 'foldsnap_test_req'));
    }

    /**
     * Test strictArray with INPUT_REQUEST POST overrides GET
     *
     * @return void
     */
    public function test_request_post_precedence(): void
    {
        $_GET['foldsnap_test_ovr']  = ['from get'];
        $_POST['foldsnap_test_ovr'] = ['from post'];
        $this->getKeysToClean[]     = 'foldsnap_test_ovr';
        $this->postKeysToClean[]    = 'foldsnap_test_ovr';

        $result = SanitizeInput::strictArray(SanitizeInput::INPUT_REQUEST, 'foldsnap_test_ovr');

        $this->assertSame(['from post'], $result);
    }

    /**
     * Test toInt reads nested key from POST
     *
     * @return void
     */
    public function test_nested_post_integer(): void
    {
        $_POST['query']          = ['foldsnap_folder_id' => '42'];
        $this->postKeysToClean[] = 'query';

        $this->assertSame(42, SanitizeInput::toInt(INPUT_POST, ['query', 'foldsnap_folder_id']));
    }

    /**
     * Test toInt returns default for missing nested key
     *
     * @return void
     */
    public function test_missing_nested_integer(): void
    {
        $_POST['query']          = ['other_key' => '10'];
        $this->postKeysToClean[] = 'query';

        $this->assertSame(-1, SanitizeInput::toInt(INPUT_POST, ['query', 'foldsnap_folder_id'], -1));
    }

    /**
     * Test toInt returns default when nested parent is not array
     *
     * @return void
     */
    public function test_non_array_parent(): void
    {
        $_POST['query']          = 'not_an_array';
        $this->postKeysToClean[] = 'query';

        $this->assertSame(0, SanitizeInput::toInt(INPUT_POST, ['query', 'foldsnap_folder_id']));
    }

    /**
     * Test toInt reads nested key from INPUT_REQUEST
     *
     * @return void
     */
    public function test_nested_request_integer(): void
    {
        $_POST['query']          = ['folder_id' => '7'];
        $this->postKeysToClean[] = 'query';

        $this->assertSame(7, SanitizeInput::toInt(SanitizeInput::INPUT_REQUEST, ['query', 'folder_id']));
    }

    /**
     * Test str reads nested key from POST
     *
     * @return void
     */
    public function test_nested_post_string(): void
    {
        $_POST['data']           = ['name' => 'hello world'];
        $this->postKeysToClean[] = 'data';

        $this->assertSame('hello world', SanitizeInput::str(INPUT_POST, ['data', 'name']));
    }

    /**
     * Test str returns default for missing nested key
     *
     * @return void
     */
    public function test_missing_nested_string(): void
    {
        $_POST['data']           = ['other' => 'value'];
        $this->postKeysToClean[] = 'data';

        $this->assertSame('fallback', SanitizeInput::str(INPUT_POST, ['data', 'name'], 'fallback'));
    }

    /**
     * Test toBool reads nested key from GET
     *
     * @return void
     */
    public function test_nested_query_boolean(): void
    {
        $_GET['options']        = ['enabled' => '1'];
        $this->getKeysToClean[] = 'options';

        $this->assertTrue(SanitizeInput::toBool(INPUT_GET, ['options', 'enabled']));
    }

    /**
     * Test strictStr reads nested key from POST
     *
     * @return void
     */
    public function test_nested_strict_string(): void
    {
        $_POST['form']           = ['username' => 'JohnDoe123'];
        $this->postKeysToClean[] = 'form';

        $this->assertSame('JohnDoe123', SanitizeInput::strictStr(INPUT_POST, ['form', 'username']));
    }

    /**
     * Test strictArray reads nested key from POST
     *
     * @return void
     */
    public function test_nested_post_array(): void
    {
        $_POST['data']           = [
            'tags' => [
                'alpha',
                'beta!',
            ],
        ];
        $this->postKeysToClean[] = 'data';

        $this->assertSame(['alpha', 'beta'], SanitizeInput::strictArray(INPUT_POST, ['data', 'tags']));
    }

    /**
     * Test deeply nested key access (3 levels)
     *
     * @return void
     */
    public function test_deep_integer(): void
    {
        $_POST['level1']         = ['level2' => ['level3' => '99']];
        $this->postKeysToClean[] = 'level1';

        $this->assertSame(99, SanitizeInput::toInt(INPUT_POST, ['level1', 'level2', 'level3']));
    }
}
