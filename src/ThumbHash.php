<?php

namespace krbi\ThumbHash;

use InvalidArgumentException;

use function abs;
use function array_map;
use function array_values;
use function chr;
use function cos;
use function count;
use function implode;
use function max;
use function min;
use function round;
use function strlen;
use function unpack;

use const M_PI;

/**
 * Port of https://github.com/evanw/thumbhash.
 *
 * Hashes are binary strings.
 */
final class ThumbHash
{
    private const MAX_SIZE = 100;

    /**
     * Encodes an RGBA image to a ThumbHash.
     *
     * @param int $width Must be <= 100.
     * @param int $height Must be <= 100.
     * @param string $rgba Binary string of `$width * $height * 4` bytes, row by row. RGB must not be premultiplied
     *     by A.
     *
     * @throws InvalidArgumentException if the image doesn't fit in 100x100 or `$rgba` has the wrong length.
     */
    public static function encode(int $width, int $height, string $rgba): string
    {
        $w = $width;
        $h = $height;

        if ($w < 1 || $h < 1 || $w > self::MAX_SIZE || $h > self::MAX_SIZE) {
            throw new InvalidArgumentException("{$w}x{$h} doesn't fit in 100x100");
        }

        if (strlen($rgba) !== $w * $h * 4) {
            throw new InvalidArgumentException("Expected " . $w * $h * 4 . " bytes, got " . strlen($rgba));
        }

        $px = array_values(unpack('C*', $rgba));
        $n = $w * $h;

        // Determine the average color
        $avgR = $avgG = $avgB = $avgA = 0.0;

        for ($i = 0, $j = 0; $i < $n; $i++, $j += 4) {
            $alpha = $px[$j + 3] / 255;
            $avgR += $alpha / 255 * $px[$j];
            $avgG += $alpha / 255 * $px[$j + 1];
            $avgB += $alpha / 255 * $px[$j + 2];
            $avgA += $alpha;
        }

        if ($avgA) {
            $avgR /= $avgA;
            $avgG /= $avgA;
            $avgB /= $avgA;
        }

        $hasAlpha = $avgA < $n;
        $lLimit = $hasAlpha ? 5 : 7; // Use fewer luminance bits if there's alpha
        $lx = max(1, (int)round($lLimit * $w / max($w, $h)));
        $ly = max(1, (int)round($lLimit * $h / max($w, $h)));
        $l = []; // luminance
        $p = []; // yellow - blue
        $q = []; // red - green
        $a = []; // alpha

        // Convert the image from RGBA to LPQA (composite atop the average color)
        for ($i = 0, $j = 0; $i < $n; $i++, $j += 4) {
            $alpha = $px[$j + 3] / 255;
            $r = $avgR * (1 - $alpha) + $alpha / 255 * $px[$j];
            $g = $avgG * (1 - $alpha) + $alpha / 255 * $px[$j + 1];
            $b = $avgB * (1 - $alpha) + $alpha / 255 * $px[$j + 2];
            $l[$i] = ($r + $g + $b) / 3;
            $p[$i] = ($r + $g) / 2 - $b;
            $q[$i] = $r - $g;
            $a[$i] = $alpha;
        }

        [$lDc, $lAc, $lScale] = self::encodeChannel($l, max(3, $lx), max(3, $ly), $w, $h);
        [$pDc, $pAc, $pScale] = self::encodeChannel($p, 3, 3, $w, $h);
        [$qDc, $qAc, $qScale] = self::encodeChannel($q, 3, 3, $w, $h);
        [$aDc, $aAc, $aScale] = $hasAlpha ? self::encodeChannel($a, 5, 5, $w, $h) : [1.0, [], 1.0];

        // Write the constants
        $isLandscape = $w > $h;
        $header24 = (int)round(63 * $lDc)
            | ((int)round(31.5 + 31.5 * $pDc) << 6)
            | ((int)round(31.5 + 31.5 * $qDc) << 12)
            | ((int)round(31 * $lScale) << 18)
            | ($hasAlpha ? 1 << 23 : 0);
        $header16 = ($isLandscape ? $ly : $lx)
            | ((int)round(63 * $pScale) << 3)
            | ((int)round(63 * $qScale) << 9)
            | ($isLandscape ? 1 << 15 : 0);

        $hash = [$header24 & 255, ($header24 >> 8) & 255, $header24 >> 16, $header16 & 255, $header16 >> 8];
        $acStart = $hasAlpha ? 6 : 5;
        $acIndex = 0;

        if ($hasAlpha) {
            $hash[] = (int)round(15 * $aDc) | ((int)round(15 * $aScale) << 4);
        }

        // Write the varying factors
        foreach ($hasAlpha ? [$lAc, $pAc, $qAc, $aAc] : [$lAc, $pAc, $qAc] as $ac) {
            foreach ($ac as $f) {
                $index = $acStart + ($acIndex >> 1);
                $hash[$index] ??= 0;
                $hash[$index] |= (int)round(15 * $f) << (($acIndex++ & 1) << 2);
            }
        }

        return implode('', array_map(chr(...), $hash));
    }

