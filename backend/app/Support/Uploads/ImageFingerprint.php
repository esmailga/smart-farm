<?php

namespace App\Support\Uploads;

use GdImage;

/**
 * Recognises the same picture after it was saved again or made smaller, which changes every
 * byte. The fingerprint finds look-alikes quickly; same() then compares the pictures closely,
 * because two receipts from one bank app look alike and differ only in their numbers.
 */
final class ImageFingerprint
{
    private const SIDE = 16;

    /** Most of the 256 bits that may differ between two copies. */
    public const MAX_DISTANCE = 16;

    /** Pictures are compared as grids this wide and high. */
    private const GRID = 200;

    /** Largest brightness difference (of 255) in one cell between two copies. */
    private const MAX_CELL_DIFFERENCE = 45;

    private const MAX_MEAN_DIFFERENCE = 2.5;

    /** 256 bits: whether each part of the picture is brighter than the part to its right. */
    public static function of(string $bytes): ?string
    {
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            return null;
        }
        $grid = self::brightness($image, self::SIDE + 1, self::SIDE);
        $bits = '';
        for ($y = 0; $y < self::SIDE; $y++) {
            for ($x = 0; $x < self::SIDE; $x++) {
                $at = $y * (self::SIDE + 1) + $x;
                $bits .= $grid[$at] > $grid[$at + 1] ? '1' : '0';
            }
        }

        return $bits;
    }

    public static function same(string $first, string $second): bool
    {
        $a = @imagecreatefromstring($first);
        $b = @imagecreatefromstring($second);
        if ($a === false || $b === false || abs(imagesx($a) / imagesy($a) - imagesx($b) / imagesy($b)) > 0.02) {
            return false;
        }
        [$total, $largest] = self::difference($a, $b);

        return $largest <= self::MAX_CELL_DIFFERENCE && $total <= self::MAX_MEAN_DIFFERENCE;
    }

    /** @return array{0: float, 1: float} mean and largest difference between the cells */
    public static function difference(GdImage $a, GdImage $b): array
    {
        $first = self::brightness($a, self::GRID, self::GRID);
        $second = self::brightness($b, self::GRID, self::GRID);
        $differences = array_map(fn (float $x, float $y) => abs($x - $y), $first, $second);

        return [array_sum($differences) / count($differences), max($differences)];
    }

    /** @return list<float> average brightness of each cell, row by row, on white where see-through */
    private static function brightness(GdImage $image, int $columns, int $rows): array
    {
        $small = imagecreatetruecolor($columns, $rows);
        imagefill($small, 0, 0, 0xFFFFFF);
        imagecopyresampled($small, $image, 0, 0, 0, 0, $columns, $rows, imagesx($image), imagesy($image));
        $values = [];
        for ($y = 0; $y < $rows; $y++) {
            for ($x = 0; $x < $columns; $x++) {
                $color = imagecolorat($small, $x, $y);
                $values[] = 0.299 * ($color >> 16 & 255) + 0.587 * ($color >> 8 & 255) + 0.114 * ($color & 255);
            }
        }

        return $values;
    }
}
