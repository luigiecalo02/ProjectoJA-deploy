<?php

namespace App\Modules\Clubs\Excel;

final class ClubOfficialRosterCatalog
{
    public const TITLE = 'LISTADO OFICIAL DEL CLUB';

    public const HEADER_ROW = 8;

    public const FIRST_DATA_ROW = 9;

    public const EMPTY_ROWS = 25;

    public const COL_INDEX = 'A';

    public const COL_NOMBRE1 = 'B';

    public const COL_NOMBRE2 = 'C';

    public const COL_APELLIDO1 = 'D';

    public const COL_APELLIDO2 = 'E';

    public const COL_TIPO_ID = 'F';

    public const COL_IDENTIFICACION = 'G';

    public const COL_FECHA_NACIMIENTO = 'H';

    public const COL_ROL = 'I';

    public const COL_DISCAPACIDAD = 'J';

    public const COL_TIPO_SANGRE = 'K';

    public const COL_RH = 'L';

    public const COL_INSCRIPCION = 'M';

    public const COL_SEGURO = 'N';

    public const COL_DESCUENTO = 'O';

    public const COL_VALOR_INSCRIPCION = 'P';

    public const COL_VALOR_SEGURO = 'Q';

    public const COL_TOTAL = 'R';

    public const LAST_COL = 'R';

    public const COL_PERSONA_ID = 'S';

    public const ORIGIN_SHEET = 'Origen';

    public const SIN_DESCUENTO = 'Sin descuento';

    /** @var list<string> */
    public const HEADERS = [
        '#',
        'Primer nombre',
        'Segundo nombre',
        'Primer apellido',
        'Segundo apellido',
        'Tipo identificación',
        'Identificación',
        'Fecha de nacimiento',
        'Rol',
        'Discapacidad',
        'Tipo de sangre',
        'Rh',
        'Inscripción',
        'Seguro',
        'Descuento',
        'Valor inscripción',
        'Valor seguro',
        'Total',
    ];

    /** @var list<string> */
    public const TIPOS_IDENTIFICACION = ['CC', 'TI', 'CE', 'PA', 'RC', 'NIT'];

    /** @var list<string> */
    public const ROLES = ['Integrante', 'Director', 'Subdirector', 'Secretario', 'Tesorero', 'Economía'];

    /** @var list<string> */
    public const SI_NO = ['SI', 'NO'];

    /** @var list<string> */
    public const TIPOS_SANGRE = ['O', 'A', 'B', 'AB'];

    /** @var list<string> */
    public const RH = ['+', '-'];

    /**
     * @return array<string, string>
     */
    public static function columnWidths(): array
    {
        return [
            self::COL_INDEX => 9.57,
            self::COL_NOMBRE1 => 10.57,
            self::COL_NOMBRE2 => 16,
            self::COL_APELLIDO1 => 16,
            self::COL_APELLIDO2 => 16,
            self::COL_TIPO_ID => 16,
            self::COL_IDENTIFICACION => 16,
            self::COL_FECHA_NACIMIENTO => 16,
            self::COL_ROL => 14,
            self::COL_DISCAPACIDAD => 14,
            self::COL_TIPO_SANGRE => 14,
            self::COL_RH => 8,
            self::COL_INSCRIPCION => 13,
            self::COL_SEGURO => 12,
            self::COL_DESCUENTO => 22,
            self::COL_VALOR_INSCRIPCION => 16,
            self::COL_VALOR_SEGURO => 14,
            self::COL_TOTAL => 14,
        ];
    }

    /**
     * @param  array{codigo?: string, nombre?: string, porcentaje?: float|int|string}  $descuento
     */
    public static function discountLabel(array $descuento): string
    {
        $nombre = trim((string) ($descuento['nombre'] ?? $descuento['codigo'] ?? ''));
        if ($nombre === '') {
            return self::SIN_DESCUENTO;
        }
        $porcentaje = rtrim(rtrim(number_format((float) ($descuento['porcentaje'] ?? 0), 1, '.', ''), '0'), '.');

        return $nombre.' ('.$porcentaje.'%)';
    }

    /**
     * @param  list<array{codigo?: string, nombre?: string, porcentaje?: float|int|string}>  $descuentos
     */
    public static function defaultDiscountLabel(string $rol, array $descuentos): string
    {
        $codigos = match ($rol) {
            'Director' => ['director'],
            'Subdirector' => ['subdirector'],
            'Secretario' => ['secretario', 'secretaria'],
            'Tesorero' => ['tesorero'],
            'Economía' => ['economia', 'economa'],
            default => [],
        };
        foreach ($descuentos as $descuento) {
            $codigo = self::folded((string) ($descuento['codigo'] ?? ''));
            if ($codigo !== '' && in_array($codigo, $codigos, true)) {
                return self::discountLabel($descuento);
            }
        }
        foreach ($descuentos as $descuento) {
            $nombre = self::folded((string) ($descuento['nombre'] ?? ''));
            foreach ($codigos as $codigo) {
                if ($nombre === $codigo || str_starts_with($nombre, $codigo.' ')) {
                    return self::discountLabel($descuento);
                }
            }
        }

        return self::SIN_DESCUENTO;
    }

