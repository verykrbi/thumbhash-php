<?php

namespace tests\krbi\ThumbHash;

use InvalidArgumentException;
use krbi\ThumbHash\InvalidHash;
use krbi\ThumbHash\ThumbHash;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function base64_decode;
use function bin2hex;
use function file_get_contents;
use function json_decode;
use function str_repeat;

use const JSON_THROW_ON_ERROR;

/**
 * The fixtures were generated with the reference JavaScript implementation.
 */
final class ThumbHashTest extends TestCase
{
    /**
     * @return array<string, array{ array<string, mixed> }>
     */
    public static function provideCases(): array
    {
        $cases = json_decode(
            file_get_contents(__DIR__ . '/fixtures/js-reference.json'),
            true,
            flags: JSON_THROW_ON_ERROR
        );

        $provided = [];

        foreach ($cases as $case) {
            $provided[$case['name']] = [ $case ];
        }

        return $provided;
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('provideCases')]
    public function testEncode(array $case): void
    {
        $actual = ThumbHash::encode($case['width'], $case['height'], base64_decode($case['rgba']));

        $this->assertSame($case['hash'], bin2hex($actual));
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('provideCases')]
    public function testDecode(array $case): void
    {
        $actual = ThumbHash::decode(hex2bin($case['hash']));

        $this->assertSame($case['decoded']['width'], $actual->width);
        $this->assertSame($case['decoded']['height'], $actual->height);
        $this->assertSame($case['decoded']['rgba'], base64_encode($actual->rgba));
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('provideCases')]
    public function testAverageColor(array $case): void
    {
        $actual = ThumbHash::averageColor(hex2bin($case['hash']));

        $this->assertEqualsWithDelta($case['average']['r'], $actual['r'], 1e-9);
        $this->assertEqualsWithDelta($case['average']['g'], $actual['g'], 1e-9);
        $this->assertEqualsWithDelta($case['average']['b'], $actual['b'], 1e-9);
        $this->assertEqualsWithDelta($case['average']['a'], $actual['a'], 1e-9);
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('provideCases')]
    public function testAspectRatio(array $case): void
    {
        $actual = ThumbHash::aspectRatio(hex2bin($case['hash']));

        $this->assertEqualsWithDelta($case['ratio'], $actual, 1e-9);
    }

    public function testEncodeRejectsOversizedImage(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ThumbHash::encode(101, 1, str_repeat("\0", 101 * 4));
    }

    public function testEncodeRejectsWrongLength(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ThumbHash::encode(2, 2, str_repeat("\0", 15));
    }

    public function testDecodeRejectsShortHash(): void
    {
        $this->expectException(InvalidHash::class);

        ThumbHash::decode("\0\0\0\0");
    }

    public function testDecodeRejectsTruncatedHash(): void
    {
        $this->expectException(InvalidHash::class);

        ThumbHash::decode("\0\0\0\0\0\0");
    }
}
