<?php

namespace App\Modules\Settings\Models;

use App\Models\User;
use App\Modules\Auth\Services\ClubesTenantAccess;
use App\Modules\Organizations\Models\Organizacion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;

class AppSetting extends Model
{
    public const SINGLETON_ID = 1;

    public const ASSET_LOGIN_HERO = 'login_hero';

    public const ASSET_LOGIN_LOGOS = 'login_logos';

    public const ASSET_PATTERN_LIGHT = 'pattern_light';

    public const ASSET_PATTERN_DARK = 'pattern_dark';

    public const ASSET_COLUMNS = [
        self::ASSET_LOGIN_HERO => 'login_hero_path',
        self::ASSET_LOGIN_LOGOS => 'login_logos_path',
        self::ASSET_PATTERN_LIGHT => 'pattern_light_path',
        self::ASSET_PATTERN_DARK => 'pattern_dark_path',
    ];

    public const LOADER_KEYS = [
        'neutral',
        'aventureros',
        'conquistadores',
        'guias_mayores',
    ];

    public const CLUBES_ASSET_LOGO = 'logo';

    public const CLUBES_ASSET_BACKGROUND = 'background';

    public const CLUBES_ASSET_BANNER = 'banner';

    public const CLUBES_ASSET_BACKGROUND_NIGHT = 'background_night';

    public const CLUBES_ASSET_BACKGROUND_DAY = 'background_day';

    public const CLUBES_ASSET_KEYS = [
        self::CLUBES_ASSET_LOGO,
        self::CLUBES_ASSET_BACKGROUND,
        self::CLUBES_ASSET_BANNER,
        self::CLUBES_ASSET_BACKGROUND_NIGHT,
        self::CLUBES_ASSET_BACKGROUND_DAY,
    ];

    public const LOGO_ANIMATIONS = ['float', 'pulse', 'spin', 'bounce', 'none'];

    public const RING_ANIMATIONS = ['spin', 'pulse', 'none'];

    public const LOADER_SPEEDS = ['slow', 'normal', 'fast'];

    public const HERO_FIT_KEY = '_login_hero_fit';

    public const HERO_COPY_KEY = '_login_hero_copy';

    public const HERO_ICONS = [
        'pi pi-users',
        'pi pi-shield',
        'pi pi-heart',
        'pi pi-flag',
        'pi pi-star',
        'pi pi-book',
        'pi pi-globe',
        'pi pi-home',
        'pi pi-map',
        'pi pi-compass',
        'pi pi-building',
        'pi pi-calendar',
        'pi pi-check-circle',
        'pi pi-sun',
        'pi pi-bolt',
        'pi pi-comments',
        'pi pi-verified',
        'pi pi-trophy',
        'pi pi-sparkles',
        'pi pi-sitemap',
    ];

