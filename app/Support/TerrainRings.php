<?php

namespace App\Support;

/**
 * The contour rings of a sandbox wait, for pages served without the React bundle. The same maths as `ringPath` in
 * resources/js/lib/contour.ts and resources/js/components/terrain/terrainRings.ts, so the rings match the app's.
 */
final class TerrainRings
{
    public const CENTER = 70;

    private const POINTS_PER_RING = 140;

    /** @return list<array{d: string, width: float, opacity: float}> */
    public static function terrain(int $count = 26): array
    {
        return array_map(fn (int $index): array => [
            'd' => self::ringPath(52 + $index * 22, 1.25, 0.8),
            'width' => $index % 5 === 4 ? 1.6 : 0.9,
            'opacity' => round(0.42 - $index * 0.012, 3),
        ], range(0, $count - 1));
    }

    /** @return list<string> */
    public static function steps(int $count): array
    {
        return $count < 1 ? [] : array_map(fn (int $index): string => self::ringPath(14 + $index * 12, 1.1, 0.95), range(0, $count - 1));
    }

    public static function ringPath(float $radius, float $scaleX, float $scaleY, int $hills = 2, float $rough = 1.2): string
    {
        $path = '';

        for ($index = 0; $index < self::POINTS_PER_RING; $index++) {
            $angle = $index / self::POINTS_PER_RING * M_PI * 2;
            $wobble = 1 + $rough * (0.07 * sin($hills * $angle + 1.3) + 0.045 * sin(($hills + 2) * $angle + 0.4) + 0.03 * sin(max(2, $hills - 1) * $angle + $radius * 0.006));
            $x = self::CENTER + $radius * $scaleX * $wobble * cos($angle);
            $y = self::CENTER + $radius * $scaleY * $wobble * sin($angle);
            $path .= sprintf('%s%.1f %.1f', $index === 0 ? 'M' : 'L', $x, $y);
        }

        return $path . 'Z';
    }
}
