<?php

namespace App\Support;

/**
 * The mountains of resources/js/land as SVG paths, for pages served without the React bundle. The same numbers and the
 * same maths as landShape.ts, in land units: the summit is at 0 0, and up is negative.
 *
 * @phpstan-type Ridge array{base: int, height: int, pace: float, heights: list<int>}
 */
final class LandRidges
{
    public const int WIDTH = 1600;

    /** The lowest line of the land, below every valley. */
    public const int BOTTOM = 90;

    /** Where the mountain of each step stands. */
    private const array CENTERS = [-330, -110, 130, 345];

    private const int POINT_EVERY = 5;

    /** @return list<string> the four ridges from far to near with no step raised, then the front */
    public static function paths(): array
    {
        $land = self::land();
        $paths = [];

        foreach ($land['ridges'] as $index => $ridge) {
            $paths[] = self::path(static fn (int $x): float => $ridge['base'] - self::ridgeTop($ridge, $index, $x, $index > 1 ? 0.34 : 0.14));
        }

        $paths[] = self::path(static fn (int $x): float => 58 * (1 - self::hill($x, 0, 210)) + (self::heightAt($land['front'], $x + 300) - 0.5) * 26 * (1 - self::hill($x, 0, 34)));

        return $paths;
    }

    /** The farthest ridge with the mountain of one step raised. */
    public static function peak(int $step): string
    {
        $ridge = self::land()['ridges'][0];

        return self::path(static fn (int $x): float => $ridge['base'] - self::ridgeTop($ridge, 0, $x, 0.14 + 0.92 * self::hill($x, self::CENTERS[$step], 110)));
    }

    public static function peakCount(): int
    {
        return count(self::CENTERS);
    }

    /** @return array<string, array{sky: list<string>, sun: string, ridges: list<string>, front: string}> by time of day */
    public static function palettes(): array
    {
        return self::land()['palettes'];
    }

    /** @return array<string, int> the hour at which each time of day starts */
    public static function hours(): array
    {
        return self::land()['hours'];
    }

    /** @return array{ridges: list<Ridge>, front: list<int>, hours: array<string, int>, palettes: array<string, array{sky: list<string>, sun: string, ridges: list<string>, front: string}>} */
    private static function land(): array
    {
        static $land = null;

        return $land ??= json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/js/land/land.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param Ridge $ridge */
    private static function ridgeTop(array $ridge, int $index, int $x, float $rise): float
    {
        return self::heightAt($ridge['heights'], $x + $index * 97) ** 1.35 * $ridge['height'] * $rise;
    }

    /** @param list<int> $heights */
    private static function heightAt(array $heights, int $x): float
    {
        $count = count($heights);
        $place = fmod(fmod($x / 2, $count) + $count, $count);
        $index = (int) $place;
        $between = $place - $index;

        return ($heights[$index] * (1 - $between) + $heights[($index + 1) % $count] * $between) / 999;
    }

    private static function hill(int $x, int $center, int $width): float
    {
        return exp(-(($x - $center) ** 2) / $width ** 2);
    }

    /** @param callable(int): float $line */
    private static function path(callable $line): string
    {
        $edge = intdiv(self::WIDTH, 2);
        $points = array_map(static fn (int $x): string => $x . ' ' . (round($line($x), 1) + 0), range(-$edge, $edge, self::POINT_EVERY));

        return 'M' . implode('L', $points) . 'V' . self::BOTTOM . 'H-' . $edge . 'Z';
    }
}