    public static function normalizeDescuento(?string $value): ?string
    {
        $normalized = self::folded($value);
        if ($normalized === '' || str_contains($normalized, 'sin descuento')) {
            return null;
        }
        $map = [
            'hermano 4' => 'hermano_4',
            'hermano 3' => 'hermano_3',
            'hermano 2' => 'hermano_2',
            'econom' => 'economia',
            'subdirector' => 'subdirector',
            'director' => 'director',
            'secretar' => 'secretario',
            'tesorer' => 'tesorero',
        ];
        foreach ($map as $needle => $codigo) {
            if (str_contains($normalized, $needle)) {
                return $codigo;
            }
        }

        return null;
    }

    public static function isExplicitNoDiscount(?string $value): bool
    {
        return str_contains(self::folded($value), 'sin descuento');
    }

    public static function normalizeSiNo(?string $value, bool $default = false): bool
    {
        $normalized = self::folded($value);
        if (in_array($normalized, ['si', 'sí', 'yes', '1', 'x', 'true'], true)) {
            return true;
        }
        if (in_array($normalized, ['no', '0', 'false'], true)) {
            return false;
        }

        return $default;
    }

    public static function siNo(bool $value): string
    {
        return $value ? 'SI' : 'NO';
    }

    public static function normalizeTipoIdentificacion(?string $value): string
    {
        $normalized = strtoupper(trim((string) $value));
        $map = [
            'PASAPORTE' => 'PA',
            'PASSPORT' => 'PA',
            'CEDULA' => 'CC',
            'CÉDULA' => 'CC',
            'TARJETA DE IDENTIDAD' => 'TI',
        ];

        $normalized = $map[$normalized] ?? $normalized;

        return in_array($normalized, self::TIPOS_IDENTIFICACION, true) ? $normalized : 'CC';
    }

    public static function normalizeTipoSangre(?string $value): ?string
    {
        $normalized = strtoupper(preg_replace('/[^A-Z]/', '', (string) $value) ?? '');
        $normalized = str_replace(['POSITIVO', 'NEGATIVO', 'POS', 'NEG'], '', $normalized);

        return in_array($normalized, self::TIPOS_SANGRE, true) ? $normalized : null;
    }

    public static function normalizeRh(?string $value): ?string
    {
        $normalized = strtoupper(trim((string) $value));
        if (in_array($normalized, ['+', 'POS', 'POSITIVO', 'POSITIVE'], true)) {
            return '+';
        }
        if (in_array($normalized, ['-', 'NEG', 'NEGATIVO', 'NEGATIVE'], true)) {
            return '-';
        }

        return null;
    }

    /**
     * @return array{cargo: string|null, descuento: string|null}
     */
    public static function normalizeRol(?string $value): array
    {
        $normalized = self::folded($value);
        if ($normalized === '' || str_starts_with($normalized, 'integra') || str_starts_with($normalized, 'miembr')) {
            return ['cargo' => null, 'descuento' => null];
        }
        if (str_contains($normalized, 'subdirect')) {
            return ['cargo' => 'subdirector', 'descuento' => null];
        }
        if (str_starts_with($normalized, 'director')) {
            return ['cargo' => 'director', 'descuento' => null];
        }
        if (str_contains($normalized, 'secret')) {
            return ['cargo' => 'secretario', 'descuento' => null];
        }
        if (str_contains($normalized, 'econom')) {
            return ['cargo' => 'tesorero', 'descuento' => 'economia'];
        }
        if (str_contains($normalized, 'tesor')) {
            return ['cargo' => 'tesorero', 'descuento' => null];
        }

        return ['cargo' => null, 'descuento' => null];
    }

    public static function rolLabel(?string $cargo, ?string $descuento = null): string
    {
        if ($descuento === 'economia' || $descuento === 'economa') {
            return 'Economía';
        }

        return match ($cargo) {
            'director' => 'Director',
            'subdirector' => 'Subdirector',
            'secretario' => 'Secretario',
            'tesorero' => 'Tesorero',
            default => 'Integrante',
        };
    }

    /**
     * @param  list<string>|null  $tipos
     */
    public static function clubTypeLabel(?array $tipos): string
    {
        $map = [
            'aventureros' => 'Aventureros (AV)',
            'conquistadores' => 'Conquistadores (CQ)',
            'guias_mayores' => 'Guías Mayores (GM)',
        ];
        $labels = [];
        foreach ($tipos ?? [] as $tipo) {
            if (isset($map[$tipo])) {
                $labels[] = $map[$tipo];
            }
        }

        return $labels !== [] ? implode(', ', $labels) : '';
    }

    private static function folded(?string $value): string
    {
        $value = mb_strtolower(trim((string) $value));
        $value = strtr($value, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
            'ä' => 'a', 'ë' => 'e', 'ï' => 'i', 'ö' => 'o', 'ü' => 'u',
            '@' => 'o',
        ]);

        return $value;
    }
}
