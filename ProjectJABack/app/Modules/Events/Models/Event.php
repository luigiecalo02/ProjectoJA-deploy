<?php

namespace App\Modules\Events\Models;

use App\Models\User;
use App\Modules\Events\Services\EventVisibilityService;
use App\Modules\Organizations\Models\Organizacion;
use App\Modules\Lugares\Models\Lugar;
use App\Modules\Settings\Models\ClubesGananciaEclesiastica;
use App\Modules\Settings\Models\CuentaBancaria;
use App\Modules\Organizations\Models\TipoOrganizacion;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

class Event extends Model
{
    use SoftDeletes;

    public const ESTADO_BORRADOR = 'borrador';

    public const ESTADO_PUBLICADO = 'publicado';

    public const ESTADO_EN_PROCESO = 'en_proceso';

    public const ESTADO_CERRADO = 'cerrado';

    public const ESTADO_CANCELADO = 'cancelado';

    public const ESTADO_DESHABILITADO = 'deshabilitado';

    public const VISIBILIDAD_PUBLICO = 'publico';

    public const VISIBILIDAD_PRIVADO = 'privado';

    public const VISIBILIDAD_ORGANIZACION = 'organizacion';

    public const PERMISSION_CREATE = 'events.create';

    public const PERMISSION_CREATE_ORGANIZATION = 'events.create_organization';

    public const PERMISSION_REVIEW_ENROLLMENTS = 'events.review_enrollments';

    /** @var list<string> */
    public const NIVELES_CONJUNTO = ['club', 'iglesia', 'distrito', 'zona', 'asociacion'];

    /** @var list<string> */
    public const ROLES_CONJUNTO = ['director', 'subdirector', 'secretario', 'tesorero', 'pastor'];

    public const MAX_EVIDENCIAS_CAP = 20;

