<?php
declare(strict_types=1);
/**
 * QrCode — draws a QR code as SVG (Bims\Security). Made here because the text
 * holds a secret that must not be sent to an outside service. Byte mode, error
 * correction M, versions 1 to 10 (up to 213 characters). ISO/IEC 18004.
 */

namespace Bims\Security;

use RuntimeException;

final class QrCode
{
    /** version => [error correction codewords per block, data codewords of each block] */
    private const BLOCKS = [
        1 => [10, [16]], 2 => [16, [28]], 3 => [26, [44]], 4 => [18, [32, 32]], 5 => [24, [43, 43]], 6 => [16, [27, 27, 27, 27]], 7 => [18, [31, 31, 31, 31]],
        8 => [22, [38, 38, 39, 39]], 9 => [22, [36, 36, 36, 37, 37]], 10 => [26, [43, 43, 43, 43, 44]],
    ];
    private const ALIGNMENT = [1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30], 6 => [6, 34], 7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50]];

    public static function svg(string $text): string
    {
        $cells = self::matrix($text);
        $size = count($cells) + 8; // four empty cells on each side
        $path = '';
        foreach ($cells as $y => $row) {
            foreach ($row as $x => $dark) {
                $path .= $dark ? 'M' . ($x + 4) . ' ' . ($y + 4) . 'h1v1h-1z' : '';
            }
        }
        return "<svg xmlns=\"http://www.w3.org/2000/svg\" viewBox=\"0 0 $size $size\" role=\"img\" aria-label=\"QR code\" shape-rendering=\"crispEdges\"><rect width=\"$size\" height=\"$size\" fill=\"#fff\"/><path d=\"$path\" fill=\"#000\"/></svg>";
    }

    /** @return list<list<bool>> rows of cells, true = dark */
    public static function matrix(string $text): array
    {
        $version = 0;
        foreach (self::BLOCKS as $candidate => [, $blocks]) {
            if (strlen($text) * 8 + 4 + ($candidate < 10 ? 8 : 16) <= array_sum($blocks) * 8) {
                $version = $candidate;
                break;
            }
        }
        if ($version === 0) {
            throw new RuntimeException('The text is too long for this QR code.');
        }
        $size = $version * 4 + 17;
        $cells = $fixed = array_fill(0, $size, array_fill(0, $size, false));
        self::patterns($version, $size, $cells, $fixed);
        $bits = '';
        foreach (self::codewords($version, $text) as $word) {
            $bits .= str_pad(decbin($word), 8, '0', STR_PAD_LEFT);
        }
        $i = 0;
        for ($right = $size - 1; $right >= 1; $right -= 2) {
            $right = $right === 6 ? 5 : $right;
            for ($step = 0; $step < $size; $step++) {
                foreach ([$right, $right - 1] as $x) {
                    $y = (($right + 1) & 2) === 0 ? $size - 1 - $step : $step;
                    if (!$fixed[$y][$x]) {
                        $cells[$y][$x] = ($bits[$i++] ?? '0') === '1';
                    }
                }
            }
        }
        $best = null;
        $lowest = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; $mask++) {
            $try = $cells;
            foreach ($try as $y => $row) {
                foreach ($row as $x => $dark) {
                    $try[$y][$x] = $fixed[$y][$x] ? $dark : $dark !== self::flips($mask, $x, $y);
                }
            }
            self::format($try, $size, $mask);
            $penalty = self::penalty($try, $size);
            if ($penalty < $lowest) {
                [$best, $lowest] = [$try, $penalty];
            }
        }
        return $best;
    }

    /** @return list<int> data and error correction, in the order they are drawn */
    public static function codewords(int $version, string $text): array
    {
        [$ecCount, $blocks] = self::BLOCKS[$version];
        $capacity = array_sum($blocks);
        $bits = '0100' . str_pad(decbin(strlen($text)), $version < 10 ? 8 : 16, '0', STR_PAD_LEFT);
        foreach (str_split($text) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }
        $bits .= str_repeat('0', min(4, $capacity * 8 - strlen($bits)));
        $bits .= str_repeat('0', (8 - strlen($bits) % 8) % 8);
        $data = array_map('bindec', str_split($bits, 8));
        for ($pad = 0; count($data) < $capacity; $pad++) {
            $data[] = $pad % 2 === 0 ? 0xEC : 0x11;
        }
        $parts = $corrections = [];
        foreach ($blocks as $length) {
            $parts[] = $part = array_splice($data, 0, $length);
            $corrections[] = self::correction($part, $ecCount);
        }
        $out = [];
        foreach ([[$parts, max($blocks)], [$corrections, $ecCount]] as [$set, $longest]) {
            for ($i = 0; $i < $longest; $i++) {
                foreach ($set as $part) {
                    if (isset($part[$i])) {
                        $out[] = $part[$i];
                    }
                }
            }
        }
        return $out;
    }

    /** Reed-Solomon. @param list<int> $data @return list<int> */
    public static function correction(array $data, int $count): array
    {
        $divisor = array_fill(0, $count, 0);
        $divisor[$count - 1] = 1;
        $root = 1;
        for ($i = 0; $i < $count; $i++) {
            for ($j = 0; $j < $count; $j++) {
                $divisor[$j] = self::multiply($divisor[$j], $root) ^ ($divisor[$j + 1] ?? 0);
            }
            $root = self::multiply($root, 2);
        }
        $rest = array_fill(0, $count, 0);
        foreach ($data as $byte) {
            $factor = $byte ^ array_shift($rest);
            $rest[] = 0;
            foreach ($divisor as $i => $value) {
                $rest[$i] ^= self::multiply($value, $factor);
            }
        }
        return $rest;
    }

    private static function multiply(int $a, int $b): int
    {
        $out = 0;
        for ($i = 7; $i >= 0; $i--) {
            $out = ($out << 1) ^ (($out >> 7) * 0x11D);
            $out ^= (($b >> $i) & 1) * $a;
        }
        return $out;
    }

    /** Finders, timing, alignment and version; also reserves the format cells. */
    private static function patterns(int $version, int $size, array &$cells, array &$fixed): void
    {
        $set = static function (int $x, int $y, bool $dark) use ($size, &$cells, &$fixed): void {
            if ($x >= 0 && $y >= 0 && $x < $size && $y < $size) {
                $cells[$y][$x] = $dark;
                $fixed[$y][$x] = true;
            }
        };
        for ($i = 0; $i < $size; $i++) {
            $set(6, $i, $i % 2 === 0);
            $set($i, 6, $i % 2 === 0);
        }
        foreach ([[3, 3], [$size - 4, 3], [3, $size - 4]] as [$cx, $cy]) {
            for ($dy = -4; $dy <= 4; $dy++) {
                for ($dx = -4; $dx <= 4; $dx++) {
                    $distance = max(abs($dx), abs($dy));
                    $set($cx + $dx, $cy + $dy, $distance !== 2 && $distance !== 4);
                }
            }
        }
        $centers = self::ALIGNMENT[$version];
        $last = count($centers) - 1;
        foreach ($centers as $i => $cx) {
            foreach ($centers as $j => $cy) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $last) || ($i === $last && $j === 0)) {
                    continue;
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $set($cx + $dx, $cy + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }
        for ($i = 0; $i < 9; $i++) { // format cells; drawn after masking
            foreach ([[8, $i], [$i, 8]] as [$x, $y]) {
                if (!$fixed[$y][$x]) {
                    $set($x, $y, false);
                }
            }
            if ($i < 8) {
                $set($size - 1 - $i, 8, false);
                $set(8, $size - 1 - $i, false);
            }
        }
        if ($version >= 7) {
            $rest = $version;
            for ($i = 0; $i < 12; $i++) {
                $rest = ($rest << 1) ^ (($rest >> 11) * 0x1F25);
            }
            $value = $version << 12 | $rest;
            for ($i = 0; $i < 18; $i++) {
                $dark = (($value >> $i) & 1) === 1;
                $set($size - 11 + $i % 3, intdiv($i, 3), $dark);
                $set(intdiv($i, 3), $size - 11 + $i % 3, $dark);
            }
        }
    }

    /** Error correction level M and the mask, twice. */
    private static function format(array &$cells, int $size, int $mask): void
    {
        $rest = $mask;
        for ($i = 0; $i < 10; $i++) {
            $rest = ($rest << 1) ^ (($rest >> 9) * 0x537);
        }
        $value = ($mask << 10 | $rest) ^ 0x5412;
        $bit = static fn (int $i): bool => (($value >> $i) & 1) === 1;
        for ($i = 0; $i <= 5; $i++) {
            $cells[$i][8] = $bit($i);
        }
        $cells[7][8] = $bit(6);
        $cells[8][8] = $bit(7);
        $cells[8][7] = $bit(8);
        for ($i = 9; $i < 15; $i++) {
            $cells[8][14 - $i] = $bit($i);
        }
        for ($i = 0; $i < 8; $i++) {
            $cells[8][$size - 1 - $i] = $bit($i);
        }
        for ($i = 8; $i < 15; $i++) {
            $cells[$size - 15 + $i][8] = $bit($i);
        }
        $cells[$size - 8][8] = true;
    }

    private static function flips(int $mask, int $x, int $y): bool
    {
        return 0 === match ($mask) {
            0 => ($x + $y) % 2,
            1 => $y % 2,
            2 => $x % 3,
            3 => ($x + $y) % 3,
            4 => (intdiv($x, 3) + intdiv($y, 2)) % 2,
            5 => $x * $y % 2 + $x * $y % 3,
            6 => ($x * $y % 2 + $x * $y % 3) % 2,
            7 => (($x + $y) % 2 + $x * $y % 3) % 2,
        };
    }

    /** Lower is easier to scan. */
    private static function penalty(array $cells, int $size): int
    {
        $lines = [];
        $dark = $score = 0;
        for ($i = 0; $i < $size; $i++) {
            $row = $column = '';
            for ($j = 0; $j < $size; $j++) {
                $row .= $cells[$i][$j] ? '1' : '0';
                $column .= $cells[$j][$i] ? '1' : '0';
                if ($i > 0 && $j > 0 && $cells[$i][$j] === $cells[$i - 1][$j] && $cells[$i][$j] === $cells[$i][$j - 1] && $cells[$i][$j] === $cells[$i - 1][$j - 1]) {
                    $score += 3;
                }
            }
            array_push($lines, $row, $column);
            $dark += substr_count($row, '1');
        }
        foreach ($lines as $line) {
            preg_match_all('/0{5,}|1{5,}/', $line, $runs);
            foreach ($runs[0] as $run) {
                $score += strlen($run) - 2;
            }
            $score += 40 * (preg_match_all('/(?=00001011101)/', $line) + preg_match_all('/(?=10111010000)/', $line));
        }
        return $score + 10 * (int) floor(abs($dark * 20 - $size * $size * 10) / ($size * $size));
    }
}
