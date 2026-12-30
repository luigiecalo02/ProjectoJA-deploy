<?php

namespace App\Modules\Events\Services;

use App\Models\User;
use App\Modules\Cabanas\Models\EventoCabana;
use App\Modules\Clubs\Models\Club;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\TipoEvento;
use App\Modules\Lugares\Models\Lugar;
use App\Modules\Terrains\Models\EventoTerreno;
use App\Modules\Organizations\Models\Organizacion;
use App\Modules\Organizations\Models\TipoOrganizacion;
use App\Modules\Organizations\Services\OrganizationAccessService;
use App\Modules\Shared\Models\StoredFile;
use App\Modules\Shared\Services\AuditLogger;
use App\Modules\Shared\Services\ImageOptimizer;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class EventService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly OrganizationAccessService $orgAccess,
        private readonly CriterioEvaluacionService $criterioService,
        private readonly ImageOptimizer $imageOptimizer,
        private readonly EventJudgePropagationService $judgePropagation,
    ) {}

    public function list(User $actor, array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = Event::query()->with([
            'organizacion:id,nombre,codigo',
            'tipoEvento:id,nombre,slug,color,icono',
            'categoriaSubevento:id,nombre,slug,color,icono,orden,estado,maneja_puntos,maneja_fecha_inicio,maneja_fecha_fin',
            'organizaciones:id,nombre,codigo',
            'tiposOrganizacion:id,nombre',
            'padre:id,name',
            'jueces:id,name,email',
            'supervisores:id,name,email',
            'coordinadores:id,name,email',
            'criterios:id,nombre,descripcion,estado,orden',
            'cuentaBancaria.qrFile',
            'cuentaBancaria.logoFile',
            'cuentasBancarias.qrFile',
            'cuentasBancarias.logoFile',
            'catalogLugar:id,nombre,descripcion,latitud,longitud,nivel_zoom,estado',
            'archivos.file',
        ])->withCount('hijos');

        $manageAll = $actor->hasPermission('events.create')
            || $actor->hasPermission('events.update')
            || $actor->hasPermission('events.delete');

        $manageParentTree = false;
        if (! empty($filters['evento_padre_id'])) {
            $parentForScope = Event::query()->find((int) $filters['evento_padre_id']);
            $manageParentTree = $parentForScope !== null
                && $this->actorCanManageEventTree($actor, $parentForScope);
        }

        if (! $manageParentTree && (! $manageAll || $this->orgAccess->shouldScopeByOrganization($actor))) {
            if (! $this->orgAccess->bypassesOrganizationScope($actor)) {
                $query->visibleTo($actor);
            }
        }

        $campamentos = $this->isCampamentosListing($actor, $filters);
        if ($campamentos) {
            $filters['q'] = null;
            $filters['estado'] = null;
            $filters['estados'] = [Event::ESTADO_PUBLICADO, Event::ESTADO_EN_PROCESO];
            $filters['fecha'] = null;
            $filters['audiencia'] = null;
            $filters['tipo_slugs'] = [TipoEvento::SLUG_CAMPOREE];
            $filters['tipo_evento_id'] = null;
            $filters['desde'] = null;
            $filters['hasta'] = null;
            $filters['proximos'] = null;
            $filters['is_active'] = null;
        }

        if (! empty($filters['q'])) {
            $q = trim((string) $filters['q']);
            $query->where('name', 'like', "%{$q}%");
        }

        if (array_key_exists('is_active', $filters) && $filters['is_active'] !== null && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }

        $estados = $this->filterTokens($filters['estados'] ?? null);
        if ($estados !== []) {
            $allowed = [
                Event::ESTADO_BORRADOR,
                Event::ESTADO_PUBLICADO,
                Event::ESTADO_EN_PROCESO,
                Event::ESTADO_CERRADO,
                Event::ESTADO_CANCELADO,
            ];
            $estados = array_values(array_intersect($estados, $allowed));
            if ($estados !== []) {
                $query->whereIn('estado', $estados);
            }
        } elseif (! empty($filters['estado'])) {
            $query->where('estado', (string) $filters['estado']);
        }

        if (! empty($filters['tipo_evento_id'])) {
            $query->where('tipo_evento_id', (int) $filters['tipo_evento_id']);
        }

        $tipoSlugs = $this->filterTokens($filters['tipo_slugs'] ?? null);
        if ($tipoSlugs !== []) {
            $query->whereHas('tipoEvento', fn (Builder $tipo) => $tipo->whereIn('slug', $tipoSlugs));
        }

        $desde = $this->parseFilterDate($filters['desde'] ?? null, false);
        if ($desde) {
            $query->where(function (Builder $inner) use ($desde) {
                $inner->where('ends_at', '>=', $desde)
                    ->orWhere(function (Builder $fallback) use ($desde) {
                        $fallback->whereNull('ends_at')->where('starts_at', '>=', $desde);
                    });
            });
        }

        $hasta = $this->parseFilterDate($filters['hasta'] ?? null, true);
        if ($hasta) {
            $query->where('starts_at', '<=', $hasta);
        }

        $this->applyFechaFilter($query, (string) ($filters['fecha'] ?? ''));
        $this->applyAudienciaFilter($query, (string) ($filters['audiencia'] ?? ''));
        if ($campamentos) {
            $this->applyOrganizationMinistries($query, $actor);
            $this->applyCampamentosOrganizationReach($query, $actor);
        }

        if (! empty($filters['evento_padre_id'])) {
            $query->where('evento_padre_id', (int) $filters['evento_padre_id']);
        }

        $soloRaiz = array_key_exists('solo_raiz', $filters)
            && filter_var($filters['solo_raiz'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($soloRaiz) {
            $query->whereNull('evento_padre_id');
        }

        $incluirArbolHijos = $soloRaiz
            || ! empty($filters['evento_padre_id'])
            || filter_var($filters['incluir_hijos'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($incluirArbolHijos) {
            $this->eagerLoadHijosTree($query, 6);
        }

        $proximos = filter_var($filters['proximos'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($proximos) {
            $query
                ->where(function (Builder $inner) {
                    $inner->whereNull('ends_at')
                        ->orWhere('ends_at', '>=', now()->startOfDay());
                })
                ->whereNotIn('estado', [Event::ESTADO_CERRADO, Event::ESTADO_CANCELADO]);
        }

        if (! empty($filters['evento_padre_id'])) {
            return $query
                ->orderBy('orden')
                ->orderBy('id')
                ->paginate($perPage);
        }

        return $query
            ->when($proximos, fn (Builder $inner) => $inner->orderBy('starts_at'))
            ->when(! $proximos, fn (Builder $inner) => $inner->orderByDesc('starts_at'))
            ->paginate($perPage);
    }

    /**
     * @return list<string>
     */
    private function filterTokens(mixed $value): array
    {
        if (is_array($value)) {
            $parts = $value;
        } elseif (is_string($value)) {
            $parts = explode(',', $value);
        } else {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(
            static fn ($token) => is_string($token) ? trim($token) : '',
            $parts,
        ))));
    }

    private function applyFechaFilter(Builder $query, string $fecha): void
    {
        if ($fecha === 'proximos') {
            $query->where(function (Builder $inner) {
                $inner->whereNull('ends_at')->orWhere('ends_at', '>=', now());
            });
        }

        if ($fecha === 'pasados') {
            $query->whereNotNull('ends_at')->where('ends_at', '<', now());
        }
    }

    private function applyAudienciaFilter(Builder $query, string $audiencia): void
    {
        if ($audiencia === 'libre') {
            $query->whereDoesntHave('tiposOrganizacion');

            return;
        }

        $needles = $this->audienceNeedles($audiencia);
        if ($needles === []) {
            return;
        }

        $query->whereHas('tiposOrganizacion', function (Builder $tipo) use ($needles) {
            $tipo->where(function (Builder $inner) use ($needles) {
                foreach ($needles as $needle) {
                    $inner->orWhere('nombre', 'like', '%'.$needle.'%');
                }
            });
        });
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function isCampamentosListing(User $actor, array $filters): bool
    {
        if (filter_var($filters['campamentos'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return true;
        }

        return ! $actor->hasPermission('events.view')
            && $actor->hasPermission('campamentos.view');
    }

    public function isCampamentoAccessible(User $actor, Event $event): bool
    {
        $root = $this->rootEvent($event);
        if ($event->evento_padre_id && (int) $root->id === (int) $event->id) {
            return false;
        }

        $root->loadMissing('tipoEvento');
        if (($root->tipoEvento?->slug ?? '') !== TipoEvento::SLUG_CAMPOREE || ! $root->isLive()) {
            return false;
        }

        if (! $root->isVisibleTo($actor)) {
            return false;
        }

        return $this->campamentoMatchesMinistry($actor, $root);
    }

    private function campamentoMatchesMinistry(User $actor, Event $event): bool
    {
        $needles = [];
        foreach ($this->ministriesForActiveOrganization($actor) as $ministry) {
            $needles = array_merge($needles, $this->audienceNeedles($ministry));
        }
        if ($needles === []) {
            return true;
        }

        return $event->tiposOrganizacion()
            ->where(function (Builder $inner) use ($needles) {
                foreach ($needles as $needle) {
                    $inner->orWhere('nombre', 'like', '%'.$needle.'%');
                }
            })
            ->exists();
    }

    private function applyOrganizationMinistries(Builder $query, User $actor): void
    {
        $needles = [];
        foreach ($this->ministriesForActiveOrganization($actor) as $ministry) {
            $needles = array_merge($needles, $this->audienceNeedles($ministry));
        }
        if ($needles === []) {
            return;
        }

        $query->whereHas('tiposOrganizacion', function (Builder $tipo) use ($needles) {
            $tipo->where(function (Builder $inner) use ($needles) {
                foreach ($needles as $needle) {
                    $inner->orWhere('nombre', 'like', '%'.$needle.'%');
                }
            });
        });
    }

    private function applyCampamentosOrganizationReach(Builder $query, User $actor): void
    {
        if ($this->orgAccess->bypassesOrganizationScope($actor)) {
            return;
        }

        $organizationIds = $this->campamentosReachOrganizationIds($actor);
        if ($organizationIds === []) {
            $query->whereRaw('0 = 1');

            return;
        }

        $query->where(function (Builder $inner) use ($organizationIds) {
            $inner->whereIn('organizacion_id', $organizationIds)
                ->orWhereHas(
                    'organizaciones',
                    fn (Builder $related) => $related->whereIn('organizacion.id', $organizationIds)
                );
        });
    }

    /**
     * @return list<int>
     */
    private function campamentosReachOrganizationIds(User $actor): array
    {
        $ids = $this->orgAccess->accessibleOrganizationIds($actor);
        foreach ($this->orgAccess->membershipOrganizationIds($actor) as $organizationId) {
            $current = (int) $organizationId;
            for ($guard = 0; $guard < 32; $guard++) {
                $parentId = Organizacion::query()
                    ->where('id', $current)
                    ->value('organizacion_padre_id');
                if (! $parentId) {
                    break;
                }
                $ids[] = (int) $parentId;
                $current = (int) $parentId;
            }
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * @return list<string>
     */
    private function ministriesForActiveOrganization(User $actor): array
    {
        $orgId = (int) ($actor->active_organizacion_id ?? 0);
        if ($orgId === 0) {
            return [];
        }

        $org = Organizacion::query()->with('tipo:id,nombre')->find($orgId);
        if (! $org) {
            return [];
        }

        $tipoId = (int) $org->tipo_organizacion_id;
        $clubLike = in_array($tipoId, [
            Organizacion::TIPO_CLUB,
            Organizacion::TIPO_AVENTUREROS,
            Organizacion::TIPO_CONQUISTADORES,
            Organizacion::TIPO_GUIAS_MAYORES,
        ], true);
        if (! $clubLike) {
            return [];
        }

        $fromTipo = match ($tipoId) {
            Organizacion::TIPO_AVENTUREROS => [Club::MINISTRY_AVENTUREROS],
            Organizacion::TIPO_CONQUISTADORES => [Club::MINISTRY_CONQUISTADORES],
            Organizacion::TIPO_GUIAS_MAYORES => [Club::MINISTRY_GUIAS],
            default => [],
        };
        $club = Club::query()->where('organizacion_id', $orgId)->first(['tipos']);
        $fromClub = array_values(array_intersect(
            Club::MINISTRIES,
            array_map('strval', is_array($club?->tipos) ? $club->tipos : []),
        ));
        $ministries = array_values(array_unique([...$fromTipo, ...$fromClub]));
        if ($ministries !== []) {
            return $ministries;
        }

        $nombre = strtolower(trim((string) ($org->tipo?->nombre ?? '').' '.$org->nombre));
        if (str_contains($nombre, 'aventurer')) {
            $ministries[] = Club::MINISTRY_AVENTUREROS;
        }
        if (str_contains($nombre, 'conquistador')) {
            $ministries[] = Club::MINISTRY_CONQUISTADORES;
        }
        if (str_contains($nombre, 'guia') || str_contains($nombre, 'guía')) {
            $ministries[] = Club::MINISTRY_GUIAS;
        }

        return array_values(array_unique($ministries));
    }

    /**
     * @return list<string>
     */
    private function audienceNeedles(string $audiencia): array
    {
        return match ($audiencia) {
            'conquistadores', Club::MINISTRY_CONQUISTADORES => ['conquistador'],
            'aventureros', Club::MINISTRY_AVENTUREROS => ['aventurero'],
            'guias_mayores', Club::MINISTRY_GUIAS => ['guia', 'guía'],
            default => [],
        };
    }

    private function parseFilterDate(mixed $value, bool $endOfDay): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            $date = Carbon::parse($value);

            return $endOfDay ? $date->endOfDay() : $date->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Quien puede editar el evento raíz administra el árbol completo,
     * incluidos subeventos privados o de otra audiencia.
     */
    public function actorCanManageEventTree(User $actor, Event $event): bool
    {
        if ($this->orgAccess->bypassesOrganizationScope($actor)) {
            return true;
        }

        return $actor->can('update', $this->rootEvent($event));
    }

    public function find(int $id): Event
    {
        $query = Event::query()
            ->with([
                'organizacion:id,nombre,codigo',
                'tipoEvento:id,nombre,slug,color,icono',
                'categoriaSubevento:id,nombre,slug,color,icono,orden,estado,maneja_puntos,maneja_fecha_inicio,maneja_fecha_fin',
                'organizaciones:id,nombre,codigo',
                'tiposOrganizacion:id,nombre',
                'padre:id,name,starts_at,ends_at,es_en_sitio,puntaje_maximo',
                'jueces:id,name,email',
                'supervisores:id,name,email',
                'coordinadores:id,name,email',
                'criterios:id,nombre,descripcion,estado,orden',
                'cuentaBancaria.qrFile',
                'cuentaBancaria.logoFile',
                'cuentasBancarias.qrFile',
                'cuentasBancarias.logoFile',
                'catalogLugar:id,nombre,descripcion,latitud,longitud,nivel_zoom,estado',
                'archivos.file',
            ])
            ->withCount('hijos');

        $this->eagerLoadHijosTree($query, 6);

        return $query->findOrFail($id);
    }

    /**
     * Carga recursiva del árbol de hijos para UI en acordeón.
     */
    private function eagerLoadHijosTree(Builder|Relation $query, int $depth): void
    {
        if ($depth <= 0) {
            return;
        }

        $query->with([
            'hijos' => function (Relation $q) use ($depth) {
                $q->withCount('hijos')
                    ->with([
                        'tipoEvento:id,nombre,slug,color,icono',
                        'categoriaSubevento:id,nombre,slug,color,icono,orden,estado,maneja_puntos,maneja_fecha_inicio,maneja_fecha_fin',
                        'organizaciones:id,nombre,codigo',
                        'tiposOrganizacion:id,nombre',
                        'jueces:id,name,email',
                        'supervisores:id,name,email',
                        'coordinadores:id,name,email',
                        'criterios:id,nombre,descripcion,estado,orden',
                        'archivos.file',
                    ])
                    ->orderBy('orden')
                    ->orderBy('id');

                $this->eagerLoadHijosTree($q, $depth - 1);
            },
        ]);
    }

    /**
     * @return list<TipoEvento>
     */
    public function listTiposEvento(): array
    {
        return TipoEvento::query()
            ->where('estado', true)
            ->orderBy('orden')
            ->orderBy('nombre')
            ->get()
            ->all();
    }

    /**
     * Usuarios activos con un rol organizacional dado.
     *
     * @return list<User>
     */
    public function listUsersByRole(string $roleName): array
    {
        return User::query()
            ->where('is_active', true)
            ->whereHas('persona.organizaciones', function ($po) use ($roleName) {
                $po->where('estado', true)
                    ->whereHas('rolesAsignados.rol', fn ($r) => $r->where('name', $roleName));
            })
            ->orderBy('name')
            ->get(['id', 'name', 'email'])
            ->all();
    }

    /**
     * @return list<User>
     */
    public function listJueces(): array
    {
        return $this->listUsersByRole('juez');
    }

    /**
     * @return list<User>
     */
    public function listSupervisores(): array
    {
        return $this->listUsersByRole('supervisor');
    }

    /**
     * @return list<User>
     */
    public function listCoordinadores(): array
    {
        return $this->listUsersByRole('coordinador');
    }

    /**
     * @param  list<int>  $orderedIds
     */
    public function reorderChildren(Event $parent, array $orderedIds, User $actor): void
    {
        $children = $parent->hijos()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $orderedIds = array_values(array_unique(array_map('intval', $orderedIds)));
        sort($children);
        $sortedOrdered = $orderedIds;
        sort($sortedOrdered);
        if ($children !== $sortedOrdered) {
            throw ValidationException::withMessages([
                'orden' => ['La lista de subeventos no coincide con los hijos del evento.'],
            ]);
        }

        DB::transaction(function () use ($orderedIds, $parent) {
            foreach ($orderedIds as $index => $id) {
                Event::query()->where('id', $id)->where('evento_padre_id', $parent->id)->update([
                    'orden' => $index + 1,
                ]);
            }
            $this->auditLogger->log('events', 'reorder_children', null, [
                'evento_padre_id' => $parent->id,
                'orden' => $orderedIds,
            ], $parent);
        });
    }

    /**
     * Mueve un subevento bajo otro padre y lo posiciona (antes de beforeId o al final).
     */
    public function move(Event $event, User $actor, int $newParentId, ?int $beforeId = null): Event
    {
        if ((int) $event->id === $newParentId) {
            throw ValidationException::withMessages([
                'evento_padre_id' => ['Un evento no puede ser padre de sí mismo.'],
            ]);
        }

        if ($beforeId !== null && $beforeId === (int) $event->id) {
            $beforeId = null;
        }

        $this->assertHierarchyAndSiteDates([
            'evento_padre_id' => $newParentId,
            'starts_at' => $event->starts_at?->toDateTimeString(),
            'ends_at' => $event->ends_at?->toDateTimeString(),
            'tipo_evento_id' => $event->tipo_evento_id,
            'es_en_sitio' => $event->es_en_sitio,
            'maneja_fecha_fin' => $event->maneja_fecha_fin,
        ], $event);

        if ($beforeId !== null) {
            $before = Event::query()->find($beforeId);
            if (! $before || (int) $before->evento_padre_id !== $newParentId) {
                throw ValidationException::withMessages([
                    'before_id' => ['La posición de destino no pertenece al nuevo padre.'],
                ]);
            }
        }

        $oldParentId = $event->evento_padre_id ? (int) $event->evento_padre_id : null;

        return DB::transaction(function () use ($event, $newParentId, $beforeId, $oldParentId) {
            $old = $event->toArray();

            $siblings = Event::query()
                ->where('evento_padre_id', $newParentId)
                ->where('id', '!=', $event->id)
                ->orderBy('orden')
                ->orderBy('id')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $ordered = $siblings;
            if ($beforeId !== null) {
                $pos = array_search($beforeId, $ordered, true);
                if ($pos === false) {
                    $ordered[] = (int) $event->id;
                } else {
                    array_splice($ordered, $pos, 0, [(int) $event->id]);
                }
            } else {
                $ordered[] = (int) $event->id;
            }

            $event->update([
                'evento_padre_id' => $newParentId,
                'orden' => array_search((int) $event->id, $ordered, true) + 1,
            ]);

            foreach ($ordered as $index => $id) {
                Event::query()->where('id', $id)->update(['orden' => $index + 1]);
            }

            if ($oldParentId && $oldParentId !== $newParentId) {
                $oldParent = Event::query()->find($oldParentId);
                if ($oldParent) {
                    $this->syncAncestorScoresFromChildren($oldParent);
                }
            }

            $newParent = Event::query()->find($newParentId);
            if ($newParent) {
                $this->syncAncestorScoresFromChildren($newParent);
            }

            $event = $event->fresh([
                'organizacion:id,nombre,codigo',
                'tipoEvento:id,nombre,slug,color,icono',
                'categoriaSubevento:id,nombre,slug,color,icono',
                'organizaciones:id,nombre,codigo',
                'tiposOrganizacion:id,nombre',
                'padre:id,name',
            ]);

            $this->auditLogger->log('events', 'move', $old, $event?->toArray(), $event);

            return $event;
        });
    }

    public function create(User $actor, array $data): Event
    {
        $orgIds = $this->normalizeIds($data['organizacion_ids'] ?? []);
        $tipoIds = $this->resolveAudienceTipoIds($data);
        $juezIds = array_key_exists('juez_ids', $data)
            ? $this->normalizeIds($data['juez_ids'] ?? [])
            : null;
        $supervisorIds = array_key_exists('supervisor_ids', $data)
            ? $this->normalizeIds($data['supervisor_ids'] ?? [])
            : null;
        $coordinadorIds = array_key_exists('coordinador_ids', $data)
            ? $this->normalizeIds($data['coordinador_ids'] ?? [])
            : null;
        $hasCriterios = array_key_exists('criterios', $data);
        $criterios = $hasCriterios && is_array($data['criterios']) ? $data['criterios'] : [];
        unset(
            $data['organizacion_ids'],
            $data['tipo_organizacion_ids'],
            $data['audiencia'],
            $data['audiencia_keys'],
            $data['role_ids'],
            $data['juez_ids'],
            $data['supervisor_ids'],
            $data['coordinador_ids'],
            $data['juez_user_id'],
            $data['criterios'],
        );

        $this->assertValidDates((string) $data['starts_at'], (string) $data['ends_at']);
        $this->assertHierarchyAndSiteDates($data, null);
        $this->constrainToOwnOrganization($actor, $data, $orgIds, $tipoIds);
        $this->applyHomeOrganization($actor, $data, $orgIds);
        $this->assertOrganizationBoundForVisibility($data, $orgIds);
        $this->assertActorCanAssignOrganizations($actor, $data['organizacion_id'] ?? null, $orgIds);
        if (is_array($juezIds)) {
            $this->assertUsersHaveRole($juezIds, 'juez', 'juez_ids');
        }
        if (is_array($supervisorIds)) {
            $this->assertUsersHaveRole($supervisorIds, 'supervisor', 'supervisor_ids');
        }
        if (is_array($coordinadorIds)) {
            $this->assertUsersHaveRole($coordinadorIds, 'coordinador', 'coordinador_ids');
        }

        return DB::transaction(function () use ($actor, $data, $orgIds, $tipoIds, $juezIds, $supervisorIds, $coordinadorIds, $hasCriterios, $criterios) {
            $data['created_by'] = $actor->id;
            $data['is_active'] = $data['is_active'] ?? true;
            $data['estado'] = $data['estado'] ?? Event::ESTADO_BORRADOR;
            $data['es_en_sitio'] = $data['es_en_sitio'] ?? true;
            $data['es_calificable'] = $data['es_calificable'] ?? false;
            $data['tiene_subeventos'] = $data['tiene_subeventos'] ?? false;
            $data['puntaje_desde_hijos'] = $data['puntaje_desde_hijos'] ?? false;
            $data['requiere_pago'] = $data['requiere_pago'] ?? false;
            $data['requiere_seguro'] = $data['requiere_seguro'] ?? false;
            $data['cupo_ilimitado'] = $data['cupo_ilimitado'] ?? false;
            $data['permite_inscripcion_individual'] = $data['permite_inscripcion_individual'] ?? true;
            $data['permite_inscripcion_organizacion'] = $data['permite_inscripcion_organizacion'] ?? false;
            $data['permite_inscripcion_club'] = $data['permite_inscripcion_club'] ?? false;
            $data['permite_inscripcion_iglesia'] = $data['permite_inscripcion_iglesia'] ?? false;
            $data['usar_lotes'] = $data['usar_lotes'] ?? false;
            $data['usar_cabanas'] = $data['usar_cabanas'] ?? false;
            $this->applyLugarSnapshot($data);
            $this->normalizeEvidenceLimits($data);
            [$data, $cuentaIds, $syncCuentas] = $this->extractCuentasBancarias($data);
            $this->applyDirectorInfoVisibility($data);

            if (! empty($data['evento_padre_id']) && ! isset($data['orden'])) {
                $data['orden'] = (int) Event::query()
                    ->where('evento_padre_id', (int) $data['evento_padre_id'])
                    ->max('orden') + 1;
            } else {
                $data['orden'] = $data['orden'] ?? 0;
            }

            $event = Event::query()->create($data);
            if ($syncCuentas) {
                $this->syncCuentasBancarias($event, $cuentaIds);
            }
            $this->syncOrganizaciones($event, $orgIds);
            $this->syncTiposOrganizacion($event, $tipoIds);
            $juezConflicts = [];
            if (is_array($juezIds)) {
                $event->jueces()->sync($juezIds);
                $juezConflicts = $this->judgePropagation->propagateAdded($event, $juezIds);
            }
            if (is_array($supervisorIds)) {
                $event->supervisores()->sync($supervisorIds);
            }
            if (is_array($coordinadorIds)) {
                $event->coordinadores()->sync($coordinadorIds);
            }
            if ($hasCriterios) {
                $this->criterioService->syncForEvent($event, $criterios);
            }

            if (! empty($data['puntaje_desde_hijos'])) {
                $this->syncScoreFromChildren($event);
            }
            $this->syncAncestorScoresFromChildren($event);

            $event = $event->fresh([
                'organizacion:id,nombre,codigo',
                'tipoEvento:id,nombre,slug,color,icono',
                'categoriaSubevento:id,nombre,slug,color,icono',
                'organizaciones:id,nombre,codigo',
                'tiposOrganizacion:id,nombre',
                'jueces:id,name,email',
                'supervisores:id,name,email',
                'coordinadores:id,name,email',
                'criterios:id,nombre,descripcion,estado,orden',
                'cuentaBancaria.qrFile',
                'cuentaBancaria.logoFile',
                'cuentasBancarias.qrFile',
                'cuentasBancarias.logoFile',
                'catalogLugar:id,nombre,descripcion,latitud,longitud,nivel_zoom,estado',
            ]);
            $this->auditLogger->log('events', 'create', null, $event->toArray(), $event);
            $event->setAttribute('juez_conflicts', $juezConflicts);

            return $event;
        });
    }

    public function update(Event $event, User $actor, array $data): Event
    {
        if ($this->actorCreatesOnlyInOwnOrganization($actor)) {
            unset(
                $data['visibilidad'],
                $data['organizacion_id'],
                $data['organizacion_ids'],
                $data['tipo_organizacion_ids'],
                $data['audiencia'],
                $data['audiencia_keys'],
            );
        }

        $hasOrgs = array_key_exists('organizacion_ids', $data);
        $hasTipos = array_key_exists('tipo_organizacion_ids', $data)
            || array_key_exists('audiencia', $data)
            || array_key_exists('audiencia_keys', $data);
        $hasJueces = array_key_exists('juez_ids', $data);
        $hasSupervisores = array_key_exists('supervisor_ids', $data);
        $hasCoordinadores = array_key_exists('coordinador_ids', $data);
        $hasCriterios = array_key_exists('criterios', $data);
        $orgIds = $hasOrgs ? $this->normalizeIds($data['organizacion_ids'] ?? []) : null;
        $tipoIds = $hasTipos ? $this->resolveAudienceTipoIds($data) : null;
        $juezIds = $hasJueces ? $this->normalizeIds($data['juez_ids'] ?? []) : null;
        $supervisorIds = $hasSupervisores ? $this->normalizeIds($data['supervisor_ids'] ?? []) : null;
        $coordinadorIds = $hasCoordinadores ? $this->normalizeIds($data['coordinador_ids'] ?? []) : null;
        $criterios = $hasCriterios && is_array($data['criterios']) ? $data['criterios'] : [];
        unset(
            $data['organizacion_ids'],
            $data['tipo_organizacion_ids'],
            $data['audiencia'],
            $data['audiencia_keys'],
            $data['role_ids'],
            $data['juez_ids'],
            $data['supervisor_ids'],
            $data['coordinador_ids'],
            $data['juez_user_id'],
            $data['criterios'],
        );

        $startsAt = $data['starts_at'] ?? $event->starts_at?->toDateTimeString();
        $endsAt = $data['ends_at'] ?? $event->ends_at?->toDateTimeString();
        $this->assertValidDates((string) $startsAt, (string) $endsAt);

        $merged = array_merge($event->toArray(), $data);
        $this->assertHierarchyAndSiteDates($merged, $event);
        if ($hasJueces) {
            $this->assertUsersHaveRole($juezIds ?? [], 'juez', 'juez_ids');
        }
        if ($hasSupervisores) {
            $this->assertUsersHaveRole($supervisorIds ?? [], 'supervisor', 'supervisor_ids');
        }
        if ($hasCoordinadores) {
            $this->assertUsersHaveRole($coordinadorIds ?? [], 'coordinador', 'coordinador_ids');
        }
        if (array_key_exists('lugar_id', $data)) {
            $this->assertLugarCompatible($event, $data['lugar_id'] !== null ? (int) $data['lugar_id'] : null);
            $this->applyLugarSnapshot($data);
        }

        if ($hasOrgs || array_key_exists('organizacion_id', $data)) {
            if (is_array($orgIds)) {
                $this->applyHomeOrganization($actor, $data, $orgIds);
            }
            $this->assertActorCanAssignOrganizations(
                $actor,
                $data['organizacion_id'] ?? $event->organizacion_id,
                $orgIds ?? $event->organizaciones()->pluck('organizacion.id')->map(fn ($id) => (int) $id)->all(),
            );
        }

        return DB::transaction(function () use ($event, $data, $hasOrgs, $orgIds, $hasTipos, $tipoIds, $hasJueces, $juezIds, $hasSupervisores, $supervisorIds, $hasCoordinadores, $coordinadorIds, $hasCriterios, $criterios) {
            $old = $event->load(['organizaciones', 'tiposOrganizacion', 'jueces', 'supervisores', 'coordinadores', 'criterios'])->toArray();
            [$data, $cuentaIds, $syncCuentas] = $this->extractCuentasBancarias($data);
            $this->normalizeEvidenceLimits($data, $event);
            if (array_key_exists('visibilidad_director', $data)) {
                $data['visibilidad_director'] = EventDirectorInfoVisibility::normalize($data['visibilidad_director']);
            }
            $event->update($data);
            if ($syncCuentas) {
                $this->syncCuentasBancarias($event, $cuentaIds);
            }

            if ($hasOrgs && is_array($orgIds)) {
                $this->syncOrganizaciones($event, $orgIds);
            }
            if ($hasTipos && is_array($tipoIds)) {
                $this->syncTiposOrganizacion($event, $tipoIds);
            }
            $juezConflicts = [];
            if ($hasJueces && is_array($juezIds)) {
                $previousJuezIds = collect($old['jueces'] ?? [])
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
                $event->jueces()->sync($juezIds);
                $addedJuezIds = array_values(array_diff($juezIds, $previousJuezIds));
                $juezConflicts = $this->judgePropagation->propagateAdded($event, $addedJuezIds);
            }
            if ($hasSupervisores && is_array($supervisorIds)) {
                $event->supervisores()->sync($supervisorIds);
            }
            if ($hasCoordinadores && is_array($coordinadorIds)) {
                $event->coordinadores()->sync($coordinadorIds);
            }
            if ($hasCriterios) {
                $this->criterioService->syncForEvent($event->fresh(), $criterios);
            }

            $event->refresh();
            if ($event->puntaje_desde_hijos) {
                $this->syncScoreFromChildren($event);
            }
            $this->syncAncestorScoresFromChildren($event);

            $event = $event->fresh([
                'organizacion:id,nombre,codigo',
                'tipoEvento:id,nombre,slug,color,icono',
                'categoriaSubevento:id,nombre,slug,color,icono',
                'organizaciones:id,nombre,codigo',
                'tiposOrganizacion:id,nombre',
                'padre:id,name',
                'jueces:id,name,email',
                'supervisores:id,name,email',
                'coordinadores:id,name,email',
                'criterios:id,nombre,descripcion,estado,orden',
                'cuentaBancaria.qrFile',
                'cuentaBancaria.logoFile',
                'cuentasBancarias.qrFile',
                'cuentasBancarias.logoFile',
                'catalogLugar:id,nombre,descripcion,latitud,longitud,nivel_zoom,estado',
            ]);
            $this->auditLogger->log('events', 'update', $old, $event->toArray(), $event);
            $event->setAttribute('juez_conflicts', $juezConflicts);

            return $event;
        });
    }

    /**
     * @param  list<int>  $incomingJuezIds
     * @param  list<array{event_id: int, action: string}>  $decisions
     */
    public function resolveJuezConflicts(Event $event, User $actor, array $incomingJuezIds, array $decisions): void
    {
        $this->judgePropagation->resolve($event, $incomingJuezIds, $decisions);
        $this->auditLogger->log('events', 'update', null, [
            'juez_conflicts_resolved' => true,
            'incoming_juez_ids' => $incomingJuezIds,
        ], $event);
    }

    public function changeEstado(Event $event, User $actor, string $estado): Event
    {
        $allowed = [
            Event::ESTADO_BORRADOR,
            Event::ESTADO_PUBLICADO,
            Event::ESTADO_EN_PROCESO,
            Event::ESTADO_CERRADO,
        ];
        if (! in_array($estado, $allowed, true)) {
            throw ValidationException::withMessages([
                'estado' => ['El estado debe ser en preparación, activo, en proceso o finalizado.'],
            ]);
        }

        return $this->update($event, $actor, [
            'estado' => $estado,
            'is_active' => in_array($estado, [Event::ESTADO_PUBLICADO, Event::ESTADO_EN_PROCESO], true),
        ]);
    }

    public function delete(Event $event): void
    {
        if ($event->hijos()->exists()) {
            throw ValidationException::withMessages([
                'evento' => ['No puedes eliminar un evento que tiene subeventos. Elimina o reasigna los hijos primero.'],
            ]);
        }

        $parentId = $event->evento_padre_id;

        DB::transaction(function () use ($event) {
            $old = $event->load(['organizaciones', 'tiposOrganizacion'])->toArray();
            $event->delete();
            $this->auditLogger->log('events', 'delete', $old, null, $event);
        });

        if ($parentId) {
            $parent = Event::query()->find($parentId);
            if ($parent) {
                $this->syncAncestorScoresFromChildren($parent);
            }
        }
    }

    /**
     * Duplica un evento (y su árbol de hijos) como borrador, sin inscripciones ni calificaciones.
     *
     * @param  array{name?: string|null}  $options
     */
    public function duplicate(Event $source, User $actor, array $options = []): Event
    {
        $source = $this->find($source->id);

        return DB::transaction(function () use ($source, $actor, $options) {
            $clone = $this->cloneEventNode(
                $source,
                $actor,
                $source->evento_padre_id ? (int) $source->evento_padre_id : null,
                true,
                $options,
            );

            $this->syncAncestorScoresFromChildren($clone);
            $this->auditLogger->log('events', 'duplicate', ['source_id' => $source->id], $clone->toArray(), $clone);

            return $this->find($clone->id);
        });
    }

    /**
     * @param  array{name?: string|null}  $options
     */
    private function cloneEventNode(
        Event $source,
        User $actor,
        ?int $newParentId,
        bool $isEntryPoint,
        array $options = [],
    ): Event {
        $attrs = collect($source->getAttributes())
            ->except(['id', 'created_at', 'updated_at', 'deleted_at'])
            ->all();

        foreach (['categoria_ids', 'criterio_disponible_ids', 'tipos_evidencia', 'descuentos_directiva'] as $jsonKey) {
            $attrs[$jsonKey] = Event::normalizeJsonArray($source->getAttribute($jsonKey) ?? $attrs[$jsonKey] ?? []);
        }
        $attrs['visibilidad_director'] = EventDirectorInfoVisibility::normalize(
            $source->visibilidad_director ?? $attrs['visibilidad_director'] ?? null,
        );

        $attrs['evento_padre_id'] = $newParentId;
        $attrs['created_by'] = $actor->id;

        if ($isEntryPoint) {
            $requestedName = trim((string) ($options['name'] ?? ''));
            $attrs['name'] = $this->uniqueCopyName(
                $requestedName !== '' ? $requestedName : $source->name,
                $newParentId,
            );
            $attrs['estado'] = Event::ESTADO_BORRADOR;
            // Si se duplica un hijo, queda como hermano bajo el mismo padre.
            if ($newParentId) {
                $attrs['orden'] = (int) Event::query()
                    ->where('evento_padre_id', $newParentId)
                    ->max('orden') + 1;
            }
        }

        $clone = Event::query()->create($attrs);

        if ($source->relationLoaded('organizaciones')) {
            $this->syncOrganizaciones(
                $clone,
                $source->organizaciones->pluck('id')->map(fn ($id) => (int) $id)->all(),
            );
        } else {
            $this->syncOrganizaciones(
                $clone,
                $source->organizaciones()->pluck('organizaciones.id')->map(fn ($id) => (int) $id)->all(),
            );
        }

        if ($source->relationLoaded('tiposOrganizacion')) {
            $this->syncTiposOrganizacion(
                $clone,
                $source->tiposOrganizacion->pluck('id')->map(fn ($id) => (int) $id)->all(),
            );
        } else {
            $this->syncTiposOrganizacion(
                $clone,
                $source->tiposOrganizacion()->pluck('tipos_organizacion.id')->map(fn ($id) => (int) $id)->all(),
            );
        }

        $juezIds = $source->ownJueces()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $supervisorIds = $source->ownSupervisores()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $coordinadorIds = $source->ownCoordinadores()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $clone->jueces()->sync($juezIds);
        $clone->supervisores()->sync($supervisorIds);
        $clone->coordinadores()->sync($coordinadorIds);

        $criterios = $source->relationLoaded('criterios')
            ? $source->criterios
            : $source->criterios()->get();

        if ($criterios->isNotEmpty()) {
            $this->criterioService->syncForEvent(
                $clone,
                $criterios->map(fn ($c) => [
                    'id' => (int) $c->id,
                    'puntos' => (float) $c->pivot->puntos,
                    'orden' => (int) $c->pivot->orden,
                    'juez_id' => $c->pivot->juez_id !== null ? (int) $c->pivot->juez_id : null,
                ])->values()->all(),
            );
        }

        $hijos = $source->relationLoaded('hijos')
            ? $source->hijos
            : $source->hijos()->with([
                'organizaciones:id',
                'tiposOrganizacion:id',
                'jueces:id,name,email',
                'supervisores:id,name,email',
                'coordinadores:id,name,email',
                'criterios:id,nombre,descripcion,estado,orden',
            ])->orderBy('orden')->orderBy('id')->get();

        foreach ($hijos as $hijo) {
            $this->cloneEventNode($hijo, $actor, (int) $clone->id, false, []);
        }

        return $clone;
    }

    public function storeImage(Event $event, UploadedFile $file, User $actor): Event
    {
        return $this->storeMedia($event, $file, $actor, 'image_url', 'evt', 'image');
    }

    public function storeBanner(Event $event, UploadedFile $file, User $actor): Event
    {
        return $this->storeMedia($event, $file, $actor, 'banner_url', 'banner', 'banner');
    }

    private function storeMedia(
        Event $event,
        UploadedFile $file,
        User $actor,
        string $column,
        string $prefix,
        string $auditAction,
    ): Event {
        $stored = $this->imageOptimizer->store($file, "events/{$event->id}", $prefix);
        $url = url('storage/'.$stored->path);

        StoredFile::query()->create([
            'name' => $file->getClientOriginalName(),
            'path' => $stored->path,
            'size' => $stored->size,
            'mime_type' => $stored->mime,
            'hash' => $stored->hash,
            'uploaded_by' => $actor->id,
        ]);

        $old = [$column => $event->{$column}];
        $event->offsetUnset('juez_conflicts');
        $event->update([$column => $url]);
        $this->auditLogger->log('events', $auditAction, $old, [$column => $url], $event);

        return $event->fresh([
            'organizacion:id,nombre,codigo',
            'tipoEvento:id,nombre,slug,color,icono',
            'categoriaSubevento:id,nombre,slug,color,icono',
            'organizaciones:id,nombre,codigo',
            'tiposOrganizacion:id,nombre',
        ]);
    }

    /** @param  array<string, mixed>  $data */
    private function applyLugarSnapshot(array &$data): void
    {
        if (! array_key_exists('lugar_id', $data) || $data['lugar_id'] === null || $data['lugar_id'] === '') {
            return;
        }

        $lugar = Lugar::query()->find((int) $data['lugar_id']);
        if (! $lugar) {
            return;
        }

        $data['lugar'] = $lugar->nombre;
        if (! array_key_exists('latitud', $data) || $data['latitud'] === null) {
            $data['latitud'] = $lugar->latitud;
        }
        if (! array_key_exists('longitud', $data) || $data['longitud'] === null) {
            $data['longitud'] = $lugar->longitud;
        }
    }

    private function assertLugarCompatible(Event $event, ?int $lugarId): void
    {
        $eventoTerreno = EventoTerreno::query()
            ->where('evento_id', $event->id)
            ->with('terreno:id,lugar_id')
            ->first();
        $hasCabanas = EventoCabana::query()->where('evento_id', $event->id)->exists();

        if (! $lugarId && ($eventoTerreno || $hasCabanas)) {
            throw ValidationException::withMessages([
                'lugar_id' => ['No se puede quitar el lugar mientras el evento tenga terreno o cabañas asociadas.'],
            ]);
        }

        if ($eventoTerreno?->terreno && $lugarId && (int) $eventoTerreno->terreno->lugar_id !== $lugarId) {
            throw ValidationException::withMessages([
                'lugar_id' => ['El evento ya tiene un terreno de otro lugar. Desasócielo antes de cambiar el lugar.'],
            ]);
        }

        $mismatch = $lugarId && EventoCabana::query()
            ->where('evento_id', $event->id)
            ->whereHas('cabana', fn ($q) => $q->where('lugar_id', '!=', $lugarId))
            ->exists();

        if ($mismatch) {
            throw ValidationException::withMessages([
                'lugar_id' => ['El evento ya tiene cabañas de otro lugar. Retírelas antes de cambiar el lugar.'],
            ]);
        }
    }

    /**
     * @param  list<int>  $orgIds
     */
    private function syncOrganizaciones(Event $event, array $orgIds): void
    {
        $event->organizaciones()->sync($orgIds);
    }

    /**
     * @param  list<int>  $tipoIds
     */
    private function syncTiposOrganizacion(Event $event, array $tipoIds): void
    {
        $event->tiposOrganizacion()->sync($tipoIds);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<int>
     */
    private function resolveAudienceTipoIds(array $data): array
    {
        $keys = $this->normalizeAudienciaKeys($data);
        if (in_array('libre', $keys, true)) {
            return [];
        }

        if ($keys !== []) {
            $fromKeys = [];
            foreach ($keys as $key) {
                $fromKeys = array_merge($fromKeys, $this->tipoIdsFromAudiencia($key));
            }

            return array_values(array_unique($fromKeys));
        }

        if (array_key_exists('tipo_organizacion_ids', $data)) {
            return $this->remapTipoOrganizacionIds($this->normalizeIds($data['tipo_organizacion_ids'] ?? []));
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private function normalizeAudienciaKeys(array $data): array
    {
        $keys = [];
        if (isset($data['audiencia_keys']) && is_array($data['audiencia_keys'])) {
            $keys = $data['audiencia_keys'];
        } elseif (isset($data['audiencia']) && is_string($data['audiencia'])) {
            $keys = [$data['audiencia']];
        }

        return array_values(array_unique(array_filter(array_map(
            static fn ($key) => strtolower(trim((string) $key)),
            $keys,
        ))));
    }

    /**
     * @return list<int>
     */
    private function tipoIdsFromAudiencia(string $audiencia): array
    {
        $key = strtolower(trim($audiencia));
        if ($key === '' || $key === 'libre') {
            return [];
        }

        $patterns = match ($key) {
            'conquistadores' => ['%conquistador%'],
            'aventureros' => ['%aventurer%'],
            'guias_mayores' => ['%gu_a%mayor%', '%guia%mayor%'],
            default => [],
        };
        if ($patterns === []) {
            return [];
        }

        $ids = TipoOrganizacion::query()
            ->where(function ($query) use ($patterns) {
                foreach ($patterns as $index => $like) {
                    if ($index === 0) {
                        $query->where('nombre', 'like', $like);
                    } else {
                        $query->orWhere('nombre', 'like', $like);
                    }
                }
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        if ($ids !== []) {
            return array_values(array_unique($ids));
        }

        $fallback = [
            'conquistadores' => Organizacion::TIPO_CONQUISTADORES,
            'aventureros' => Organizacion::TIPO_AVENTUREROS,
            'guias_mayores' => Organizacion::TIPO_GUIAS_MAYORES,
        ][$key] ?? null;

        if ($fallback && TipoOrganizacion::query()->whereKey($fallback)->exists()) {
            return [(int) $fallback];
        }

        $nombre = match ($key) {
            'conquistadores' => 'Conquistadores',
            'aventureros' => 'Aventureros',
            'guias_mayores' => 'Guías Mayores',
            default => null,
        };
        if ($nombre === null) {
            return [];
        }

        $tipo = TipoOrganizacion::query()->firstOrCreate(
            ['nombre' => $nombre],
            [
                'tipo_organizacion_padre_id' => Organizacion::TIPO_CLUB,
                'descripcion' => 'Audiencia de eventos (no es tipo de organización)',
                'estado' => false,
            ],
        );

        return [(int) $tipo->id];
    }

    /**
     * @param  list<int>  $tipoIds
     * @return list<int>
     */
    private function remapTipoOrganizacionIds(array $tipoIds): array
    {
        if ($tipoIds === []) {
            return [];
        }

        $existing = TipoOrganizacion::query()
            ->whereIn('id', $tipoIds)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $missing = array_values(array_diff($tipoIds, $existing));
        if ($missing === []) {
            return $existing;
        }

        $fallback = [
            Organizacion::TIPO_AVENTUREROS => 'aventureros',
            Organizacion::TIPO_CONQUISTADORES => 'conquistadores',
            Organizacion::TIPO_GUIAS_MAYORES => 'guias_mayores',
        ];
        foreach ($missing as $id) {
            if (! isset($fallback[$id])) {
                continue;
            }
            $existing = array_merge($existing, $this->tipoIdsFromAudiencia($fallback[$id]));
        }

        return array_values(array_unique($existing));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function applyDirectorInfoVisibility(array &$data): void
    {
        if (array_key_exists('visibilidad_director', $data) && $data['visibilidad_director'] !== null) {
            $data['visibilidad_director'] = EventDirectorInfoVisibility::normalize($data['visibilidad_director']);

            return;
        }

        if (! empty($data['evento_padre_id'])) {
            $parent = Event::query()->find((int) $data['evento_padre_id']);
            $data['visibilidad_director'] = EventDirectorInfoVisibility::normalize($parent?->visibilidad_director);

            return;
        }

        $data['visibilidad_director'] = EventDirectorInfoVisibility::defaults();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertHierarchyAndSiteDates(array $data, ?Event $current): void
    {
        $padreId = isset($data['evento_padre_id']) && $data['evento_padre_id'] !== null
            ? (int) $data['evento_padre_id']
            : null;

        if ($padreId === null) {
            return;
        }

        if ($current && $padreId === (int) $current->id) {
            throw ValidationException::withMessages([
                'evento_padre_id' => ['Un evento no puede ser padre de sí mismo.'],
            ]);
        }

        $padre = Event::query()->find($padreId);
        if (! $padre) {
            throw ValidationException::withMessages([
                'evento_padre_id' => ['El evento padre no existe.'],
            ]);
        }

        if (! $padre->tiene_subeventos) {
            throw ValidationException::withMessages([
                'evento_padre_id' => ['Este evento no tiene habilitada la configuración de subeventos.'],
            ]);
        }

        if ($current) {
            $descendantIds = $this->descendantEventIds((int) $current->id);
            if (in_array($padreId, $descendantIds, true)) {
                throw ValidationException::withMessages([
                    'evento_padre_id' => ['No puedes asignar como padre a un subevento (ciclo).'],
                ]);
            }
        }

        $childOnSite = array_key_exists('es_en_sitio', $data)
            ? filter_var($data['es_en_sitio'], FILTER_VALIDATE_BOOLEAN)
            : ($current?->es_en_sitio ?? true);

        if (! $childOnSite) {
            return;
        }

        $managesOwnDates = array_key_exists('maneja_fecha_fin', $data)
            ? filter_var($data['maneja_fecha_fin'], FILTER_VALIDATE_BOOLEAN)
            : (bool) ($current?->maneja_fecha_fin);

        if (! $managesOwnDates) {
            return;
        }

        $startsAt = $this->calendarDay($data['starts_at'] ?? null);
        $endsAt = $this->calendarDay($data['ends_at'] ?? null);
        $padreStart = $padre->starts_at?->copy()->startOfDay();
        $padreEnd = $padre->ends_at?->copy()->startOfDay();

        if ($padreStart === null || $padreEnd === null || $startsAt === null || $endsAt === null) {
            return;
        }

        if ($startsAt->lt($padreStart) || $endsAt->gt($padreEnd)) {
            throw ValidationException::withMessages([
                'starts_at' => ['Las fechas del subevento en sitio deben estar dentro del rango de su evento padre.'],
                'ends_at' => ['Las fechas del subevento en sitio deben estar dentro del rango de su evento padre.'],
            ]);
        }
    }

    private function calendarDay(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $value)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return list<int>
     */
    private function descendantEventIds(int $rootId): array
    {
        $ids = [];
        $frontier = [$rootId];
        while ($frontier !== []) {
            $children = Event::query()
                ->whereIn('evento_padre_id', $frontier)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
            if ($children === []) {
                break;
            }
            $ids = array_merge($ids, $children);
            $frontier = $children;
        }

        return array_values(array_unique($ids));
    }

    private function actorCreatesOnlyInOwnOrganization(User $actor): bool
    {
        return $actor->hasPermission(Event::PERMISSION_CREATE_ORGANIZATION)
            && ! $actor->hasPermission(Event::PERMISSION_CREATE);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<int>  $orgIds
     * @param  list<int>  $tipoIds
     */
    private function constrainToOwnOrganization(User $actor, array &$data, array &$orgIds, array &$tipoIds): void
    {
        if (! $this->actorCreatesOnlyInOwnOrganization($actor)) {
            return;
        }

        $homeId = $this->orgAccess->homeOrganizationId($actor);
        if ($homeId === null) {
            throw ValidationException::withMessages([
                'organizacion_id' => ['Debes tener una organización activa para crear el evento.'],
            ]);
        }

        $data['organizacion_id'] = $homeId;
        $data['visibilidad'] = Event::VISIBILIDAD_ORGANIZACION;
        $orgIds = [$homeId];
        $tipoIds = [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<int>  $orgIds
     */
    private function assertOrganizationBoundForVisibility(array &$data, array &$orgIds): void
    {
        $visibilidad = $data['visibilidad'] ?? Event::VISIBILIDAD_ORGANIZACION;
        if ($visibilidad !== Event::VISIBILIDAD_ORGANIZACION) {
            return;
        }

        if (empty($data['organizacion_id']) && $orgIds !== []) {
            $data['organizacion_id'] = $orgIds[0];
        }

        if ($orgIds === [] && ! empty($data['organizacion_id'])) {
            $orgIds = [(int) $data['organizacion_id']];
        }

        if (empty($data['organizacion_id']) && $orgIds === []) {
            throw ValidationException::withMessages([
                'organizacion_id' => ['Un evento solo para la organización debe quedar ligado a una organización.'],
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<int>  $orgIds
     */
    private function applyHomeOrganization(User $actor, array &$data, array &$orgIds): void
    {
        if ($this->orgAccess->bypassesOrganizationScope($actor)) {
            return;
        }

        $homeId = $this->orgAccess->homeOrganizationId($actor);
        if ($homeId === null) {
            return;
        }

        if (empty($data['organizacion_id'])) {
            $data['organizacion_id'] = $homeId;
        }

        if ($orgIds === []) {
            $orgIds = [$homeId];
        }
    }

    /**
     * @param  list<int>  $sharedOrgIds
     */
    private function assertActorCanAssignOrganizations(User $actor, mixed $organizadorId, array $sharedOrgIds): void
    {
        if ($this->orgAccess->bypassesOrganizationScope($actor)) {
            $all = array_filter(array_merge(
                $organizadorId !== null && $organizadorId !== '' ? [(int) $organizadorId] : [],
                $sharedOrgIds,
            ));
            if ($all !== []) {
                $existing = Organizacion::query()->whereIn('id', $all)->pluck('id')->map(fn ($id) => (int) $id)->all();
                $missing = array_values(array_diff($all, $existing));
                if ($missing !== []) {
                    throw ValidationException::withMessages([
                        'organizacion_ids' => ['Una o más organizaciones no existen.'],
                    ]);
                }
            }

            return;
        }

        $allowed = $this->orgAccess->accessibleOrganizationIds($actor);
        $check = array_values(array_unique(array_filter(array_merge(
            $organizadorId !== null && $organizadorId !== '' ? [(int) $organizadorId] : [],
            $sharedOrgIds,
        ))));

        $forbidden = array_values(array_diff($check, $allowed));
        if ($forbidden !== []) {
            throw ValidationException::withMessages([
                'organizacion_ids' => ['Solo puedes asociar el evento a organizaciones de tu alcance.'],
            ]);
        }
    }

    /**
     * @param  list<int>  $userIds
     */
    private function assertUsersHaveRole(array $userIds, string $roleName, string $field): void
    {
        if ($userIds === []) {
            return;
        }

        foreach ($userIds as $userId) {
            $user = User::query()->find($userId);
            if (! $user || ! $user->hasRole($roleName)) {
                throw ValidationException::withMessages([
                    $field => ["Todos los usuarios asignados deben tener el rol {$roleName}."],
                ]);
            }
        }
    }

    private function assertValidDates(string $startsAt, string $endsAt): void
    {
        if (strtotime($endsAt) < strtotime($startsAt)) {
            throw ValidationException::withMessages([
                'ends_at' => ['La fecha final debe ser posterior o igual a la fecha inicial.'],
            ]);
        }
    }

    /**
     * Suma el puntaje máximo de los hijos directos y lo asigna al evento.
     */
    public function syncScoreFromChildren(Event $event): void
    {
        $sum = (float) $event->hijos()->sum('puntaje_maximo');
        $event->forceFill([
            'puntaje_maximo' => $sum,
            'es_calificable' => true,
            'puntaje_desde_hijos' => true,
        ])->save();
    }

    /**
     * Recalcula hacia arriba los padres que traen puntaje desde hijos.
     */
    private function syncAncestorScoresFromChildren(Event $event): void
    {
        $current = $event;
        while ($current->evento_padre_id) {
            $parent = Event::query()->find($current->evento_padre_id);
            if (! $parent) {
                break;
            }
            if ($parent->puntaje_desde_hijos) {
                $this->syncScoreFromChildren($parent);
            }
            $current = $parent;
        }
    }

    private function uniqueCopyName(string $baseName, ?int $parentId): string
    {
        $baseName = trim($baseName);
        if ($baseName === '') {
            $baseName = 'Evento';
        }

        $baseName = (string) preg_replace('/\s+\(copia(?:\s+\d+)?\)$/u', '', $baseName);

        $candidate = $baseName.' (copia)';
        $suffix = 2;
        while (
            Event::query()
                ->when(
                    $parentId,
                    fn ($q) => $q->where('evento_padre_id', $parentId),
                    fn ($q) => $q->whereNull('evento_padre_id'),
                )
                ->where('name', $candidate)
                ->exists()
        ) {
            $candidate = $baseName.' (copia '.$suffix.')';
            $suffix++;
        }

        return $candidate;
    }

    /**
     * @param  list<int>|mixed  $ids
     * @return list<int>
     */
    private function normalizeIds(mixed $ids): array
    {
        if (! is_array($ids)) {
            return [];
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: array<string, mixed>, 1: list<int>, 2: bool}
     */
    private function extractCuentasBancarias(array $data): array
    {
        $hasIds = array_key_exists('cuenta_bancaria_ids', $data);
        $hasId = array_key_exists('cuenta_bancaria_id', $data);
        $ids = [];
        if ($hasIds) {
            $ids = array_values(array_filter($this->normalizeIds($data['cuenta_bancaria_ids'] ?? []), fn (int $id) => $id > 0));
        } elseif ($hasId && $data['cuenta_bancaria_id']) {
            $ids = [(int) $data['cuenta_bancaria_id']];
        }

        unset($data['cuenta_bancaria_ids']);
        if ($hasIds || $hasId) {
            $data['cuenta_bancaria_id'] = $ids[0] ?? null;
        }

        return [$data, $ids, $hasIds || $hasId];
    }

    /**
     * @param  list<int>  $ids
     */
    private function syncCuentasBancarias(Event $event, array $ids): void
    {
        $sync = [];
        foreach (array_values($ids) as $orden => $id) {
            $sync[$id] = ['orden' => $orden];
        }

        $event->cuentasBancarias()->sync($sync);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function normalizeEvidenceLimits(array &$data, ?Event $existing = null): void
    {
        $touched = array_key_exists('requiere_evidencia', $data)
            || array_key_exists('permite_varias_evidencias', $data)
            || array_key_exists('max_evidencias', $data);

        if (! $touched && $existing !== null) {
            return;
        }

        $requiere = array_key_exists('requiere_evidencia', $data)
            ? (bool) $data['requiere_evidencia']
            : (bool) ($existing?->requiere_evidencia);
        $permite = array_key_exists('permite_varias_evidencias', $data)
            ? (bool) $data['permite_varias_evidencias']
            : (bool) ($existing?->permite_varias_evidencias);

        if (! $requiere || ! $permite) {
            $data['permite_varias_evidencias'] = false;
            $data['max_evidencias'] = null;

            return;
        }

        $max = array_key_exists('max_evidencias', $data)
            ? $data['max_evidencias']
            : $existing?->max_evidencias;
        $data['permite_varias_evidencias'] = true;
        $data['max_evidencias'] = max(2, min(Event::MAX_EVIDENCIAS_CAP, (int) ($max ?: 2)));
    }

    private function rootEvent(Event $event): Event
    {
        $root = $event;
        for ($guard = 0; $root->evento_padre_id && $guard < 12; $guard++) {
            $parent = Event::query()->find($root->evento_padre_id);
            if (! $parent) {
                break;
            }
            $root = $parent;
        }

        return $root;
    }
}