    protected $fillable = [
        'organizacion_id',
        'login_hero_path',
        'login_logos_path',
        'pattern_light_path',
        'pattern_dark_path',
        'loader_presets',
        'mail',
        'public_form',
        'clubes',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'loader_presets' => 'array',
            'mail' => 'array',
            'public_form' => 'array',
            'clubes' => 'array',
        ];
    }

    /**
     * @return array{x: float, y: float, zoom: float}
     */
    public static function defaultHeroFit(): array
    {
        return [
            'x' => 50.0,
            'y' => 50.0,
            'zoom' => 1.0,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $fit
     * @return array{x: float, y: float, zoom: float}
     */
    public static function normalizeHeroFit(?array $fit): array
    {
        $defaults = self::defaultHeroFit();

        return [
            'x' => max(0.0, min(100.0, (float) ($fit['x'] ?? $defaults['x']))),
            'y' => max(0.0, min(100.0, (float) ($fit['y'] ?? $defaults['y']))),
            'zoom' => max(1.0, min(2.5, (float) ($fit['zoom'] ?? $defaults['zoom']))),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaultHeroVariant(string $device = 'desktop'): array
    {
        $isMobile = $device === 'mobile';

        return [
            'line1' => 'Unidos para',
            'line2' => 'Servir y Salvar',
            'subtitle' => 'Plataforma oficial para la gestión de clubes de Conquistadores, Aventureros y Jóvenes Adventistas.',
            'features' => [
                self::defaultHeroFeature(0, $device),
                self::defaultHeroFeature(1, $device),
                self::defaultHeroFeature(2, $device),
            ],
            'fit' => self::defaultHeroFit(),
            'copyX' => $isMobile ? 5.0 : 6.0,
            'copyY' => $isMobile ? 34.0 : 18.0,
            'copySize' => 1.0,
            'featuresX' => $isMobile ? 4.0 : 5.0,
            'featuresY' => $isMobile ? 62.0 : 78.0,
            'featuresSize' => 1.0,
        ];
    }

    /**
     * @return array{desktop: array<string, mixed>, mobile: array<string, mixed>}
     */
    public static function defaultHeroCopy(): array
    {
        return [
            'desktop' => self::defaultHeroVariant('desktop'),
            'mobile' => self::defaultHeroVariant('mobile'),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $copy
     * @return array{desktop: array<string, mixed>, mobile: array<string, mixed>}
     */
    public static function normalizeHeroCopy(?array $copy): array
    {
        return [
            'desktop' => self::normalizeHeroVariant(is_array($copy['desktop'] ?? null) ? $copy['desktop'] : null, 'desktop'),
            'mobile' => self::normalizeHeroVariant(is_array($copy['mobile'] ?? null) ? $copy['mobile'] : null, 'mobile'),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $variant
     * @return array<string, mixed>
     */
    public static function normalizeHeroVariant(?array $variant, string $device = 'desktop'): array
    {
        $defaults = self::defaultHeroVariant($device);
        $features = is_array($variant['features'] ?? null) ? $variant['features'] : [];
        $featuresX = max(0.0, min(100.0, (float) ($variant['featuresX'] ?? $defaults['featuresX'])));
        $featuresY = max(0.0, min(100.0, (float) ($variant['featuresY'] ?? $defaults['featuresY'])));
        $featuresSize = max(0.7, min(1.6, (float) ($variant['featuresSize'] ?? $defaults['featuresSize'])));
        $normalizedFeatures = [
            self::normalizeHeroFeature($features[0] ?? null, 0, $device, $featuresX, $featuresY, $featuresSize),
            self::normalizeHeroFeature($features[1] ?? null, 1, $device, $featuresX, $featuresY, $featuresSize),
            self::normalizeHeroFeature($features[2] ?? null, 2, $device, $featuresX, $featuresY, $featuresSize),
        ];

        return [
            'line1' => mb_substr(trim((string) ($variant['line1'] ?? $defaults['line1'])), 0, 80),
            'line2' => mb_substr(trim((string) ($variant['line2'] ?? $defaults['line2'])), 0, 80),
            'subtitle' => mb_substr(trim((string) ($variant['subtitle'] ?? $defaults['subtitle'])), 0, 240),
            'features' => $normalizedFeatures,
            'fit' => self::normalizeHeroFit(is_array($variant['fit'] ?? null) ? $variant['fit'] : null),
            'copyX' => max(0.0, min(100.0, (float) ($variant['copyX'] ?? $defaults['copyX']))),
            'copyY' => max(0.0, min(100.0, (float) ($variant['copyY'] ?? $defaults['copyY']))),
            'copySize' => max(0.7, min(1.8, (float) ($variant['copySize'] ?? $defaults['copySize']))),
            'featuresX' => $normalizedFeatures[0]['x'],
            'featuresY' => $normalizedFeatures[0]['y'],
            'featuresSize' => $normalizedFeatures[0]['size'],
        ];
    }

    /**
     * @return array{icon: string, title: string, desc: string, x: float, y: float, size: float}
     */
    public static function defaultHeroFeature(int $index, string $device = 'desktop'): array
    {
        $copy = [
            [
                'icon' => 'pi pi-users',
                'title' => 'Gestión de Clubes',
                'desc' => 'Organiza y administra tus clubes de forma eficiente.',
            ],
            [
                'icon' => 'pi pi-shield',
                'title' => 'Crecimiento Espiritual',
                'desc' => 'Herramientas para el desarrollo espiritual y personal.',
            ],
            [
                'icon' => 'pi pi-heart',
                'title' => 'Servicio y Amistad',
                'desc' => 'Juntos para hacer la diferencia en nuestra comunidad.',
            ],
        ];
        $item = $copy[$index] ?? $copy[0];
        $layout = self::defaultHeroFeatureLayout($device, $index);

        return [
            ...$item,
            'x' => $layout['x'],
            'y' => $layout['y'],
            'size' => 1.0,
        ];
    }

    /**
     * @return array{x: float, y: float}
     */
    public static function defaultHeroFeatureLayout(string $device, int $index, ?float $groupX = null, ?float $groupY = null): array
    {
        $isMobile = $device === 'mobile';
        $originX = $groupX ?? ($isMobile ? 4.0 : 5.0);
        $originY = $groupY ?? ($isMobile ? 62.0 : 78.0);

        if ($isMobile) {
            return [
                'x' => max(0.0, min(100.0, $originX)),
                'y' => max(0.0, min(100.0, $originY + ($index * 11.0))),
            ];
        }

        return [
            'x' => max(0.0, min(100.0, $originX + ($index * 29.0))),
            'y' => max(0.0, min(100.0, $originY)),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $feature
     * @return array{icon: string, title: string, desc: string, x: float, y: float, size: float}
     */
    public static function normalizeHeroFeature(
        ?array $feature,
        int $index,
        string $device = 'desktop',
        ?float $groupX = null,
        ?float $groupY = null,
        ?float $groupSize = null,
    ): array {
        $defaults = self::defaultHeroFeature($index, $device);
        $layout = self::defaultHeroFeatureLayout($device, $index, $groupX, $groupY);
        $icon = (string) ($feature['icon'] ?? $defaults['icon']);
        if (! in_array($icon, self::HERO_ICONS, true)) {
            $icon = $defaults['icon'];
        }

        $hasX = is_array($feature) && array_key_exists('x', $feature) && is_numeric($feature['x']);
        $hasY = is_array($feature) && array_key_exists('y', $feature) && is_numeric($feature['y']);
        $hasSize = is_array($feature) && array_key_exists('size', $feature) && is_numeric($feature['size']);
        $fallbackSize = $groupSize ?? 1.0;

        return [
            'icon' => $icon,
            'title' => mb_substr(trim((string) ($feature['title'] ?? $defaults['title'])), 0, 60),
            'desc' => mb_substr(trim((string) ($feature['desc'] ?? $defaults['desc'])), 0, 160),
            'x' => max(0.0, min(100.0, (float) ($hasX ? $feature['x'] : $layout['x']))),
            'y' => max(0.0, min(100.0, (float) ($hasY ? $feature['y'] : $layout['y']))),
            'size' => max(0.7, min(1.6, (float) ($hasSize ? $feature['size'] : $fallbackSize))),
        ];
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function organizacion(): BelongsTo
    {
        return $this->belongsTo(Organizacion::class, 'organizacion_id');
    }

    public static function current(?int $organizacionId = null): self
    {
        if (! self::hasOrganizacionColumn()) {
            return static::query()->firstOrCreate(['id' => self::SINGLETON_ID]);
        }

        $organizacionId ??= self::resolveOrganizacionId();

        if ($organizacionId) {
            return static::forOrganizacion($organizacionId);
        }

        return static::platform();
    }

    public static function platform(): self
    {
        if (! self::hasOrganizacionColumn()) {
            return static::query()->firstOrCreate(['id' => self::SINGLETON_ID]);
        }

        $row = static::query()->whereNull('organizacion_id')->first();
        if ($row) {
            return $row;
        }

        $legacy = static::query()->find(self::SINGLETON_ID);
        if ($legacy && $legacy->organizacion_id === null) {
            return $legacy;
        }

        return static::query()->create([
            'organizacion_id' => null,
            'clubes' => self::defaultClubesConfig(),
        ]);
    }

    public static function forOrganizacion(int $organizacionId): self
    {
        $row = static::query()->where('organizacion_id', $organizacionId)->first();
        if ($row) {
            return $row;
        }

        $platform = static::platform();

        try {
            return static::query()->create([
                'organizacion_id' => $organizacionId,
                'login_hero_path' => $platform->login_hero_path,
                'login_logos_path' => $platform->login_logos_path,
                'pattern_light_path' => $platform->pattern_light_path,
                'pattern_dark_path' => $platform->pattern_dark_path,
                'loader_presets' => $platform->loader_presets,
                'public_form' => $platform->public_form,
                'clubes' => self::defaultClubesConfig(),
            ]);
        } catch (QueryException $exception) {
            $row = static::query()->where('organizacion_id', $organizacionId)->first();
            if ($row) {
                return $row;
            }

            throw $exception;
        }
    }

    public static function resolveOrganizacionId(): ?int
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return null;
        }

        return app(ClubesTenantAccess::class)->resolveActorOrganizacionId($user);
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaultClubesConfig(): array
    {
        return [
            'source' => 'clubes',
            'scene_theme' => 'night',
            'kicker' => 'Club de Conquistadores',
            'title' => 'CONQUISTADORES',
            'subtitle' => 'Conectados con la misión',
            'motto' => 'Una misión, un propósito',
            'values' => 'Disciplina · Servicio · Amor',
            'logo_path' => null,
            'background_path' => null,
            'banner_path' => null,
            'background_night_path' => null,
            'background_day_path' => null,
            'color_principal' => null,
            'color_secundario' => null,
            'background_style' => 'cover',
            'background_night_style' => 'cover',
            'background_day_style' => 'cover',
        ];
    }

    /**
     * @param  array<string, mixed>|null  $data
     * @return array<string, mixed>
     */
    public static function normalizeClubesConfig(?array $data): array
    {
        $defaults = self::defaultClubesConfig();

        return [
            'source' => 'clubes',
            'scene_theme' => ($data['scene_theme'] ?? '') === 'day' ? 'day' : 'night',
            'kicker' => mb_substr(trim((string) ($data['kicker'] ?? $defaults['kicker'])), 0, 80),
            'title' => mb_substr(trim((string) ($data['title'] ?? $defaults['title'])), 0, 80),
            'subtitle' => mb_substr(trim((string) ($data['subtitle'] ?? $defaults['subtitle'])), 0, 160),
            'motto' => mb_substr(trim((string) ($data['motto'] ?? $defaults['motto'])), 0, 120),
            'values' => mb_substr(trim((string) ($data['values'] ?? $defaults['values'])), 0, 160),
            'logo_path' => self::normalizeClubesAssetPath($data['logo_path'] ?? null),
            'background_path' => self::normalizeClubesAssetPath($data['background_path'] ?? null),
            'banner_path' => self::normalizeClubesAssetPath($data['banner_path'] ?? null),
            'background_night_path' => self::normalizeClubesAssetPath($data['background_night_path'] ?? null),
            'background_day_path' => self::normalizeClubesAssetPath($data['background_day_path'] ?? null),
            'color_principal' => self::normalizeHexColor($data['color_principal'] ?? null),
            'color_secundario' => self::normalizeHexColor($data['color_secundario'] ?? null),
            'background_style' => self::normalizeBackgroundStyle($data['background_style'] ?? null),
            'background_night_style' => self::normalizeBackgroundStyle($data['background_night_style'] ?? null),
            'background_day_style' => self::normalizeBackgroundStyle($data['background_day_style'] ?? null),
        ];
    }

    public static function normalizeHexColor(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);
        if (preg_match('/^#([0-9a-fA-F]{3})$/', $value, $match) === 1) {
            $digits = $match[1];

            return strtolower('#'.$digits[0].$digits[0].$digits[1].$digits[1].$digits[2].$digits[2]);
        }

        if (preg_match('/^#([0-9a-fA-F]{6})$/', $value) === 1) {
            return strtolower($value);
        }

        return null;
    }

    public static function normalizeBackgroundStyle(mixed $value): string
    {
        $allowed = ['cover', 'contain', 'mosaic', 'stack', 'stretch'];

        return is_string($value) && in_array($value, $allowed, true) ? $value : 'cover';
    }

    public static function isClubesAssetKey(string $key): bool
    {
        return in_array($key, self::CLUBES_ASSET_KEYS, true);
    }

    public static function normalizeClubesAssetPath(mixed $path): ?string
    {
        if (! is_string($path) || trim($path) === '') {
            return null;
        }

        $normalized = str_replace('\\', '/', ltrim($path, '/'));
        if (! str_starts_with($normalized, 'brand/') || str_contains($normalized, '..')) {
            return null;
        }

        return $normalized;
    }

    private static function hasOrganizacionColumn(): bool
    {
        return Schema::hasColumn((new static)->getTable(), 'organizacion_id');
    }

    public static function isAssetKey(string $key): bool
    {
        return array_key_exists($key, self::ASSET_COLUMNS);
    }

    public static function isLoaderKey(string $key): bool
    {
        return in_array($key, self::LOADER_KEYS, true);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function defaultLoaderPresets(): array
    {
        return [
            'conquistadores' => [
                'logo_path' => null,
                'ring_top' => '#ffcc00',
                'ring_right' => '#ed1c24',
                'glow' => '#0b2f6b',
                'label_color' => '#0b2f6b',
                'logo_animation' => 'float',
                'ring_animation' => 'spin',
                'speed' => 'normal',
                'kicker' => 'Club de Conquistadores',
                'title' => 'CONQUISTADORES',
                'subtitle' => 'Conectados con la misión',
                'motto' => 'Una misión, un propósito',
                'values' => 'Disciplina · Servicio · Amor',
            ],
            'aventureros' => [
                'logo_path' => null,
                'ring_top' => '#00aeef',
                'ring_right' => '#0b2f6b',
                'glow' => '#00aeef',
                'label_color' => '#0b2f6b',
                'logo_animation' => 'float',
                'ring_animation' => 'spin',
                'speed' => 'normal',
                'kicker' => 'Club de Aventureros',
                'title' => 'AVENTUREROS',
                'subtitle' => 'Creciendo con Jesús',
                'motto' => 'Porque te amo, te enseño el camino',
                'values' => 'Amor · Servicio · Gratitud',
            ],
            'guias_mayores' => [
                'logo_path' => null,
                'ring_top' => '#f5c518',
                'ring_right' => '#0b2f6b',
                'glow' => '#0b2f6b',
                'label_color' => '#0b2f6b',
                'logo_animation' => 'float',
                'ring_animation' => 'spin',
                'speed' => 'normal',
                'kicker' => 'Guías Mayores',
                'title' => 'GUÍAS MAYORES',
                'subtitle' => 'Liderazgo y servicio',
                'motto' => 'El amor de Cristo nos constriñe',
                'values' => 'Servicio · Liderazgo · Misión',
            ],
            'neutral' => [
                'logo_path' => null,
                'ring_top' => '#0b2f6b',
                'ring_right' => '#f5c518',
                'glow' => '#0b2f6b',
                'label_color' => '#0b2f6b',
                'logo_animation' => 'float',
                'ring_animation' => 'spin',
                'speed' => 'normal',
                'kicker' => 'Clubes',
                'title' => 'CLUBES',
                'subtitle' => 'Conectados con la misión',
                'motto' => 'Una misión, un propósito',
                'values' => 'Disciplina · Servicio · Amor',
            ],
        ];
    }
}
