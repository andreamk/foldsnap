<?php

/**
 * Tests for Sanitize::hexColor() method
 *
 * @package FoldSnap\Tests\Feature\Utils
 */

declare(strict_types=1);

namespace FoldSnap\Tests\Feature\Utils;

use FoldSnap\Utils\Sanitize;
use WP_UnitTestCase;

class SanitizeHexColorTests extends WP_UnitTestCase
{
    /**
     * Test hexColor accepts valid 6-digit hex color
     *
     * @return void
     */
    public function test_hex_color_accepts_six_digit_color(): void
    {
        $this->assertSame('#ff0000', Sanitize::hexColor('#ff0000'));
        $this->assertSame('#00FF00', Sanitize::hexColor('#00FF00'));
        $this->assertSame('#0000ff', Sanitize::hexColor('#0000ff'));
    }

    /**
     * Test hexColor accepts valid 3-digit hex color
     *
     * @return void
     */
    public function test_hex_color_accepts_three_digit_color(): void
    {
        $this->assertSame('#fff', Sanitize::hexColor('#fff'));
        $this->assertSame('#ABC', Sanitize::hexColor('#ABC'));
        $this->assertSame('#abc', Sanitize::hexColor("#abc\n"));
    }

    /**
     * Test hexColor returns its default on a missing hash prefix.
     *
     * @return void
     */
    public function test_hex_color_returns_default_for_missing_hash(): void
    {
        $this->assertSame('', Sanitize::hexColor('ff0000'));
        $this->assertSame('#123', Sanitize::hexColor('ff0000', '#123'));
    }

    /**
     * Invalid input must use the fallback without throwing.
     *
     * @dataProvider invalidColorProvider
     *
     * @param mixed $color Invalid color value.
     *
     * @return void
     */
    public function test_hex_color_returns_default_for_invalid_input(mixed $color): void
    {
        $this->assertSame('', Sanitize::hexColor($color));
        $this->assertSame('#123456', Sanitize::hexColor($color, '#123456'));
    }

    /** @return array<string,array{mixed}> */
    public static function invalidColorProvider(): array
    {
        return [
            'invalid digits'   => ['#gggggg'],
            'empty string'     => [''],
            'arbitrary string' => ['not-a-color'],
            'four digits'      => ['#abcd'],
            'eight digits'     => ['#12345678'],
            'leading space'    => [' #abc'],
            'null'             => [null],
            'array'            => [['#abc']],
            'integer'          => [123],
            'boolean'          => [false],
        ];
    }
}
