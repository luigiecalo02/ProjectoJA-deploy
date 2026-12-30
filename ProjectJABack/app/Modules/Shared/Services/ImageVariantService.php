<?php

namespace App\Modules\Shared\Services;

use Illuminate\Support\Facades\Storage;

/**
 * Crea una copia rápida para pintar la pantalla y otra de mejor calidad
 * para cuando la conexión lo permita. El archivo original se conserva.
 */
final class ImageVariantService
{
    public const FAST = 'fast';

    public const BETTER = 'better';

    public const FAST_EDGE = 720;

    public const FAST_QUALITY = 48;

    public const BETTER_EDGE = 1600;

    public const BETTER_QUALITY = 80;

    /** @var list<string> */
    private const RASTER_EXT = ['jpg', 'jpeg', 'png', 'webp'];

    public function ensure(string $relative): void
    {
        $relative = $this->normalize($relative);
        if ($relative === null || $this->isVariantPath($relative) || ! $this->isRasterPath($relative)) {
            return;
        }
        if (! Storage::disk('public')->exists($relative)) {
            return;
        }

        $this->writeVariant($relative, self::FAST, self::FAST_EDGE, self::FAST_QUALITY);
        $this->writeVariant($relative, self::BETTER, self::BETTER_EDGE, self::BETTER_QUALITY);
    }

    public function resolveServePath(string $relative, ?string $quality): string
    {
        $relative = $this->normalize($relative) ?? $relative;
        if ($this->isVariantPath($relative) || ! $this->isRasterPath($relative)) {
            return $relative;
        }

        $wanted = $quality === self::FAST ? self::FAST : self::BETTER;
        $this->ensure($relative);
        $variant = $this->variantRelative($relative, $wanted);

        return Storage::disk('public')->exists($variant) ? $variant : $relative;
    }

    public function generateExisting(): array
    {
        $created = 0;
        $skipped = 0;
        foreach (Storage::disk('public')->allFiles() as $path) {
            $path = str_replace('\\', '/', $path);
            if ($this->isVariantPath($path) || ! $this->isRasterPath($path)) {
                $skipped++;
                continue;
            }
            $beforeFast = Storage::disk('public')->exists($this->variantRelative($path, self::FAST));
            $beforeBetter = Storage::disk('public')->exists($this->variantRelative($path, self::BETTER));
            $this->ensure($path);
            $afterFast = Storage::disk('public')->exists($this->variantRelative($path, self::FAST));
            $afterBetter = Storage::disk('public')->exists($this->variantRelative($path, self::BETTER));
            if ((! $beforeFast && $afterFast) || (! $beforeBetter && $afterBetter)) {
                $created++;
            } else {
                $skipped++;
            }
        }

        return ['created' => $created, 'skipped' => $skipped];
    }

    public function variantRelative(string $relative, string $quality): string
    {
        return $relative.'.'.$quality.'.webp';
    }

    public function isVariantPath(string $relative): bool
    {
        return str_ends_with($relative, '.'.self::FAST.'.webp')
            || str_ends_with($relative, '.'.self::BETTER.'.webp');
    }

    private function writeVariant(string $relative, string $quality, int $maxEdge, int $qualityValue): void
    {
        $target = $this->variantRelative($relative, $quality);
        if (Storage::disk('public')->exists($target)) {
            return;
        }
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagewebp')) {
            return;
        }

        $absolute = Storage::disk('public')->path($relative);
        $raw = is_file($absolute) ? file_get_contents($absolute) : false;
        $source = $raw !== false ? @imagecreatefromstring($raw) : false;
        if ($source === false) {
            return;
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1, $maxEdge / max($width, $height, 1));
        $nextWidth = max(1, (int) round($width * $scale));
        $nextHeight = max(1, (int) round($height * $scale));
        $canvas = imagecreatetruecolor($nextWidth, $nextHeight);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        imagefilledrectangle($canvas, 0, 0, $nextWidth, $nextHeight, $transparent);
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $nextWidth, $nextHeight, $width, $height);
        imagedestroy($source);

        Storage::disk('public')->makeDirectory(dirname($target));
        imagewebp($canvas, Storage::disk('public')->path($target), $qualityValue);
        imagedestroy($canvas);
    }

    private function isRasterPath(string $relative): bool
    {
        $ext = strtolower(pathinfo($relative, PATHINFO_EXTENSION));

        return in_array($ext, self::RASTER_EXT, true);
    }

    private function normalize(?string $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        $normalized = ltrim(str_replace('\\', '/', $value), '/');
        if ($normalized === '' || str_contains($normalized, '..')) {
            return null;
        }

        return $normalized;
    }
}