    /**
     * Decodes a ThumbHash to an RGBA image. RGB is not premultiplied by A.
     *
     * @throws InvalidHash if the hash is too short.
     */
    public static function decode(string $hash): Image
    {
        $bytes = self::bytes($hash);

        $header24 = $bytes[0] | ($bytes[1] << 8) | ($bytes[2] << 16);
        $header16 = $bytes[3] | ($bytes[4] << 8);
        $lDc = ($header24 & 63) / 63;
        $pDc = (($header24 >> 6) & 63) / 31.5 - 1;
        $qDc = (($header24 >> 12) & 63) / 31.5 - 1;
        $lScale = (($header24 >> 18) & 31) / 31;
        $hasAlpha = ($header24 >> 23) !== 0;
        $pScale = (($header16 >> 3) & 63) / 63;
        $qScale = (($header16 >> 9) & 63) / 63;
        $isLandscape = ($header16 >> 15) !== 0;
        $lMax = $hasAlpha ? 5 : 7;
        $lx = max(3, $isLandscape ? $lMax : $header16 & 7);
        $ly = max(3, $isLandscape ? $header16 & 7 : $lMax);

        if ($hasAlpha && !isset($bytes[5])) {
            throw new InvalidHash("The hash is too short");
        }

        $aDc = $hasAlpha ? ($bytes[5] & 15) / 15 : 1.0;
        $aScale = $hasAlpha ? ($bytes[5] >> 4) / 15 : 1.0;

        // Read the varying factors (boost saturation by 1.25x to compensate for quantization)
        $acStart = $hasAlpha ? 6 : 5;
        $acIndex = 0;
        $decodeChannel = static function (int $nx, int $ny, float $scale) use ($bytes, $acStart, &$acIndex): array {
            $ac = [];

            for ($cy = 0; $cy < $ny; $cy++) {
                for ($cx = $cy ? 0 : 1; $cx * $ny < $nx * ($ny - $cy); $cx++) {
                    $byte = $bytes[$acStart + ($acIndex >> 1)] ?? throw new InvalidHash("The hash is too short");
                    $ac[] = ((($byte >> (($acIndex++ & 1) << 2)) & 15) / 7.5 - 1) * $scale;
                }
            }

            return $ac;
        };

        $lAc = $decodeChannel($lx, $ly, $lScale);
        $pAc = $decodeChannel(3, 3, $pScale * 1.25);
        $qAc = $decodeChannel(3, 3, $qScale * 1.25);
        $aAc = $hasAlpha ? $decodeChannel(5, 5, $aScale) : [];

        // Decode using the DCT into RGB
        $ratio = self::ratio($bytes);
        $w = (int)round($ratio > 1 ? 32 : 32 * $ratio);
        $h = (int)round($ratio > 1 ? 32 / $ratio : 32);
        $out = [];
        $fx = [];
        $fy = [];
        $nx = max($lx, $hasAlpha ? 5 : 3);
        $ny = max($ly, $hasAlpha ? 5 : 3);

        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $l = $lDc;
                $p = $pDc;
                $q = $qDc;
                $a = $aDc;

                // Precompute the coefficients
                for ($cx = 0; $cx < $nx; $cx++) {
                    $fx[$cx] = cos(M_PI / $w * ($x + 0.5) * $cx);
                }

                for ($cy = 0; $cy < $ny; $cy++) {
                    $fy[$cy] = cos(M_PI / $h * ($y + 0.5) * $cy);
                }

                // Decode L
                for ($cy = 0, $j = 0; $cy < $ly; $cy++) {
                    $fy2 = $fy[$cy] * 2;

                    for ($cx = $cy ? 0 : 1; $cx * $ly < $lx * ($ly - $cy); $cx++, $j++) {
                        $l += $lAc[$j] * $fx[$cx] * $fy2;
                    }
                }

                // Decode P and Q
                for ($cy = 0, $j = 0; $cy < 3; $cy++) {
                    $fy2 = $fy[$cy] * 2;

                    for ($cx = $cy ? 0 : 1; $cx < 3 - $cy; $cx++, $j++) {
                        $f = $fx[$cx] * $fy2;
                        $p += $pAc[$j] * $f;
                        $q += $qAc[$j] * $f;
                    }
                }

                // Decode A
                if ($hasAlpha) {
                    for ($cy = 0, $j = 0; $cy < 5; $cy++) {
                        $fy2 = $fy[$cy] * 2;

                        for ($cx = $cy ? 0 : 1; $cx < 5 - $cy; $cx++, $j++) {
                            $a += $aAc[$j] * $fx[$cx] * $fy2;
                        }
                    }
                }

                // Convert to RGB
                $b = $l - 2 / 3 * $p;
                $r = (3 * $l - $b + $q) / 2;
                $g = $r - $q;
                $out[] = chr(self::toByte($r));
                $out[] = chr(self::toByte($g));
                $out[] = chr(self::toByte($b));
                $out[] = chr(self::toByte($a));
            }
        }

        return new Image($w, $h, implode('', $out));
    }

    /**
     * Extracts the average color from a ThumbHash. Each value ranges from 0 to 1. RGB is not premultiplied by A.
     *
     * @return array{ r: float, g: float, b: float, a: float }
     *
     * @throws InvalidHash if the hash is too short.
     */
    public static function averageColor(string $hash): array
    {
        $bytes = self::bytes($hash);

        $header = $bytes[0] | ($bytes[1] << 8) | ($bytes[2] << 16);
        $l = ($header & 63) / 63;
        $p = (($header >> 6) & 63) / 31.5 - 1;
        $q = (($header >> 12) & 63) / 31.5 - 1;
        $hasAlpha = ($header >> 23) !== 0;

        if ($hasAlpha && !isset($bytes[5])) {
            throw new InvalidHash("The hash is too short");
        }

        $a = $hasAlpha ? ($bytes[5] & 15) / 15 : 1.0;
        $b = $l - 2 / 3 * $p;
        $r = (3 * $l - $b + $q) / 2;
        $g = $r - $q;

        return [
            'r' => max(0.0, min(1.0, $r)),
            'g' => max(0.0, min(1.0, $g)),
            'b' => max(0.0, min(1.0, $b)),
            'a' => $a,
        ];
    }

    /**
     * Extracts the approximate aspect ratio (width / height) of the original image.
     *
     * @throws InvalidHash if the hash is too short.
     */
    public static function aspectRatio(string $hash): float
    {
        return self::ratio(self::bytes($hash));
    }

    /**
     * @param list<int> $bytes
     */
    private static function ratio(array $bytes): float
    {
        $hasAlpha = ($bytes[2] & 0x80) !== 0;
        $lMax = $hasAlpha ? 5 : 7;
        $lMin = $bytes[3] & 7;
        $isLandscape = ($bytes[4] & 0x80) !== 0;
        $lx = $isLandscape ? $lMax : $lMin;
        $ly = $isLandscape ? $lMin : $lMax;

        return $lx / $ly;
    }

    /**
     * @param list<float> $channel
     *
     * @return array{ float, list<float>, float } DC, normalized AC terms, and scale.
     */
    private static function encodeChannel(array $channel, int $nx, int $ny, int $w, int $h): array
    {
        $dc = 0.0;
        $ac = [];
        $scale = 0.0;
        $fx = [];

        for ($cy = 0; $cy < $ny; $cy++) {
            for ($cx = 0; $cx * $ny < $nx * ($ny - $cy); $cx++) {
                $f = 0.0;

                for ($x = 0; $x < $w; $x++) {
                    $fx[$x] = cos(M_PI / $w * $cx * ($x + 0.5));
                }

                for ($y = 0; $y < $h; $y++) {
                    $fy = cos(M_PI / $h * $cy * ($y + 0.5));

                    for ($x = 0; $x < $w; $x++) {
                        $f += $channel[$x + $y * $w] * $fx[$x] * $fy;
                    }
                }

                $f /= $w * $h;

                if ($cx || $cy) {
                    $ac[] = $f;
                    $scale = max($scale, abs($f));
                } else {
                    $dc = $f;
                }
            }
        }

        if ($scale) {
            foreach ($ac as $i => $f) {
                $ac[$i] = 0.5 + 0.5 / $scale * $f;
            }
        }

        return [$dc, $ac, $scale];
    }

    /**
     * @return list<int>
     *
     * @throws InvalidHash if the hash is too short.
     */
    private static function bytes(string $hash): array
    {
        if (strlen($hash) < 5) {
            throw new InvalidHash("The hash is too short: expected at least 5 bytes, got " . strlen($hash));
        }

        return array_values(unpack('C*', $hash));
    }

    private static function toByte(float $value): int
    {
        return (int)(255 * max(0.0, min(1.0, $value)));
    }
}
