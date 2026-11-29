<?php

/**
 * Tests for Sanitize utility class
 *
 * @package FoldSnap\Tests\Unit\Utils
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Unit\Utils;

use FoldSnap\Utils\Sanitize;
use PHPUnit\Framework\TestCase;

class SanitizeTests extends TestCase
{
    /**
     * Test str removes control characters
     *
     * @return void
     */
    public function test_string_control_characters(): void
    {
        $input    = "hello\x00\x01\x02\x03world";
        $expected = 'helloworld';

        $this->assertSame($expected, Sanitize::str($input));
    }

    /**
     * Test str preserves newlines by default
     *
     * @return void
     */
    public function test_default_newlines(): void
    {
        $input = "line1\nline2\rline3";

        $this->assertSame($input, Sanitize::str($input));
    }

    /**
     * Test str strips newlines with flag
     *
     * @return void
     */
    public function test_stripped_newlines(): void
    {
        $input    = "line1\nline2\rline3\r\n";
        $expected = 'line1line2line3';

        $this->assertSame($expected, Sanitize::str($input, Sanitize::STRIP_NEWLINES));
    }

    /**
     * Test str strips all whitespace with flag
     *
     * @return void
     */
    public function test_stripped_whitespace(): void
    {
        $input    = "hello world\ttab\nnew";
        $expected = 'helloworldtabnew';

        $this->assertSame($expected, Sanitize::str($input, Sanitize::STRIP_WHITESPACE));
    }

    /**
     * Test str trims with flag
     *
     * @return void
     */
    public function test_trimmed_string(): void
    {
        $input    = '  hello world  ';
        $expected = 'hello world';

        $this->assertSame($expected, Sanitize::str($input, Sanitize::STRIP_TRIM));
    }

    /**
     * Test str trim also strips newlines
     *
     * @return void
     */
    public function test_trimmed_newlines(): void
    {
        $input    = "\n  hello\nworld  \n";
        $expected = 'helloworld';

        $this->assertSame($expected, Sanitize::str($input, Sanitize::STRIP_TRIM));
    }

    /**
     * Test str html escape with flag
     *
     * @return void
     */
    public function test_escaped_html(): void
    {
        $input    = '<script>alert("xss")</script>';
        $expected = '&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;';

        $this->assertSame($expected, Sanitize::str($input, Sanitize::STRIP_HTML_ESCAPE));
    }

    /**
     * Test str combined flags
     *
     * @dataProvider combinedFlagsProvider
     *
     * @param int-mask-of<Sanitize::STRIP_*> $flags    Combined sanitization flags.
     * @param string                         $expected Expected sanitized value.
     *
     * @return void
     */
    public function test_combined_string_flags(int $flags, string $expected): void
    {
        $input = "  <b>hello\n world</b>  ";

        $this->assertSame($expected, Sanitize::str($input, $flags));
    }

    /**
     * Provide string inputs and expected results for combined sanitization flags.
     *
     * @return array<string,array{int-mask-of<Sanitize::STRIP_*>,string}>
     */
    public static function combinedFlagsProvider(): array
    {
        return [
            'trim and escape'     => [
                Sanitize::STRIP_TRIM | Sanitize::STRIP_HTML_ESCAPE,
                '&lt;b&gt;hello world&lt;/b&gt;',
            ],
            'newlines and escape' => [
                Sanitize::STRIP_NEWLINES | Sanitize::STRIP_HTML_ESCAPE,
                '  &lt;b&gt;hello world&lt;/b&gt;  ',
            ],
            'whitespace and trim' => [
                Sanitize::STRIP_WHITESPACE | Sanitize::STRIP_TRIM,
                '<b>helloworld</b>',
            ],
            'all flags'           => [
                Sanitize::STRIP_NEWLINES | Sanitize::STRIP_WHITESPACE | Sanitize::STRIP_TRIM | Sanitize::STRIP_HTML_ESCAPE,
                '&lt;b&gt;helloworld&lt;/b&gt;',
            ],
        ];
    }

    /**
     * Test str preserves tab and space without flags
     *
     * @return void
     */
    public function test_default_whitespace(): void
    {
        $input = "hello\tworld test";

        $this->assertSame($input, Sanitize::str($input));
    }

    /**
     * Test str removes delete character
     *
     * @return void
     */
    public function test_delete_character(): void
    {
        $input    = "hello\x7Fworld";
        $expected = 'helloworld';

        $this->assertSame($expected, Sanitize::str($input));
    }

    /**
     * Test str removes c1 control characters
     *
     * @return void
     */
    public function test_c1_controls(): void
    {
        $input    = "hello\xC2\x80\xC2\x9Fworld";
        $expected = 'helloworld';

        $this->assertSame($expected, Sanitize::str($input));
    }

    /**
     * Test str returns empty string for empty input
     *
     * @return void
     */
    public function test_empty_string(): void
    {
        $this->assertSame('', Sanitize::str(''));
    }

    /**
     * Test strictStr keeps only alphanumeric and spaces
     *
     * @return void
     */
    public function test_strict_alphabet(): void
    {
        $input    = 'Hello World 123!@#';
        $expected = 'Hello World 123';

        $this->assertSame($expected, Sanitize::strictStr($input));
    }

    /**
     * Test strictStr with extra accepted chars
     *
     * @return void
     */
    public function test_extra_string_characters(): void
    {
        $input    = 'file-name_v2.txt';
        $expected = 'file-name_v2.txt';

        $this->assertSame($expected, Sanitize::strictStr($input, '-_.'));
    }

    /**
     * Test strictStr removes all special characters
     *
     * @return void
     */
    public function test_strict_special_characters(): void
    {
        $input    = '!@#$%^&*()';
        $expected = '';

        $this->assertSame($expected, Sanitize::strictStr($input));
    }

    /**
     * Test strictStr returns empty for empty input
     *
     * @return void
     */
    public function test_empty_strict_string(): void
    {
        $this->assertSame('', Sanitize::strictStr(''));
    }

    /**
     * Test strictArray sanitizes each element
     *
     * @return void
     */
    public function test_array_sanitization(): void
    {
        $input    = [
            'hello!',
            'world@',
            'test#123',
        ];
        $expected = [
            'hello',
            'world',
            'test123',
        ];

        $this->assertSame($expected, Sanitize::strictArray($input));
    }

    /**
     * Test strictArray with extra accepted chars
     *
     * @return void
     */
    public function test_extra_array_characters(): void
    {
        $input    = [
            'file-1.txt',
            'dir/path',
        ];
        $expected = [
            'file-1.txt',
            'dirpath',
        ];

        $this->assertSame($expected, Sanitize::strictArray($input, '-.'));
    }

    /**
     * Test strictArray flattens nested arrays
     *
     * @return void
     */
    public function test_nested_arrays(): void
    {
        $input    = [
            'key' => [
                'nested!',
                'values@',
            ],
        ];
        $expected = ['key' => 'nestedvalues'];

        $this->assertSame($expected, Sanitize::strictArray($input));
    }

    /**
     * Test strictArray preserves keys
     *
     * @return void
     */
    public function test_array_keys(): void
    {
        $input    = [
            'name' => 'test!',
            'id'   => '123#',
        ];
        $expected = [
            'name' => 'test',
            'id'   => '123',
        ];

        $this->assertSame($expected, Sanitize::strictArray($input));
    }

    /**
     * Test strictArray handles non scalar values
     *
     * @return void
     */
    public function test_non_scalar_elements(): void
    {
        $input    = ['key' => null];
        $expected = ['key' => ''];

        $this->assertSame($expected, Sanitize::strictArray($input));
    }

    /**
     * Test strictArray returns empty for empty input
     *
     * @return void
     */
    public function test_empty_array(): void
    {
        $this->assertSame([], Sanitize::strictArray([]));
    }

    /**
     * Test toInt converts valid integer string
     *
     * @return void
     */
    public function test_integer_string(): void
    {
        $this->assertSame(42, Sanitize::toInt('42'));
    }

    /**
     * Test toInt returns default for non numeric string
     *
     * @return void
     */
    public function test_non_numeric_integer(): void
    {
        $this->assertSame(0, Sanitize::toInt('abc'));
    }

    /**
     * Test toInt returns custom default for invalid input
     *
     * @return void
     */
    public function test_custom_integer_default(): void
    {
        $this->assertSame(-1, Sanitize::toInt('abc', -1));
    }

    /**
     * Test toInt handles negative numbers
     *
     * @return void
     */
    public function test_negative_integer(): void
    {
        $this->assertSame(-5, Sanitize::toInt('-5'));
    }

    /**
     * Test toInt truncates positive float string toward zero
     *
     * @return void
     */
    public function test_positive_decimal(): void
    {
        $this->assertSame(3, Sanitize::toInt('3.14'));
        $this->assertSame(3, Sanitize::toInt('3.99'));
    }

    /**
     * Test toInt truncates negative float string toward zero
     *
     * @return void
     */
    public function test_negative_decimal(): void
    {
        $this->assertSame(-3, Sanitize::toInt('-3.5'));
        $this->assertSame(-3, Sanitize::toInt('-3.99'));
    }

    /**
     * Test toInt returns default for non-numeric string
     *
     * @return void
     */
    public function test_non_scalar_integer(): void
    {
        $this->assertSame(0, Sanitize::toInt([1, 2]));
        $this->assertSame(0, Sanitize::toInt(null));
        $this->assertSame(-1, Sanitize::toInt(null, -1));
    }

    /**
     * Test toInt handles zero
     *
     * @return void
     */
    public function test_zero_integer(): void
    {
        $this->assertSame(0, Sanitize::toInt('0'));
    }

    /**
     * Test toInt returns default for empty string
     *
     * @return void
     */
    public function test_empty_integer(): void
    {
        $this->assertSame(0, Sanitize::toInt(''));
    }

    /**
     * Test toFloat converts valid float string
     *
     * @return void
     */
    public function test_float_string(): void
    {
        $this->assertSame(3.14, Sanitize::toFloat('3.14'));
    }

    /**
     * Test toFloat converts integer string
     *
     * @return void
     */
    public function test_integer_as_float(): void
    {
        $this->assertSame(42.0, Sanitize::toFloat('42'));
    }

    /**
     * Test toFloat returns default for non numeric string
     *
     * @return void
     */
    public function test_non_numeric_float(): void
    {
        $this->assertSame(0.0, Sanitize::toFloat('abc'));
    }

    /**
     * Test toFloat returns custom default for invalid input
     *
     * @return void
     */
    public function test_custom_float_default(): void
    {
        $this->assertSame(-1.5, Sanitize::toFloat('abc', -1.5));
    }

    /**
     * Test toFloat handles negative numbers
     *
     * @return void
     */
    public function test_negative_float(): void
    {
        $this->assertSame(-2.5, Sanitize::toFloat('-2.5'));
    }

    /**
     * Test toFloat returns default for empty string
     *
     * @return void
     */
    public function test_empty_float(): void
    {
        $this->assertSame(0.0, Sanitize::toFloat(''));
    }

    /**
     * Test toFloat returns default for non-scalar input
     *
     * @return void
     */
    public function test_non_scalar_float(): void
    {
        $this->assertSame(0.0, Sanitize::toFloat([1.0, 2.0]));
        $this->assertSame(0.0, Sanitize::toFloat(null));
    }

    /**
     * Test toBool returns true for true values
     *
     * @return void
     */
    public function test_true_values(): void
    {
        $this->assertTrue(Sanitize::toBool('true'));
        $this->assertTrue(Sanitize::toBool('1'));
        $this->assertTrue(Sanitize::toBool('yes'));
        $this->assertTrue(Sanitize::toBool('on'));
    }

    /**
     * Test toBool returns false for false values
     *
     * @return void
     */
    public function test_false_values(): void
    {
        $this->assertFalse(Sanitize::toBool('false'));
        $this->assertFalse(Sanitize::toBool('0'));
        $this->assertFalse(Sanitize::toBool('no'));
        $this->assertFalse(Sanitize::toBool('off'));
    }

    /**
     * Test toBool returns false for arbitrary strings
     *
     * @return void
     */
    public function test_unrecognized_boolean(): void
    {
        $this->assertFalse(Sanitize::toBool('hello'));
        $this->assertFalse(Sanitize::toBool(''));
    }
}
