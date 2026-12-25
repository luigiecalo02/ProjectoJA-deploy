<?php

namespace App\Modules\Terrains\Support;

final class StructureImageFit
{
    /**
     * @return array{x: float, y: float, zoom: float, rotation: float}
     */
    public static function defaults(): array
    {
        return [
            'x' => 50.0,
            'y' => 50.0,
            'zoom' => 1.0,
            'rotation' => 0.0,
        ];
    }

    /**
     * @return array{x: float, y: float, zoom: float, rotation: float}
     */
    public static function normalize(mixed $fit): array
    {
        $base = self::defaults();
        if (! is_array($fit)) {
            return $base;
        }

        return [
            'x' => self::clamp((float) ($fit['x'] ?? $base['x']), 0, 100),
            'y' => self::clamp((float) ($fit['y'] ?? $base['y']), 0, 100),
            'zoom' => self::clamp((float) ($fit['zoom'] ?? $base['zoom']), 0.5, 4),
            'rotation' => self::clamp((float) ($fit['rotation'] ?? $base['rotation']), -180, 180),
        ];
    }

    private static function clamp(float $value, float $min, float $max): float
    {
        return max($min, min($max, $value));
    }
}
