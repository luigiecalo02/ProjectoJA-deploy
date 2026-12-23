<?php

namespace App\Modules\Events\Services;

use App\Models\User;
use App\Modules\Events\Models\Event;

/**
 * Qué información de un subevento puede ver el director de club.
 */
final class EventDirectorInfoVisibility
{
    /** @var list<string> */
    public const KEYS = [
        'puntaje',
        'tipo_evento',
        'categoria',
        'fecha_fin',
        'jueces',
        'supervisores',
    ];

    /**
     * @return array{puntaje: bool, tipo_evento: bool, categoria: bool, fecha_fin: bool, jueces: bool, supervisores: bool}
     */
    public static function defaults(): array
    {
        return [
            'puntaje' => true,
            'tipo_evento' => true,
            'categoria' => true,
            'fecha_fin' => true,
            'jueces' => true,
            'supervisores' => true,
        ];
    }

    /**
     * @return array{puntaje: bool, tipo_evento: bool, categoria: bool, fecha_fin: bool, jueces: bool, supervisores: bool}
     */
    public static function normalize(mixed $value): array
    {
        $defaults = self::defaults();
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }
        if (! is_array($value)) {
            return $defaults;
        }

        $normalized = $defaults;
        foreach (self::KEYS as $key) {
            if (array_key_exists($key, $value)) {
                $normalized[$key] = filter_var($value[$key], FILTER_VALIDATE_BOOLEAN);
            }
        }

        return $normalized;
    }

    public static function shouldRedactFor(?User $actor, Event $event): bool
    {
        if ($actor === null || ! $actor->isClubDirectiva()) {
            return false;
        }

        return ! $actor->can('update', $event);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function redactPayload(array $payload): array
    {
        $visibility = self::normalize($payload['visibilidad_director'] ?? null);
        $payload['visibilidad_director'] = $visibility;

        if (! $visibility['puntaje']) {
            $payload['puntaje_maximo'] = null;
        }
        if (! $visibility['tipo_evento']) {
            $payload['tipo_evento'] = null;
            $payload['tipo_evento_id'] = null;
        }
        if (! $visibility['categoria']) {
            $payload['categoria_subevento'] = null;
            $payload['categoria_subevento_id'] = null;
        }
        if (! $visibility['jueces']) {
            $payload['jueces'] = [];
            $payload['jueces_efectivos'] = [];
            $payload['juez_ids'] = [];
        }
        if (! $visibility['supervisores']) {
            $payload['supervisores'] = [];
            $payload['supervisores_efectivos'] = [];
            $payload['supervisor_ids'] = [];
        }

        if (isset($payload['hijos']) && is_array($payload['hijos'])) {
            $payload['hijos'] = array_map(
                static fn ($hijo) => is_array($hijo) ? self::redactPayload($hijo) : $hijo,
                $payload['hijos'],
            );
        }

        return $payload;
    }
}