    protected $fillable = [
        'evento_padre_id',
        'orden',
        'organizacion_id',
        'tipo_evento_id',
        'ganancia_eclesiastica_id',
        'capital',
        'ganancia_proyeccion',
        'ganancia_proyectada',
        'ganancia_ofrenda',
        'ganancia_diezmo',
        'ganancia_resto',
        'ganancia_participantes',
        'ganancia_club',
        'ganancia_extras',
        'categoria_subevento_id',
        'categoria_ids',
        'criterio_disponible_ids',
        'name',
        'descripcion',
        'reglas',
        'lugar',
        'lugar_id',
        'usar_lotes',
        'usar_cabanas',
        'latitud',
        'longitud',
        'image_url',
        'icono',
        'color',
        'icono_tamano',
        'banner_url',
        'starts_at',
        'ends_at',
        'created_by',
        'is_active',
        'estado',
        'visibilidad',
        'es_en_sitio',
        'es_calificable',
        'tiene_subeventos',
        'puntaje_maximo',
        'puntaje_desde_hijos',
        'puntaje_por_participar',
        'criterios_compartidos',
        'tiempo_estimado_minutos',
        'requiere_puesto_entrega',
        'requiere_tiempo_entrega',
        'criterio_tiempo',
        'modo_captura_tiempo',
        'resultado_esperado',
        'resultado_esperado_etiqueta',
        'mostrar_resultados_participantes',
        'visibilidad_director',
        'participantes_min',
        'participantes_max',
        'permite_inscribir_no_participantes',
        'participantes_genero',
        'participantes_min_m',
        'participantes_max_m',
        'participantes_min_f',
        'participantes_max_f',
        'equipos_org_min',
        'equipos_org_max',
        'es_conjunto',
        'nivel_conjunto',
        'rol_conjunto',
        'maneja_fecha_fin',
        'permite_editar_despues_fin',
        'maneja_penalizaciones',
        'puntos_penalizacion',
        'reglas_penalizacion',
        'premia_puestos',
        'puntos_puesto_1',
        'puntos_puesto_2',
        'puntos_puesto_3',
        'requiere_evidencia',
        'tipos_evidencia',
        'permite_varias_evidencias',
        'max_evidencias',
        'requiere_pago',
        'precio',
        'precio_fuera_tiempo',
        'precio_acompanante',
        'precio_acompanante_fuera_tiempo',
        'precio_acompanante_menor',
        'precio_acompanante_menor_fuera_tiempo',
        'precio_directiva',
        'precio_directiva_fuera_tiempo',
        'descuentos_directiva',
        'fecha_limite_pago',
        'metodo_pago',
        'cuenta_bancaria_id',
        'requiere_seguro',
        'tipo_seguro_id',
        'seguro_valor',
        'seguro_fecha_inicio',
        'seguro_fecha_fin',
        'cupo_minimo',
        'cupo_maximo',
        'cupo_ilimitado',
        'cupo_max_organizacion',
        'cupo_max_club',
        'cupo_max_iglesia',
        'permite_inscripcion_individual',
        'permite_inscripcion_organizacion',
        'permite_inscripcion_club',
        'permite_inscripcion_iglesia',
        'fecha_limite_inscripcion',
        'puntos_inscripcion_a_tiempo',
        'puntos_inscripcion_fuera_tiempo',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'fecha_limite_pago' => 'datetime',
            'fecha_limite_inscripcion' => 'datetime',
            'is_active' => 'boolean',
            'es_en_sitio' => 'boolean',
            'usar_lotes' => 'boolean',
            'usar_cabanas' => 'boolean',
            'es_calificable' => 'boolean',
            'tiene_subeventos' => 'boolean',
            'puntaje_desde_hijos' => 'boolean',
            'puntaje_por_participar' => 'boolean',
            'criterios_compartidos' => 'boolean',
            'requiere_pago' => 'boolean',
            'requiere_seguro' => 'boolean',
            'cupo_ilimitado' => 'boolean',
            'permite_inscripcion_individual' => 'boolean',
            'permite_inscripcion_organizacion' => 'boolean',
            'permite_inscripcion_club' => 'boolean',
            'permite_inscripcion_iglesia' => 'boolean',
            'latitud' => 'decimal:7',
            'longitud' => 'decimal:7',
            'capital' => 'decimal:2',
            'ganancia_proyeccion' => 'decimal:2',
            'ganancia_proyectada' => 'decimal:2',
            'ganancia_ofrenda' => 'decimal:2',
            'ganancia_diezmo' => 'decimal:2',
            'ganancia_resto' => 'decimal:2',
            'ganancia_participantes' => 'decimal:2',
            'ganancia_club' => 'decimal:2',
            'ganancia_extras' => 'decimal:2',
            'puntaje_maximo' => 'decimal:2',
            'puntos_inscripcion_a_tiempo' => 'decimal:2',
            'puntos_inscripcion_fuera_tiempo' => 'decimal:2',
            'tiempo_estimado_minutos' => 'integer',
            'requiere_puesto_entrega' => 'boolean',
            'requiere_tiempo_entrega' => 'boolean',
            'mostrar_resultados_participantes' => 'boolean',
            'visibilidad_director' => 'array',
            'resultado_esperado' => 'integer',
            'participantes_min' => 'integer',
            'participantes_max' => 'integer',
            'permite_inscribir_no_participantes' => 'boolean',
            'participantes_min_m' => 'integer',
            'participantes_max_m' => 'integer',
            'participantes_min_f' => 'integer',
            'participantes_max_f' => 'integer',
            'equipos_org_min' => 'integer',
            'equipos_org_max' => 'integer',
            'es_conjunto' => 'boolean',
            'maneja_fecha_fin' => 'boolean',
            'permite_editar_despues_fin' => 'boolean',
            'maneja_penalizaciones' => 'boolean',
            'puntos_penalizacion' => 'decimal:2',
            'premia_puestos' => 'boolean',
            'puntos_puesto_1' => 'decimal:2',
            'puntos_puesto_2' => 'decimal:2',
            'puntos_puesto_3' => 'decimal:2',
            'requiere_evidencia' => 'boolean',
            'tipos_evidencia' => 'array',
            'permite_varias_evidencias' => 'boolean',
            'max_evidencias' => 'integer',
            'categoria_ids' => 'array',
            'criterio_disponible_ids' => 'array',
            'orden' => 'integer',
            'icono_tamano' => 'integer',
            'precio' => 'decimal:2',
            'precio_fuera_tiempo' => 'decimal:2',
            'precio_acompanante' => 'decimal:2',
            'precio_acompanante_fuera_tiempo' => 'decimal:2',
            'precio_acompanante_menor' => 'decimal:2',
            'precio_acompanante_menor_fuera_tiempo' => 'decimal:2',
            'precio_directiva' => 'decimal:2',
            'precio_directiva_fuera_tiempo' => 'decimal:2',
            'descuentos_directiva' => 'array',
            'seguro_valor' => 'decimal:2',
            'seguro_fecha_inicio' => 'date',
            'seguro_fecha_fin' => 'date',
        ];
    }

    /**
     * Descuentos sugeridos para cargos de directiva sobre la inscripción.
     *
     * @return list<array{codigo: string, nombre: string, porcentaje: float}>
     */
    public static function defaultDescuentosDirectiva(): array
    {
        return [
            ['codigo' => 'director', 'nombre' => 'Director', 'porcentaje' => 100],
            ['codigo' => 'economia', 'nombre' => 'Economía', 'porcentaje' => 50],
            ['codigo' => 'hermano_2', 'nombre' => 'Hermano 2', 'porcentaje' => 25],
            ['codigo' => 'hermano_3', 'nombre' => 'Hermano 3', 'porcentaje' => 33.3],
            ['codigo' => 'hermano_4', 'nombre' => 'Hermano 4', 'porcentaje' => 37],
        ];
    }

    /**
     * Calcula el valor a cobrar de inscripción/directiva aplicando descuento por cargo.
     * Base: precio_directiva si está definido; si no, precio de inscripción.
     */
    public function valorConDescuentoDirectiva(?string $codigoCargo): float
    {
        $fueraDeTiempo = $this->estaFueraDeFechaLimiteInscripcion();
        $base = (float) (
            ($fueraDeTiempo ? $this->precio_directiva_fuera_tiempo : null)
                ?? $this->precio_directiva
                ?? ($fueraDeTiempo ? $this->precio_fuera_tiempo : null)
                ?? $this->precio
                ?? 0
        );

        if (! $codigoCargo) {
            return round($base, 2);
        }

        $porcentaje = 0.0;
        foreach ($this->descuentos_directiva ?? [] as $row) {
            if (! is_array($row)) {
                continue;
            }
            if (($row['codigo'] ?? null) === $codigoCargo) {
                $porcentaje = (float) ($row['porcentaje'] ?? 0);
                break;
            }
        }

        $porcentaje = max(0, min(100, $porcentaje));

        return round($base * (1 - ($porcentaje / 100)), 2);
    }

    public function estaFueraDeFechaLimiteInscripcion(?CarbonInterface $fecha = null): bool
    {
        return $this->fecha_limite_inscripcion !== null
            && ($fecha ?? now())->greaterThan($this->fecha_limite_inscripcion);
    }

    public function locksRosterAfterEnrollmentDeadline(): bool
    {
        if ($this->fecha_limite_inscripcion === null) {
            return false;
        }

        $limite = $this->fecha_limite_inscripcion->copy();
        if ((int) $limite->hour === 0 && (int) $limite->minute === 0 && (int) $limite->second === 0) {
            $limite->setTime(23, 59, 59);
        }

        return now()->greaterThan($limite);
    }

    public function tipoSeguro(): BelongsTo
    {
        return $this->belongsTo(TipoSeguro::class, 'tipo_seguro_id');
    }

    public function productosServicio(): HasMany
    {
        return $this->hasMany(EventoProductoServicio::class, 'evento_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function jueces(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'evento_juez', 'evento_id', 'user_id')
            ->withTimestamps();
    }

    public function supervisores(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'evento_supervisor', 'evento_id', 'user_id')
            ->withTimestamps();
    }

    public function coordinadores(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'evento_coordinador', 'evento_id', 'user_id')
            ->withTimestamps();
    }

    /**
     * Jueces propios del nodo (sin herencia).
     *
     * @return Collection<int, User>
     */
    public function ownJueces()
    {
        return $this->relationLoaded('jueces')
            ? $this->jueces
            : $this->jueces()->get(['users.id', 'users.name', 'users.email']);
    }

    /**
     * Supervisores propios del nodo (sin herencia).
     *
     * @return Collection<int, User>
     */
    public function ownSupervisores()
    {
        return $this->relationLoaded('supervisores')
            ? $this->supervisores
            : $this->supervisores()->get(['users.id', 'users.name', 'users.email']);
    }

    /**
     * Coordinadores propios del nodo (sin herencia).
     *
     * @return Collection<int, User>
     */
    public function ownCoordinadores()
    {
        return $this->relationLoaded('coordinadores')
            ? $this->coordinadores
            : $this->coordinadores()->get(['users.id', 'users.name', 'users.email']);
    }

    /**
     * Si el hijo no tiene jueces propios, hereda los del padre (efectivos).
     *
     * @param  Collection<int, User>|null  $inheritedFromParent
     * @return array{0: Collection<int, User>, 1: bool}
     */
    public function resolveEffectiveJueces($inheritedFromParent = null): array
    {
        $own = $this->ownJueces();
        if ($own->isNotEmpty()) {
            return [$own, false];
        }

        if ($inheritedFromParent !== null) {
            return [$inheritedFromParent, $inheritedFromParent->isNotEmpty()];
        }

        if (! $this->evento_padre_id) {
            return [$own, false];
        }

        $padre = $this->relationLoaded('padre') ? $this->padre : null;
        if (! $padre) {
            $padre = self::query()
                ->with('jueces:id,name,email')
                ->find($this->evento_padre_id);
        }

        if (! $padre) {
            return [$own, false];
        }

        [$effective] = $padre->resolveEffectiveJueces();

        return [$effective, $effective->isNotEmpty()];
    }

    /**
     * Si el hijo no tiene supervisores propios, hereda los del padre (efectivos).
     *
     * @param  Collection<int, User>|null  $inheritedFromParent
     * @return array{0: Collection<int, User>, 1: bool}
     */
    public function resolveEffectiveSupervisores($inheritedFromParent = null): array
    {
        $own = $this->ownSupervisores();
        if ($own->isNotEmpty()) {
            return [$own, false];
        }

        if ($inheritedFromParent !== null) {
            return [$inheritedFromParent, $inheritedFromParent->isNotEmpty()];
        }

        if (! $this->evento_padre_id) {
            return [$own, false];
        }

        $padre = $this->relationLoaded('padre') ? $this->padre : null;
        if (! $padre) {
            $padre = self::query()
                ->with('supervisores:id,name,email')
                ->find($this->evento_padre_id);
        }

        if (! $padre) {
            return [$own, false];
        }

        [$effective] = $padre->resolveEffectiveSupervisores();

        return [$effective, $effective->isNotEmpty()];
    }

    public function padre(): BelongsTo
    {
        return $this->belongsTo(self::class, 'evento_padre_id');
    }

    public function hijos(): HasMany
    {
        return $this->hasMany(self::class, 'evento_padre_id')->orderBy('orden')->orderBy('id');
    }

    public function organizacion(): BelongsTo
    {
        return $this->belongsTo(Organizacion::class, 'organizacion_id');
    }

    public function tipoEvento(): BelongsTo
    {
        return $this->belongsTo(TipoEvento::class, 'tipo_evento_id');
    }

    public function isActividadEconomica(): bool
    {
        $this->loadMissing('tipoEvento');

        return ($this->tipoEvento?->slug ?? '') === TipoEvento::SLUG_ACTIVIDAD_ECONOMICA;
    }

    public function isCampamento(): bool
    {
        $this->loadMissing('tipoEvento');

        return ($this->tipoEvento?->slug ?? '') === TipoEvento::SLUG_CAMPAMENTO;
    }

    public function aceptaInscripcionClub(): bool
    {
        $this->loadMissing('tipoEvento');
        $slug = $this->tipoEvento?->slug ?? '';
        if (in_array($slug, TipoEvento::SLUGS_INSCRIPCION_CLUB, true)) {
            return true;
        }

        return in_array(mb_strtolower($this->tipoEvento?->nombre ?? ''), [
            'campamento',
            'especialidad',
            'investidura',
        ], true);
    }

    public function inscripcionClubAbierta(): bool
    {
        return $this->aceptaInscripcionClub() && $this->estado === self::ESTADO_PUBLICADO;
    }

    public function cuentaBancaria(): BelongsTo
    {
        return $this->belongsTo(CuentaBancaria::class, 'cuenta_bancaria_id');
    }

    public function cuentasBancarias(): BelongsToMany
    {
        return $this->belongsToMany(
            CuentaBancaria::class,
            'evento_cuenta_bancaria',
            'evento_id',
            'cuenta_bancaria_id',
        )->withPivot('orden')->withTimestamps()->orderByPivot('orden');
    }

    /**
     * @return Collection<int, CuentaBancaria>
     */
    public function resolvedCuentasBancarias(): Collection
    {
        $this->loadMissing([
            'cuentasBancarias.qrFile',
            'cuentasBancarias.logoFile',
            'cuentaBancaria.qrFile',
            'cuentaBancaria.logoFile',
        ]);
        if ($this->cuentasBancarias->isNotEmpty()) {
            return $this->cuentasBancarias;
        }

        return collect($this->cuentaBancaria ? [$this->cuentaBancaria] : []);
    }

    public function gananciaEclesiastica(): BelongsTo
    {
        return $this->belongsTo(ClubesGananciaEclesiastica::class, 'ganancia_eclesiastica_id');
    }

    public function catalogLugar(): BelongsTo
    {
        return $this->belongsTo(Lugar::class, 'lugar_id');
    }

    public function categoriaSubevento(): BelongsTo
    {
        return $this->belongsTo(CategoriaSubevento::class, 'categoria_subevento_id');
    }

    public function organizaciones(): BelongsToMany
    {
        return $this->belongsToMany(
            Organizacion::class,
            'evento_organizacion',
            'evento_id',
            'organizacion_id'
        )->withTimestamps();
    }

    public function tiposOrganizacion(): BelongsToMany
    {
        return $this->belongsToMany(
            TipoOrganizacion::class,
            'evento_tipo_organizacion',
            'evento_id',
            'tipo_organizacion_id'
        )->withTimestamps();
    }

    public function archivos(): HasMany
    {
        return $this->hasMany(EventoArchivo::class, 'evento_id');
    }

    public function inscripciones(): HasMany
    {
        return $this->hasMany(EventoInscripcion::class, 'evento_id');
    }

    public function calificaciones(): HasMany
    {
        return $this->hasMany(EventoCalificacion::class, 'evento_id');
    }

    public function evidencias(): HasMany
    {
        return $this->hasMany(EventoEvidencia::class, 'evento_id');
    }

    public function criterios(): BelongsToMany
    {
        return $this->belongsToMany(
            CriterioEvaluacion::class,
            'evento_criterio',
            'evento_id',
            'criterio_evaluacion_id'
        )->withPivot(['id', 'puntos', 'orden', 'juez_id'])
            ->withTimestamps()
            ->orderByPivot('orden');
    }

    public function eventoCriterios(): HasMany
    {
        return $this->hasMany(EventoCriterio::class, 'evento_id')->orderBy('orden');
    }

    public function usesSharedCriteria(): bool
    {
        return $this->criterios_compartidos !== false;
    }

    public function isLive(): bool
    {
        return in_array($this->estado, [self::ESTADO_PUBLICADO, self::ESTADO_EN_PROCESO], true);
    }

    public function isHiddenFromParticipants(): bool
    {
        return $this->estado === self::ESTADO_DESHABILITADO;
    }

    public function isPreparationLockedForParticipants(): bool
    {
        return $this->estado === self::ESTADO_BORRADOR;
    }

    public function clubCanAccessParticipation(): bool
    {
        return ! $this->isHiddenFromParticipants() && ! $this->isPreparationLockedForParticipants();
    }

    public function cuentaUnidadesEntregadas(): bool
    {
        return in_array($this->estado, [self::ESTADO_EN_PROCESO, self::ESTADO_CERRADO], true);
    }

    public function locksDirectorModifications(): bool
    {
        return in_array($this->estado, [
            self::ESTADO_EN_PROCESO,
            self::ESTADO_CERRADO,
            self::ESTADO_CANCELADO,
        ], true);
    }

    public function isClosedOrCancelled(): bool
    {
        return in_array($this->estado, [self::ESTADO_CERRADO, self::ESTADO_CANCELADO], true);
    }

    /**
     * La evidencia se rige por el plazo (y cancelación), no por en_proceso ni cerrado con tiempo restante.
     */
    public function locksDirectorEvidence(): bool
    {
        return $this->estado === self::ESTADO_CANCELADO || $this->locksDirectorAfterDeadline();
    }

    /**
     * Cierra edición/adjuntos del director al vencer ends_at, salvo que se permita explícitamente.
     */
    public function locksDirectorAfterDeadline(): bool
    {
        if ($this->permite_editar_despues_fin) {
            return false;
        }

        $end = $this->evidenceDeadlineAt();
        if ($end === null) {
            return false;
        }

        return $this->wallClockNow() > $end->format('Y-m-d H:i:s');
    }

    private function wallClockNow(): string
    {
        return now((string) config('app.display_timezone', 'America/Bogota'))->format('Y-m-d H:i:s');
    }

    public function evidenceDeadlineAt(): ?\Illuminate\Support\Carbon
    {
        if (! $this->maneja_fecha_fin || ! $this->ends_at) {
            return null;
        }

        $end = $this->ends_at->copy();
        if ((int) $end->hour === 0 && (int) $end->minute === 0 && (int) $end->second === 0) {
            $end->setTime(23, 59, 59);
        }

        return $end;
    }

    public function participationBasePoints(): float
    {
        if (! $this->puntaje_por_participar || $this->puntaje_maximo === null) {
            return 0.0;
        }

        return (float) $this->puntaje_maximo;
    }

    public function configuredLatePenaltyPoints(): float
    {
        if (! $this->permite_editar_despues_fin || ! $this->maneja_penalizaciones) {
            return 0.0;
        }

        return max(0.0, (float) ($this->puntos_penalizacion ?? 0));
    }

    public function lateSubmissionPenaltyPoints(?\Illuminate\Support\Carbon $submittedAt): float
    {
        $base = $this->participationBasePoints();
        $configured = $this->configuredLatePenaltyPoints();
        $deadline = $this->evidenceDeadlineAt();
        if ($base <= 0 || $configured <= 0 || $deadline === null || $submittedAt === null) {
            return 0.0;
        }
        if ($submittedAt->lessThanOrEqualTo($deadline)) {
            return 0.0;
        }

        return min($configured, $base);
    }

    public function timeRankingMode(): ?string
    {
        if (! $this->requiere_tiempo_entrega) {
            return null;
        }

        return in_array($this->criterio_tiempo, ['menor', 'mayor'], true)
            ? $this->criterio_tiempo
            : null;
    }

    public function timeCaptureMode(): string
    {
        if (! $this->requiere_tiempo_entrega) {
            return 'digitar';
        }

        return $this->modo_captura_tiempo === 'cronometro' ? 'cronometro' : 'digitar';
    }

    public function awardsPlacementBonuses(): bool
    {
        return (bool) $this->premia_puestos
            && (
                (float) ($this->puntos_puesto_1 ?? 0) > 0
                || (float) ($this->puntos_puesto_2 ?? 0) > 0
                || (float) ($this->puntos_puesto_3 ?? 0) > 0
            );
    }

    public function placementBonusMax(): float
    {
        if (! $this->premia_puestos) {
            return 0.0;
        }

        return max(
            (float) ($this->puntos_puesto_1 ?? 0),
            (float) ($this->puntos_puesto_2 ?? 0),
            (float) ($this->puntos_puesto_3 ?? 0),
        );
    }

    public function isVisibleTo(User $user): bool
    {
        return app(EventVisibilityService::class)->isVisibleTo($this, $user);
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return app(EventVisibilityService::class)->applyVisibleScope($query, $user);
    }

    /**
     * @return list<int>
     */
    public function intIdList(string $attribute): array
    {
        return self::normalizeIntIdList($this->getAttribute($attribute));
    }

    /**
     * @return list<int>
     */
    public static function normalizeIntIdList(mixed $value): array
    {
        return array_values(array_map('intval', self::normalizeJsonArray($value)));
    }

    public function evidenceLimit(): int
    {
        if (! $this->permite_varias_evidencias) {
            return 1;
        }

        $max = (int) ($this->max_evidencias ?: 2);

        return max(2, min(self::MAX_EVIDENCIAS_CAP, $max));
    }

    /**
     * @return list<mixed>
     */
    public static function normalizeJsonArray(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        if (is_array($value)) {
            return array_values($value);
        }

        if (! is_string($value)) {
            return [];
        }

        $decoded = json_decode($value, true);
        if (is_array($decoded)) {
            return array_values($decoded);
        }

        if (is_string($decoded)) {
            $again = json_decode($decoded, true);
            if (is_array($again)) {
                return array_values($again);
            }
        }

        return [];
    }

    public static function mixtoQuotasExceedTotalMax(
        mixed $totalMax,
        mixed $minM,
        mixed $maxM,
        mixed $minF,
        mixed $maxF,
    ): bool {
        if ($totalMax === null || $totalMax === '') {
            return false;
        }

        $cap = (int) $totalMax;
        if (((int) ($minM ?? 0) + (int) ($minF ?? 0)) > $cap) {
            return true;
        }
        if ($maxM !== null && $maxM !== '' && (int) $maxM > $cap) {
            return true;
        }

        return $maxF !== null && $maxF !== '' && (int) $maxF > $cap;
    }

    /**
     * @param  list<int>  $eventIds
     * @return array<int, int>
     */
    public static function inscritosCounts(array $eventIds): array
    {
        $ids = self::normalizeIds($eventIds);
        if ($ids === []) {
            return [];
        }

        $rows = EventoInscripcionPersona::query()
            ->selectRaw('evento_inscripcion.evento_id as evento_id, COUNT(*) as total')
            ->join('evento_inscripcion', 'evento_inscripcion.id', '=', 'evento_inscripcion_persona.inscripcion_id')
            ->whereIn('evento_inscripcion.evento_id', $ids)
            ->whereNotIn('evento_inscripcion.estado', [
                EventoInscripcion::ESTADO_NO_APROBADA,
                EventoInscripcion::ESTADO_BORRADOR,
            ])
            ->where('evento_inscripcion_persona.estado', '!=', EventoInscripcionPersona::ESTADO_CANCELADA)
            ->groupBy('evento_inscripcion.evento_id')
            ->pluck('total', 'evento_id');

        return self::fillCounts($ids, $rows);
    }

    /**
     * @param  list<int>  $eventIds
     * @return array<int, int>
     */
    public static function participantesCounts(array $eventIds): array
    {
        $ids = self::normalizeIds($eventIds);
        if ($ids === []) {
            return [];
        }

        $rows = EventoParticipacion::query()
            ->whereIn('evento_id', $ids)
            ->where('participa', true)
            ->selectRaw('evento_id, COUNT(*) as total')
            ->groupBy('evento_id')
            ->pluck('total', 'evento_id');

        return self::fillCounts($ids, $rows);
    }

    /**
     * Clubes con inscripción distinta de borrador o no aprobada.
     *
     * @param  list<int>  $eventIds
     * @return array<int, int>
     */
    public static function clubesInscritosCounts(array $eventIds): array
    {
        $ids = self::normalizeIds($eventIds);
        if ($ids === []) {
            return [];
        }

        $rows = EventoInscripcion::query()
            ->whereIn('evento_id', $ids)
            ->where('tipo', EventoInscripcion::TIPO_CLUB)
            ->whereNotNull('organizacion_id')
            ->whereNotIn('estado', [
                EventoInscripcion::ESTADO_NO_APROBADA,
                EventoInscripcion::ESTADO_BORRADOR,
            ])
            ->selectRaw('evento_id, COUNT(DISTINCT organizacion_id) as total')
            ->groupBy('evento_id')
            ->pluck('total', 'evento_id');

        return self::fillCounts($ids, $rows);
    }

    /**
     * @param  list<int>  $eventIds
     * @return array<int, int>
     */
    public static function asistentesCounts(array $eventIds): array
    {
        $ids = self::normalizeIds($eventIds);
        if ($ids === []) {
            return [];
        }

        $rows = EventoAsistencia::query()
            ->whereIn('evento_id', $ids)
            ->whereIn('estado', EventoAsistencia::ESTADOS_ASISTIO)
            ->selectRaw('evento_id, COUNT(*) as total')
            ->groupBy('evento_id')
            ->pluck('total', 'evento_id');

        return self::fillCounts($ids, $rows);
    }

    /**
     * @param  list<int>  $eventIds
     * @return list<int>
     */
    private static function normalizeIds(array $eventIds): array
    {
        return array_values(array_unique(array_map('intval', $eventIds)));
    }

    /**
     * @param  list<int>  $ids
     * @param  \Illuminate\Support\Collection<int|string, mixed>  $rows
     * @return array<int, int>
     */
    private static function fillCounts(array $ids, $rows): array
    {
        $counts = [];
        foreach ($ids as $id) {
            $counts[$id] = (int) ($rows[$id] ?? $rows[(string) $id] ?? 0);
        }

        return $counts;
    }
}
