<?php

namespace App\Modules\Events\Services;

use App\Models\User;
use App\Modules\Clubs\Models\Club;
use App\Modules\Clubs\Models\Persona;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventoActividadParticipante;
use App\Modules\Events\Models\EventoCalificacion;
use App\Modules\Events\Models\EventoCalificacionObsDirector;
use App\Modules\Events\Models\EventoEvidencia;
use App\Modules\Events\Models\EventoInscripcion;
use App\Modules\Events\Models\EventoInscripcionPersona;
use App\Modules\Events\Models\EventoValorComprobante;
use App\Modules\Organizations\Models\Organizacion;
use App\Modules\Terrains\Models\EventoTerreno;
use App\Modules\Organizations\Models\PersonaOrganizacion;
use App\Modules\Organizations\Services\OrganizationAccessService;
use App\Modules\Settings\Services\CuentaBancariaService;
use App\Modules\Shared\Models\StoredFile;
use App\Modules\Shared\Services\ImageOptimizer;
use App\Modules\Shared\Services\PublicFileService;
use App\Modules\Users\Models\Role;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Participación e inscripción de clubes.
 * Panel de jueces: ver EventJudgeService.
 */
final class EventParticipationService
{
    private const CLUB_TIPOS = [
        Organizacion::TIPO_CLUB,
        Organizacion::TIPO_AVENTUREROS,
        Organizacion::TIPO_CONQUISTADORES,
        Organizacion::TIPO_GUIAS_MAYORES,
    ];

    private const DIRECTOR_ROLES = ['director', 'subdirector'];

    public function __construct(
        private readonly OrganizationAccessService $orgAccess,
        private readonly EventCalificacionAggregator $calificacionAggregator,
        private readonly ImageOptimizer $imageOptimizer,
        private readonly EventConjuntoShareService $conjuntoShare,
        private readonly CuentaBancariaService $cuentasBancarias,
        private readonly PublicFileService $publicFiles,
    ) {}

    /**
     * @return array{organizacion_id: int, organizacion: Organizacion, role: string}
     */
    public function assertClubDirectorContext(User $actor): array
    {
        $orgId = $actor->active_organizacion_id ? (int) $actor->active_organizacion_id : null;
        if (! $orgId) {
            throw new AccessDeniedHttpException('Selecciona un contexto de club para continuar.');
        }

        $org = Organizacion::query()->find($orgId);
        if (! $org || ! in_array((int) $org->tipo_organizacion_id, self::CLUB_TIPOS, true)) {
            throw new AccessDeniedHttpException('Esta acción solo está disponible en contexto de club.');
        }

        $role = $this->activeRoleName($actor);
        if (! in_array($role, self::DIRECTOR_ROLES, true) && ! $actor->isPlatformAdmin()) {
            throw new AccessDeniedHttpException('Solo directores o subdirectores de club pueden realizar esta acción.');
        }

        if (! $this->orgAccess->bypassesOrganizationScope($actor)) {
            $accessible = $this->orgAccess->accessibleOrganizationIds($actor);
            if (! in_array($orgId, $accessible, true)) {
                throw new AccessDeniedHttpException('No tienes acceso a esta organización.');
            }
        }

        return [
            'organizacion_id' => $orgId,
            'organizacion' => $org,
            'role' => $role ?? 'director',
        ];
    }

    public function activeClubOrganization(User $actor): ?Organizacion
    {
        $orgId = $actor->active_organizacion_id ? (int) $actor->active_organizacion_id : null;
        if (! $orgId) {
            return null;
        }

        $org = Organizacion::query()->find($orgId);
        if (! $org || ! in_array((int) $org->tipo_organizacion_id, self::CLUB_TIPOS, true)) {
            return null;
        }

        if (! $this->orgAccess->bypassesOrganizationScope($actor)) {
            $accessible = $this->orgAccess->accessibleOrganizationIds($actor);
            if (! in_array($orgId, $accessible, true)) {
                return null;
            }
        }

        return $org;
    }

    public function findRootInscripcion(Event $root, int $organizacionId): ?EventoInscripcion
    {
        return EventoInscripcion::query()
            ->where('evento_id', $root->id)
            ->where('tipo', 'club')
            ->where('organizacion_id', $organizacionId)
            ->first();
    }

    public function enrollClub(User $actor, Event $event): EventoInscripcion
    {
        $ctx = $this->assertClubDirectorContext($actor);
        $root = $this->resolveRoot($event);

        if (! $actor->can('view', $root)) {
            throw new AccessDeniedHttpException('No puedes ver este evento.');
        }

        if ($root->estado === Event::ESTADO_CANCELADO) {
            throw ValidationException::withMessages([
                'evento' => ['Este evento está cancelado.'],
            ]);
        }

        if (! $root->permite_inscripcion_club) {
            throw ValidationException::withMessages([
                'evento' => ['Este evento no permite inscripción de clubes.'],
            ]);
        }

        return DB::transaction(function () use ($actor, $root, $ctx) {
            $inscripcion = EventoInscripcion::query()->updateOrCreate(
                [
                    'evento_id' => $root->id,
                    'tipo' => 'club',
                    'organizacion_id' => $ctx['organizacion_id'],
                ],
                [
                    'persona_id' => null,
                    'estado' => EventoInscripcion::ESTADO_PENDIENTE_REVISION,
                    'inscrito_por' => $actor->id,
                ]
            );

            $this->applyInscripcionScore($root, $ctx['organizacion_id']);
            $this->conjuntoShare->inheritForClub($root, $ctx['organizacion_id'], $actor->id);

            return $inscripcion->fresh();
        });
    }

    public function inheritConjuntoSelections(Event $root, int $organizacionId, ?int $actorId = null): void
    {
        $this->conjuntoShare->inheritForClub($root, $organizacionId, $actorId);
    }

    public function applyInscripcionScore(Event $root, int $organizacionId): EventoCalificacion
    {
        [$puntos, $obs] = $this->resolveInscripcionPoints($root);

        return EventoCalificacion::query()->updateOrCreate(
            [
                'evento_id' => $root->id,
                'organizacion_id' => $organizacionId,
                'persona_id' => null,
                'calificado_por' => null,
            ],
            [
                'puntaje_obtenido' => $puntos,
                'observaciones' => $obs,
            ]
        );
    }

    /**
     * @return array{0: float, 1: string}
     */
    public function resolveInscripcionPoints(Event $root): array
    {
        $limite = $root->fecha_limite_inscripcion;
        $aTiempo = $root->puntos_inscripcion_a_tiempo !== null
            ? (float) $root->puntos_inscripcion_a_tiempo
            : 0.0;
        $fuera = $root->puntos_inscripcion_fuera_tiempo !== null
            ? (float) $root->puntos_inscripcion_fuera_tiempo
            : 0.0;

        if (! $limite) {
            return [$aTiempo, 'Inscripción a tiempo'];
        }

        if (Carbon::now()->lte($limite)) {
            return [$aTiempo, 'Inscripción a tiempo'];
        }

        return [$fuera, 'Inscripción fuera de tiempo'];
    }

    /**
     * @return array<string, mixed>
     */
    public function participationPayload(User $actor, Event $event): array
    {
        $ctx = $this->assertClubDirectorContext($actor);
        $root = $this->resolveRoot($event);

        if (! $actor->can('view', $root)) {
            throw new AccessDeniedHttpException('No puedes ver este evento.');
        }

        $inscripcion = $this->findRootInscripcion($root, $ctx['organizacion_id']);

        $root->loadMissing([
            'criterios',
            'hijos' => fn ($q) => $q->orderBy('orden')->orderBy('id'),
        ]);
        $this->eagerLoadTree($root, 6);

        $orgId = $ctx['organizacion_id'];
        $eventoIds = $this->collectEventIds($root);
        $calRows = EventoCalificacion::query()
            ->whereIn('evento_id', $eventoIds)
            ->where('organizacion_id', $orgId)
            ->whereNull('persona_id')
            ->with('detalles')
            ->orderBy('id')
            ->get();

        $calificaciones = $this->indexAggregatedCalificaciones($calRows, (int) $root->id);
        $obsDirector = EventoCalificacionObsDirector::query()
            ->where('organizacion_id', $orgId)
            ->whereIn('evento_id', $eventoIds)
            ->get()
            ->keyBy(fn (EventoCalificacionObsDirector $o) => (int) $o->evento_id);

        $calificaciones = $calificaciones->map(function (array $payload, int $eventoId) use ($obsDirector) {
            $obs = $obsDirector->get($eventoId);
            $payload['observaciones_director'] = $obs?->observaciones;
            $payload['observaciones_director_updated_at'] = $obs?->updated_at?->toIso8601String();

            return $payload;
        });

        $evidencias = EventoEvidencia::query()
            ->whereIn('evento_id', $eventoIds)
            ->where('organizacion_id', $orgId)
            ->with('file:id,name,path,mime_type,size')
            ->orderByDesc('id')
            ->get()
            ->groupBy('evento_id');

        $comprobantes = EventoValorComprobante::query()
            ->whereIn('evento_id', $eventoIds)
            ->where('organizacion_id', $orgId)
            ->with(['archivo', 'cuentaBancaria'])
            ->orderByDesc('id')
            ->get()
            ->groupBy(fn (EventoValorComprobante $row) => (int) $row->evento_id);

        $locked = $this->directorModificationsLocked($root);
        $rootCancelledForEvidence = $root->estado === Event::ESTADO_CANCELADO;
        $inscritos = EventoActividadParticipante::query()
            ->where('organizacion_id', $orgId)
            ->whereIn('evento_id', $eventoIds)
            ->selectRaw('evento_id, COUNT(*) as total')
            ->groupBy('evento_id')
            ->pluck('total', 'evento_id');
        $tree = $this->mapNode(
            $root,
            $calificaciones,
            $evidencias,
            $comprobantes,
            true,
            $locked,
            $inscritos,
            $rootCancelledForEvidence,
        );
        $progreso = $this->buildProgress($root, $calificaciones);

        $clubLogo = Club::query()
            ->where('organizacion_id', $orgId)
            ->value('logo');

        return [
            'evento' => $tree,
            'inscripcion' => $inscripcion
                ? [
                    'id' => $inscripcion->id,
                    'estado' => $inscripcion->estado,
                    'tipo' => $inscripcion->tipo,
                    'organizacion_id' => (int) $inscripcion->organizacion_id,
                    'total_declarado' => $inscripcion->total_declarado,
                    'observacion_revision' => $inscripcion->observacion_revision,
                    'puede_elegir_lote' => $inscripcion->estaAprobada()
                        && EventoTerreno::seleccionLoteAbiertaParaEvento((int) $root->id),
                    'created_at' => $inscripcion->created_at?->toIso8601String(),
                ]
                : null,
            'organizacion' => [
                'id' => $ctx['organizacion']->id,
                'nombre' => $ctx['organizacion']->nombre,
                'logo_url' => $this->publicFiles->url($clubLogo) ?? ($clubLogo ?: null),
            ],
            'progreso' => $progreso,
            'modificacion_bloqueada' => $locked,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createEvidencia(
        User $actor,
        Event $subevento,
        array $data,
        ?UploadedFile $archivo = null,
    ): EventoEvidencia {
        $ctx = $this->assertClubDirectorContext($actor);
        $root = $this->resolveRoot($subevento);
        $inscripcion = $this->findRootInscripcion($root, $ctx['organizacion_id']);

        if (! $actor->can('view', $root)) {
            throw new AccessDeniedHttpException('No puedes ver este evento.');
        }

        $this->assertDirectorCanSubmitEvidence($subevento);
        $this->assertDirectorCanEditEvidenceAfterScore($subevento, $ctx['organizacion_id']);

        if (! $subevento->requiere_evidencia) {
            throw ValidationException::withMessages([
                'evento' => ['Este subevento no requiere evidencia.'],
            ]);
        }

        $tipo = (string) ($data['tipo'] ?? '');
        $permitidos = array_values($subevento->tipos_evidencia ?? []);
        if (! in_array($tipo, $permitidos, true)) {
            throw ValidationException::withMessages([
                'tipo' => ['Tipo de evidencia no permitido para este subevento.'],
            ]);
        }

        $url = isset($data['url']) ? trim((string) $data['url']) : null;
        $fileId = isset($data['file_id']) ? (int) $data['file_id'] : null;

        if ($tipo === 'link') {
            if (! $url) {
                throw ValidationException::withMessages([
                    'url' => ['La URL es obligatoria para evidencias de tipo link.'],
                ]);
            }
            $fileId = null;
            $archivo = null;
        } else {
            if ($archivo) {
                $this->assertArchivoMatchesTipo($archivo, $tipo);
            } elseif ($fileId) {
                StoredFile::query()->findOrFail($fileId);
            } elseif (! $url) {
                throw ValidationException::withMessages([
                    'archivo' => ['Adjunta un archivo o indica una URL para esta evidencia.'],
                ]);
            }
        }

        $this->assertClubEvidenceQuota($subevento, $ctx['organizacion_id']);

        if ($tipo !== 'link' && $archivo) {
            $stored = $this->storeEvidenciaArchivo($subevento, $archivo, $actor);
            $fileId = (int) $stored->id;
            $url = url('storage/'.$stored->path);
        }

        return EventoEvidencia::query()->create([
            'evento_id' => $subevento->id,
            'organizacion_id' => $ctx['organizacion_id'],
            'persona_id' => null,
            'inscripcion_id' => $inscripcion?->id,
            'tipo' => $tipo,
            'titulo' => isset($data['titulo']) ? (trim((string) $data['titulo']) ?: null) : null,
            'descripcion' => isset($data['descripcion']) ? (trim((string) $data['descripcion']) ?: null) : null,
            'url' => $url ?: null,
            'file_id' => $fileId ?: null,
            'subido_por' => $actor->id,
            'estado' => ($data['estado'] ?? EventoEvidencia::ESTADO_ENVIADA) === EventoEvidencia::ESTADO_BORRADOR
                ? EventoEvidencia::ESTADO_BORRADOR
                : EventoEvidencia::ESTADO_ENVIADA,
        ])->load('file:id,name,path,mime_type,size');
    }

    /**
     * Observación del director de club sobre la calificación de los jueces.
     *
     * @return array<string, mixed>
     */
    public function saveDirectorObservacion(User $actor, Event $subevento, string $observaciones): array
    {
        $ctx = $this->assertClubDirectorContext($actor);
        $root = $this->resolveRoot($subevento);

        if (! $actor->can('view', $root)) {
            throw new AccessDeniedHttpException('No puedes ver este evento.');
        }

        if ($subevento->puntaje_desde_hijos) {
            throw ValidationException::withMessages([
                'evento' => ['Deja la observación en la actividad calificada, no en el nodo resumen.'],
            ]);
        }

        $this->assertDirectorCanAccess($subevento);

        if (! $subevento->es_calificable) {
            throw ValidationException::withMessages([
                'evento' => ['Solo puedes comentar actividades calificables.'],
            ]);
        }

        $orgId = $ctx['organizacion_id'];
        $hasScore = EventoCalificacion::query()
            ->where('evento_id', $subevento->id)
            ->where('organizacion_id', $orgId)
            ->whereNull('persona_id')
            ->exists();

        if (! $hasScore) {
            throw ValidationException::withMessages([
                'observaciones' => ['Aún no hay calificación de jueces para comentar.'],
            ]);
        }

        $texto = trim($observaciones);
        if ($texto === '') {
            throw ValidationException::withMessages([
                'observaciones' => ['La observación no puede estar vacía.'],
            ]);
        }

        $row = EventoCalificacionObsDirector::query()->updateOrCreate(
            [
                'evento_id' => $subevento->id,
                'organizacion_id' => $orgId,
            ],
            [
                'observaciones' => $texto,
                'creado_por' => $actor->id,
            ],
        );

        return [
            'evento_id' => (int) $row->evento_id,
            'organizacion_id' => (int) $row->organizacion_id,
            'observaciones_director' => $row->observaciones,
            'observaciones_director_updated_at' => $row->updated_at?->toIso8601String(),
        ];
    }

    private function assertArchivoMatchesTipo(UploadedFile $archivo, string $tipo): void
    {
        $mime = strtolower((string) ($archivo->getMimeType() ?: ''));
        $name = strtolower($archivo->getClientOriginalName());
        $ext = pathinfo($name, PATHINFO_EXTENSION);

        $ok = match ($tipo) {
            'pdf' => str_contains($mime, 'pdf') || $ext === 'pdf',
            'imagen' => str_starts_with($mime, 'image/')
                || in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp'], true),
            'audio' => str_starts_with($mime, 'audio/')
                || in_array($ext, ['mp3', 'wav', 'ogg', 'm4a', 'aac', 'flac', 'webm', 'oga', 'opus'], true)
                || (in_array($mime, ['application/octet-stream', 'binary/octet-stream'], true)
                    && in_array($ext, ['mp3', 'wav', 'ogg', 'm4a', 'aac', 'flac', 'webm', 'oga', 'opus'], true)),
            'video' => str_starts_with($mime, 'video/')
                || in_array($ext, ['mp4', 'webm', 'mov', 'avi', 'mkv', 'm4v'], true)
                || (in_array($mime, ['application/octet-stream', 'binary/octet-stream'], true)
                    && in_array($ext, ['mp4', 'webm', 'mov', 'avi', 'mkv', 'm4v'], true)),
            default => false,
        };

        if (! $ok) {
            throw ValidationException::withMessages([
                'archivo' => ["El archivo no corresponde al tipo de evidencia \"{$tipo}\"."],
            ]);
        }
    }

    private function storeEvidenciaArchivo(Event $subevento, UploadedFile $archivo, User $actor): StoredFile
    {
        $stored = $this->imageOptimizer->store($archivo, "evidencias/{$subevento->id}", 'evd');

        return StoredFile::query()->create([
            'name' => $archivo->getClientOriginalName(),
            'path' => $stored->path,
            'size' => $stored->size,
            'mime_type' => $stored->mime,
            'hash' => $stored->hash,
            'uploaded_by' => $actor->id,
        ]);
    }

    public function deleteEvidencia(User $actor, EventoEvidencia $evidencia): void
    {
        $ctx = $this->assertClubDirectorContext($actor);
        if ((int) $evidencia->organizacion_id !== $ctx['organizacion_id']) {
            throw new AccessDeniedHttpException('No puedes eliminar esta evidencia.');
        }

        $actividad = Event::query()->find($evidencia->evento_id);
        if ($actividad) {
            $this->assertDirectorCanSubmitEvidence($actividad);
            $this->assertDirectorCanEditEvidenceAfterScore($actividad, $ctx['organizacion_id']);
        }

        $evidencia->delete();
    }

    private function clubEvidenceQuery(int $eventoId, int $organizacionId)
    {
        return EventoEvidencia::query()
            ->where('evento_id', $eventoId)
            ->where('organizacion_id', $organizacionId)
            ->where(function ($query) {
                $query->whereNull('titulo')
                    ->orWhere('titulo', '!=', EventoEvidencia::TITULO_FOTO_JUEZ);
            });
    }

    private function assertClubEvidenceQuota(Event $subevento, int $organizacionId): void
    {
        $limit = $subevento->evidenceLimit();
        $existing = $this->clubEvidenceQuery((int) $subevento->id, $organizacionId)
            ->orderBy('id')
            ->get();

        if ($existing->count() < $limit) {
            return;
        }

        if ($limit === 1) {
            foreach ($existing as $row) {
                $row->delete();
            }

            return;
        }

        throw ValidationException::withMessages([
            'evidencia' => ["Este evento admite como máximo {$limit} evidencias."],
        ]);
    }

    /**
     * Enrollment status for list cards.
     *
     * @param  list<int>  $eventIds
     * @return array<int, bool>
     */
    public function enrolledMap(User $actor, array $eventIds): array
    {
        if ($eventIds === []) {
            return [];
        }

        try {
            $ctx = $this->assertClubDirectorContext($actor);
        } catch (\Throwable) {
            return [];
        }

        $rows = EventoInscripcion::query()
            ->whereIn('evento_id', $eventIds)
            ->where('tipo', 'club')
            ->where('organizacion_id', $ctx['organizacion_id'])
            ->where('estado', '!=', EventoInscripcion::ESTADO_BORRADOR)
            ->pluck('evento_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $map = [];
        foreach ($eventIds as $id) {
            $map[(int) $id] = in_array((int) $id, $rows, true);
        }

        return $map;
    }

    public function resolveRoot(Event $event): Event
    {
        $current = $event;
        $guard = 0;
        while ($current->evento_padre_id && $guard < 20) {
            $current = $current->padre ?? Event::query()->findOrFail($current->evento_padre_id);
            $guard++;
        }

        return $current;
    }

    private function activeRoleName(User $actor): ?string
    {
        if (! $actor->active_rol_id) {
            return null;
        }

        $role = Role::query()->find($actor->active_rol_id);

        return $role?->name;
    }

    private function eagerLoadTree(Event $event, int $depth): void
    {
        if ($depth <= 0) {
            return;
        }

        $event->loadMissing([
            'criterios' => fn ($q) => $q->orderByPivot('orden'),
            'tipoEvento:id,nombre,slug,color,icono',
            'categoriaSubevento:id,nombre,slug,color,icono,maneja_puntos,maneja_fecha_inicio,maneja_fecha_fin',
            'jueces:id,name,email',
            'supervisores:id,name,email',
            'archivos.file',
            'cuentasBancarias.qrFile',
            'cuentasBancarias.logoFile',
            'cuentaBancaria.qrFile',
            'cuentaBancaria.logoFile',
            'hijos' => fn ($q) => $q->orderBy('orden')->orderBy('id'),
        ]);

        foreach ($event->hijos as $hijo) {
            $this->eagerLoadTree($hijo, $depth - 1);
        }
    }

    /**
     * @return list<int>
     */
    private function collectEventIds(Event $event): array
    {
        $ids = [(int) $event->id];
        foreach ($event->hijos ?? [] as $hijo) {
            $ids = array_merge($ids, $this->collectEventIds($hijo));
        }

        return $ids;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $calificaciones
     * @param  Collection<int, Collection<int, EventoEvidencia>>  $evidencias
     * @param  Collection<int, Collection<int, EventoValorComprobante>>  $comprobantes
     * @return array<string, mixed>
     */
    private function mapNode(
        Event $event,
        $calificaciones,
        $evidencias,
        $comprobantes,
        bool $isRoot,
        bool $modificacionBloqueada,
        $inscritos,
        bool $rootCancelledForEvidence = false,
    ): array {
        $nodeLocked = $modificacionBloqueada
            || $event->locksDirectorModifications()
            || $event->locksDirectorAfterDeadline();
        $evidenceLocked = $rootCancelledForEvidence || $event->locksDirectorEvidence();

        $hijos = $event->isPreparationLockedForParticipants()
            ? []
            : ($event->hijos ?? collect())
                ->reject(fn (Event $hijo) => $hijo->isHiddenFromParticipants())
                ->map(fn (Event $hijo) => $this->mapNode(
                    $hijo,
                    $calificaciones,
                    $evidencias,
                    $comprobantes,
                    false,
                    $modificacionBloqueada,
                    $inscritos,
                    $rootCancelledForEvidence,
                ))
                ->values()
                ->all();

        $calPayload = $calificaciones->get((int) $event->id);
        $evs = $evidencias->get($event->id) ?? $evidencias->get((int) $event->id) ?? collect();
        $tipo = $event->relationLoaded('tipoEvento') ? $event->tipoEvento : null;
        $categoria = $event->relationLoaded('categoriaSubevento') ? $event->categoriaSubevento : null;

        $calificacion = is_array($calPayload)
            ? $calPayload
            : ($event->puntaje_desde_hijos ? $this->rollupCalificacionFromChildren($hijos) : null);

        $node = [
            'id' => $event->id,
            'name' => $event->name,
            'orden' => (int) ($event->orden ?? 0),
            'descripcion' => $event->descripcion,
            'reglas' => $event->reglas,
            'estado' => $event->estado,
            'permite_inscripcion_club' => (bool) $event->permite_inscripcion_club,
            'image_url' => $this->publicFiles->url($event->image_url) ?? $event->image_url,
            'icono' => $event->icono,
            'color' => $event->color,
            'icono_tamano' => $event->icono_tamano !== null ? (int) $event->icono_tamano : null,
            'banner_url' => $this->publicFiles->url($event->banner_url) ?? $event->banner_url,
            'archivos' => app(EventArchivoService::class)->list($event),
            'evento_padre_id' => $event->evento_padre_id,
            'es_calificable' => (bool) $event->es_calificable,
            'puntaje_maximo' => $event->puntaje_maximo !== null ? (float) $event->puntaje_maximo : null,
            'puntaje_desde_hijos' => (bool) $event->puntaje_desde_hijos,
            'puntaje_por_participar' => (bool) $event->puntaje_por_participar,
            'criterios_compartidos' => $event->criterios_compartidos !== false,
            'requiere_evidencia' => (bool) $event->requiere_evidencia,
            'permite_varias_evidencias' => (bool) $event->permite_varias_evidencias,
            'max_evidencias' => $event->evidenceLimit(),
            'requiere_inscripcion' => $this->controlsParticipants($event),
            'inscrito' => (int) ($inscritos[(int) $event->id] ?? $inscritos[(string) $event->id] ?? 0) > 0,
            'tipos_evidencia' => array_values($event->tipos_evidencia ?? []),
            'maneja_fecha_fin' => (bool) $event->maneja_fecha_fin,
            'permite_editar_despues_fin' => (bool) $event->permite_editar_despues_fin,
            'maneja_penalizaciones' => (bool) $event->maneja_penalizaciones,
            'puntos_penalizacion' => $event->puntos_penalizacion !== null
                ? (float) $event->puntos_penalizacion
                : null,
            'reglas_penalizacion' => $event->reglas_penalizacion,
            'premia_puestos' => (bool) $event->premia_puestos,
            'puntos_puesto_1' => $event->puntos_puesto_1 !== null ? (float) $event->puntos_puesto_1 : null,
            'puntos_puesto_2' => $event->puntos_puesto_2 !== null ? (float) $event->puntos_puesto_2 : null,
            'puntos_puesto_3' => $event->puntos_puesto_3 !== null ? (float) $event->puntos_puesto_3 : null,
            'tiempo_estimado_minutos' => $event->tiempo_estimado_minutos !== null
                ? (int) $event->tiempo_estimado_minutos
                : null,
            'requiere_puesto_entrega' => (bool) $event->requiere_puesto_entrega,
            'requiere_tiempo_entrega' => (bool) $event->requiere_tiempo_entrega,
            'criterio_tiempo' => $event->criterio_tiempo,
            'modo_captura_tiempo' => $event->modo_captura_tiempo,
            'resultado_esperado' => $event->resultado_esperado !== null ? (int) $event->resultado_esperado : null,
            'resultado_esperado_etiqueta' => $event->resultado_esperado_etiqueta,
            'mostrar_resultados_participantes' => $event->mostrar_resultados_participantes !== false,
            'visibilidad_director' => EventDirectorInfoVisibility::normalize($event->visibilidad_director),
            'participantes_min' => $event->participantes_min !== null ? (int) $event->participantes_min : null,
            'participantes_max' => $event->participantes_max !== null ? (int) $event->participantes_max : null,
            'permite_inscribir_no_participantes' => (bool) $event->permite_inscribir_no_participantes,
            'fecha_limite_inscripcion' => $event->fecha_limite_inscripcion?->toIso8601String(),
            'participantes_genero' => $event->participantes_genero,
            'participantes_min_m' => $event->participantes_min_m !== null ? (int) $event->participantes_min_m : null,
            'participantes_max_m' => $event->participantes_max_m !== null ? (int) $event->participantes_max_m : null,
            'participantes_min_f' => $event->participantes_min_f !== null ? (int) $event->participantes_min_f : null,
            'participantes_max_f' => $event->participantes_max_f !== null ? (int) $event->participantes_max_f : null,
            'es_conjunto' => (bool) $event->es_conjunto,
            'nivel_conjunto' => $event->nivel_conjunto,
            'rol_conjunto' => $event->rol_conjunto,
            'requiere_pago' => (bool) $event->requiere_pago,
            'precio' => $event->precio !== null ? (float) $event->precio : null,
            'metodo_pago' => $event->metodo_pago,
            ...$this->cuentasBancarias->eventAccountsPayload($event),
            'comprobantes' => ($comprobantes->get((int) $event->id) ?? collect())
                ->map(fn (EventoValorComprobante $row) => $this->valorComprobantePayload($row))
                ->values()
                ->all(),
            'starts_at' => $event->starts_at?->toIso8601String(),
            'ends_at' => $event->ends_at?->toIso8601String(),
            'tipo_evento' => $tipo ? [
                'id' => (int) $tipo->id,
                'nombre' => $tipo->nombre,
                'slug' => $tipo->slug,
                'color' => $tipo->color,
                'icono' => $tipo->icono,
            ] : null,
            'categoria_subevento' => $categoria ? [
                'id' => (int) $categoria->id,
                'nombre' => $categoria->nombre,
                'slug' => $categoria->slug,
                'color' => $categoria->color,
                'icono' => $categoria->icono,
            ] : null,
            'jueces' => $event->relationLoaded('jueces')
                ? $event->jueces->map(fn ($u) => [
                    'id' => (int) $u->id,
                    'name' => $u->name,
                    'email' => $u->email,
                ])->values()->all()
                : [],
            'supervisores' => $event->relationLoaded('supervisores')
                ? $event->supervisores->map(fn ($u) => [
                    'id' => (int) $u->id,
                    'name' => $u->name,
                    'email' => $u->email,
                ])->values()->all()
                : [],
            'criterios' => $event->relationLoaded('criterios')
                ? $event->criterios->map(fn ($c) => [
                    'id' => $c->id,
                    'nombre' => $c->nombre,
                    'descripcion' => $c->descripcion,
                    'puntos' => (float) $c->pivot->puntos,
                    'orden' => (int) $c->pivot->orden,
                    'juez_id' => $c->pivot->juez_id !== null ? (int) $c->pivot->juez_id : null,
                ])->values()->all()
                : [],
            'calificacion' => $calificacion,
            'evidencias' => $evs->map(fn (EventoEvidencia $e) => $this->evidenciaPayload($e))->values()->all(),
            'modificacion_bloqueada' => $nodeLocked,
            'evidencia_bloqueada' => $evidenceLocked,
            'is_root' => $isRoot,
            'hijos' => $hijos,
        ];

        return EventDirectorInfoVisibility::redactPayload($node);
    }

    /**
     * @return array<string, mixed>
     */
    private function calificacionNodePayload(EventoCalificacion $cal): array
    {
        return $this->calificacionAggregator->singlePayload($cal, false);
    }

    /**
     * @param  Collection<int, EventoCalificacion>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private function indexAggregatedCalificaciones($rows, int $rootId)
    {
        $eventoIds = $rows->pluck('evento_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $events = Event::query()
            ->whereIn('id', $eventoIds)
            ->get([
                'id',
                'criterios_compartidos',
                'puntaje_por_participar',
                'puntaje_maximo',
                'maneja_fecha_fin',
                'ends_at',
                'permite_editar_despues_fin',
                'maneja_penalizaciones',
                'puntos_penalizacion',
            ])
            ->keyBy('id');

        return $rows
            ->groupBy(fn (EventoCalificacion $c) => (int) $c->evento_id)
            ->map(function ($group, $eventoId) use ($rootId, $events) {
                $group = collect($group)->values();
                if ((int) $eventoId === $rootId) {
                    $inscripcion = $group->first(fn (EventoCalificacion $c) => $c->calificado_por === null)
                        ?? $group->sortByDesc('id')->first();

                    return $inscripcion
                        ? $this->calificacionAggregator->singlePayload($inscripcion, false)
                        : null;
                }

                $event = $events->get((int) $eventoId);
                if ($event && ! $event->usesSharedCriteria()) {
                    $eventHasCriteria = $event->relationLoaded('criterios')
                        ? $event->criterios->isNotEmpty()
                        : $event->criterios()->exists();
                    if (! $eventHasCriteria) {
                        $latest = $group
                            ->filter(fn (EventoCalificacion $c) => $c->calificado_por !== null)
                            ->sortByDesc('id')
                            ->first();

                        return $latest
                            ? $this->calificacionAggregator->singlePayload($latest, false)
                            : null;
                    }

                    $orgId = (int) ($group->first()?->organizacion_id ?? 0);
                    $submittedAt = EventoEvidencia::query()
                        ->enviadas()
                        ->where('evento_id', $event->id)
                        ->where('organizacion_id', $orgId)
                        ->max('created_at');
                    $submitted = $submittedAt ? Carbon::parse($submittedAt) : null;
                    $penalty = $event->lateSubmissionPenaltyPoints($submitted);
                    $bonus = max(0.0, $event->participationBasePoints() - $penalty);

                    return $this->calificacionAggregator->composedPayload($group, $bonus);
                }

                return $this->calificacionAggregator->averagePayload($group);
            })
            ->filter()
            ->mapWithKeys(fn ($payload, $eventoId) => [(int) $eventoId => $payload]);
    }

    /**
     * Suma las calificaciones de hojas (o rollups hijos) para padres con puntaje_desde_hijos.
     *
     * @param  list<array<string, mixed>>  $hijos
     * @return array<string, mixed>|null
     */
    private function rollupCalificacionFromChildren(array $hijos): ?array
    {
        $sum = 0.0;
        $scoredLeaves = 0;
        $totalLeaves = 0;
        $latest = null;

        $walk = function (array $node) use (&$walk, &$sum, &$scoredLeaves, &$totalLeaves, &$latest): void {
            $childNodes = is_array($node['hijos'] ?? null) ? $node['hijos'] : [];
            $isAggregator = ! empty($node['puntaje_desde_hijos']);
            $isLeafScoreable = ! empty($node['es_calificable']) && ! $isAggregator;

            if ($isLeafScoreable) {
                $totalLeaves++;
                $cal = is_array($node['calificacion'] ?? null) ? $node['calificacion'] : null;
                if ($cal) {
                    $scoredLeaves++;
                    $sum += (float) ($cal['puntaje_obtenido'] ?? 0);
                    $updated = $cal['updated_at'] ?? null;
                    if ($updated && ($latest === null || strcmp((string) $updated, (string) $latest) > 0)) {
                        $latest = $updated;
                    }
                }

                return;
            }

            foreach ($childNodes as $hijo) {
                if (is_array($hijo)) {
                    $walk($hijo);
                }
            }
        };

        foreach ($hijos as $hijo) {
            $walk($hijo);
        }

        if ($scoredLeaves <= 0) {
            return null;
        }

        $parcial = $scoredLeaves < $totalLeaves;

        return [
            'id' => null,
            'puntaje_obtenido' => round($sum, 2),
            'observaciones' => $parcial
                ? 'Parcial: suma de subeventos calificados'
                : 'Suma de subeventos',
            'calificado_por' => null,
            'updated_at' => $latest,
            'es_agregado' => true,
            'es_promedio' => false,
            'jueces_count' => 0,
            'aportes' => [],
            'observaciones_director' => null,
            'observaciones_director_updated_at' => null,
            'detalles' => [],
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $calificaciones
     * @return array<string, mixed>
     */
    private function buildProgress(Event $root, $calificaciones): array
    {
        $inscripcionPts = 0.0;
        $rootCal = $calificaciones->get((int) $root->id);
        if (is_array($rootCal)) {
            $inscripcionPts = (float) ($rootCal['puntaje_obtenido'] ?? 0);
        }

        $subPts = 0.0;
        $subMax = 0.0;
        $this->accumulateSubProgress($root, $calificaciones, $subPts, $subMax);

        $inscripcionMax = max(
            (float) ($root->puntos_inscripcion_a_tiempo ?? 0),
            (float) ($root->puntos_inscripcion_fuera_tiempo ?? 0),
        );

        return [
            'puntos_inscripcion' => $inscripcionPts,
            'puntos_inscripcion_max' => $inscripcionMax,
            'puntos_subeventos' => $subPts,
            'puntos_subeventos_max' => $subMax,
            'puntos_total' => $inscripcionPts + $subPts,
            'puntos_total_max' => $inscripcionMax + $subMax,
            'observacion_inscripcion' => is_array($rootCal) ? ($rootCal['observaciones'] ?? null) : null,
        ];
    }

    /**
     * Solo cuenta hojas calificables (excluye nodos que solo agregan puntaje de hijos).
     *
     * @param  Collection<int, array<string, mixed>>  $calificaciones
     */
    private function accumulateSubProgress(Event $event, $calificaciones, float &$subPts, float &$subMax): void
    {
        foreach ($event->hijos ?? [] as $hijo) {
            if ($hijo->isHiddenFromParticipants() || $hijo->isPreparationLockedForParticipants()) {
                continue;
            }

            if ($hijo->puntaje_desde_hijos) {
                $this->accumulateSubProgress($hijo, $calificaciones, $subPts, $subMax);

                continue;
            }

            if (
                $hijo->clubCanAccessParticipation()
                && $hijo->es_calificable
                && $hijo->puntaje_maximo !== null
            ) {
                $subMax += (float) $hijo->puntaje_maximo;
                $cal = $calificaciones->get((int) $hijo->id);
                if (is_array($cal)) {
                    $subPts += (float) ($cal['puntaje_obtenido'] ?? 0);
                }
            }

            $this->accumulateSubProgress($hijo, $calificaciones, $subPts, $subMax);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function evidenciaPayload(EventoEvidencia $e): array
    {
        return [
            'id' => $e->id,
            'evento_id' => $e->evento_id,
            'organizacion_id' => $e->organizacion_id,
            'persona_id' => $e->persona_id,
            'inscripcion_id' => $e->inscripcion_id,
            'tipo' => $e->tipo,
            'titulo' => $e->titulo,
            'descripcion' => $e->descripcion,
            'url' => $e->url,
            'file_id' => $e->file_id,
            'file' => $e->relationLoaded('file') && $e->file
                ? [
                    'id' => $e->file->id,
                    'name' => $e->file->name,
                    'path' => $e->file->path,
                    'mime_type' => $e->file->mime_type,
                    'size' => $e->file->size,
                ]
                : null,
            'estado' => $e->estado,
            'created_at' => $e->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function valorComprobantePayload(EventoValorComprobante $comprobante): array
    {
        $comprobante->loadMissing(['archivo', 'cuentaBancaria']);
        $cuenta = $comprobante->cuentaBancaria;

        return [
            'id' => (int) $comprobante->id,
            'evento_id' => (int) $comprobante->evento_id,
            'organizacion_id' => (int) $comprobante->organizacion_id,
            'valor' => (float) $comprobante->valor,
            'cuenta_bancaria_id' => $comprobante->cuenta_bancaria_id
                ? (int) $comprobante->cuenta_bancaria_id
                : null,
            'cuenta_bancaria' => $cuenta ? [
                'id' => (int) $cuenta->id,
                'nombre' => $cuenta->nombre,
                'banco' => $cuenta->banco,
                'tipo_cuenta' => $cuenta->tipo_cuenta,
                'numero_cuenta' => $cuenta->numero_cuenta,
                'titular' => $cuenta->titular,
            ] : null,
            'estado' => $comprobante->estado,
            'observacion' => $comprobante->observacion,
            'archivo_url' => $comprobante->archivo?->path
                ? Storage::disk('public')->url($comprobante->archivo->path)
                : null,
            'archivo_nombre' => $comprobante->archivo?->name,
            'mime_type' => $comprobante->archivo?->mime_type,
            'created_at' => $comprobante->created_at?->toIso8601String(),
        ];
    }

    public function storeValorComprobante(
        User $actor,
        Event $evento,
        UploadedFile $archivo,
        float $valor,
        ?int $cuentaBancariaId = null,
    ): EventoValorComprobante {
        $ctx = $this->assertClubDirectorContext($actor);
        $this->assertDirectorCanSubmitValorComprobante($actor, $evento);
        $cuentaId = $this->cuentasBancarias->assertAccountForEvent($evento, $cuentaBancariaId);
        $file = $this->storeValorComprobanteFile($archivo, (int) $evento->id, $actor->id);

        return EventoValorComprobante::query()->create([
            'evento_id' => $evento->id,
            'organizacion_id' => $ctx['organizacion_id'],
            'file_id' => $file->id,
            'valor' => $valor,
            'cuenta_bancaria_id' => $cuentaId,
            'estado' => EventoValorComprobante::ESTADO_PENDIENTE,
            'subido_por' => $actor->id,
        ])->load(['archivo', 'cuentaBancaria']);
    }

    public function replaceValorComprobante(
        User $actor,
        EventoValorComprobante $comprobante,
        UploadedFile $archivo,
        float $valor,
        ?int $cuentaBancariaId = null,
    ): EventoValorComprobante {
        $comprobante->loadMissing(['evento', 'archivo']);
        $ctx = $this->assertClubDirectorContext($actor);
        if ((int) $comprobante->organizacion_id !== $ctx['organizacion_id']) {
            throw new AccessDeniedHttpException('No puedes modificar este comprobante.');
        }
        $evento = $comprobante->evento;
        if (! $evento) {
            throw ValidationException::withMessages([
                'comprobante' => ['El comprobante no tiene evento.'],
            ]);
        }
        $this->assertDirectorCanSubmitValorComprobante($actor, $evento);
        if ($comprobante->estado === EventoValorComprobante::ESTADO_APROBADO) {
            throw ValidationException::withMessages([
                'comprobante' => ['Un comprobante aprobado no se puede reemplazar.'],
            ]);
        }

        $oldFile = $comprobante->archivo;
        $newFile = $this->storeValorComprobanteFile($archivo, (int) $evento->id, $actor->id);
        $cuentaId = $this->cuentasBancarias->assertAccountForEvent(
            $evento,
            $cuentaBancariaId ?? $comprobante->cuenta_bancaria_id,
        );

        $comprobante->update([
            'file_id' => $newFile->id,
            'valor' => $valor,
            'cuenta_bancaria_id' => $cuentaId,
            'estado' => EventoValorComprobante::ESTADO_PENDIENTE,
            'observacion' => null,
        ]);

        if ($oldFile) {
            Storage::disk('public')->delete($oldFile->path);
            $oldFile->delete();
        }

        return $comprobante->fresh(['archivo', 'cuentaBancaria', 'evento']);
    }

    public function deleteValorComprobante(User $actor, EventoValorComprobante $comprobante): void
    {
        $comprobante->loadMissing(['evento', 'archivo']);
        $ctx = $this->assertClubDirectorContext($actor);
        if ((int) $comprobante->organizacion_id !== $ctx['organizacion_id']) {
            throw new AccessDeniedHttpException('No puedes eliminar este comprobante.');
        }
        $evento = $comprobante->evento;
        if ($evento) {
            $this->assertDirectorCanSubmitValorComprobante($actor, $evento);
        }
        if ($comprobante->estado === EventoValorComprobante::ESTADO_APROBADO) {
            throw ValidationException::withMessages([
                'comprobante' => ['Un comprobante aprobado no se puede eliminar.'],
            ]);
        }

        $oldFile = $comprobante->archivo;
        $comprobante->delete();
        if ($oldFile) {
            Storage::disk('public')->delete($oldFile->path);
            $oldFile->delete();
        }
    }

    private function assertDirectorCanSubmitValorComprobante(User $actor, Event $evento): void
    {
        $root = $this->resolveRoot($evento);
        if (! $actor->can('view', $root)) {
            throw new AccessDeniedHttpException('No puedes ver este evento.');
        }
        if (! $this->eventHasAssociatedValue($evento)) {
            throw ValidationException::withMessages([
                'evento' => ['Este subevento no tiene un valor para consignar.'],
            ]);
        }
        if ($evento->isClosedOrCancelled() || $root->isClosedOrCancelled()) {
            throw ValidationException::withMessages([
                'evento' => ['Este evento está cerrado y ya no admite comprobantes.'],
            ]);
        }
    }

    private function eventHasAssociatedValue(Event $evento): bool
    {
        return (bool) $evento->requiere_pago || $evento->precio !== null;
    }

    private function storeValorComprobanteFile(UploadedFile $archivo, int $eventoId, int $actorId): StoredFile
    {
        $mime = $archivo->getMimeType() ?? '';
        if (! str_starts_with($mime, 'image/') && $mime !== 'application/pdf') {
            throw ValidationException::withMessages([
                'archivo' => ['Solo se permiten imágenes o PDF.'],
            ]);
        }

        $stored = $this->imageOptimizer->store($archivo, "comprobantes/evento-{$eventoId}", 'comp');

        return StoredFile::query()->create([
            'name' => $archivo->getClientOriginalName(),
            'path' => $stored->path,
            'size' => $stored->size,
            'mime_type' => $stored->mime,
            'hash' => $stored->hash,
            'uploaded_by' => $actorId,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function activityRoster(User $actor, Event $actividad): array
    {
        $ctx = $this->assertClubDirectorContext($actor);
        $root = $this->resolveRoot($actividad);
        if (! $actor->can('view', $root)) {
            throw new AccessDeniedHttpException('No puedes ver este evento.');
        }
        if (! $this->controlsParticipants($actividad)) {
            throw ValidationException::withMessages([
                'actividad' => ['Esta actividad no tiene control de participantes.'],
            ]);
        }

        $orgId = $ctx['organizacion_id'];
        if ($actividad->es_conjunto) {
            $this->conjuntoShare->inheritForClub($root, $orgId, $actor->id);
        }
        $selectedIds = EventoActividadParticipante::query()
            ->where('evento_id', $actividad->id)
            ->where('organizacion_id', $orgId)
            ->pluck('persona_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $candidatos = $this->eligibleActivityMembers($root, $actividad, $orgId);
        $locked = $this->directorModificationsLocked($root)
            || $actividad->locksDirectorModifications()
            || $actividad->locksDirectorAfterDeadline()
            || $actividad->locksRosterAfterEnrollmentDeadline();

        return [
            'actividad' => $this->activityRosterConfig($actividad),
            'seleccionados' => $selectedIds,
            'bloqueada' => $locked,
            'inscripcion_cerrada' => $actividad->locksRosterAfterEnrollmentDeadline(),
            'candidatos' => $candidatos->map(function (array $row) use ($selectedIds) {
                $row['seleccionado'] = in_array((int) $row['id'], $selectedIds, true);

                return $row;
            })->values()->all(),
        ];
    }

    /**
     * @param  list<int>  $personaIds
     * @return array<string, mixed>
     */
    public function syncActivityRoster(User $actor, Event $actividad, array $personaIds): array
    {
        $ctx = $this->assertClubDirectorContext($actor);
        $root = $this->resolveRoot($actividad);
        if (! $actor->can('view', $root)) {
            throw new AccessDeniedHttpException('No puedes ver este evento.');
        }
        if (! $this->controlsParticipants($actividad)) {
            throw ValidationException::withMessages([
                'actividad' => ['Esta actividad no tiene control de participantes.'],
            ]);
        }

        $this->assertDirectorCanModify($actividad);
        $this->assertRosterEnrollmentOpen($actividad);

        $orgId = $ctx['organizacion_id'];
        $personaIds = array_values(array_unique(array_map('intval', $personaIds)));
        $eligible = $this->eligibleActivityMembers($root, $actividad, $orgId)->keyBy('id');

        foreach ($personaIds as $personaId) {
            if (! $eligible->has($personaId)) {
                throw ValidationException::withMessages([
                    'persona_ids' => ['Hay integrantes que no puedes inscribir en esta actividad.'],
                ]);
            }
        }

        $this->assertRosterCounts($actividad, $personaIds, $eligible);

        DB::transaction(function () use ($root, $actividad, $orgId, $personaIds, $actor) {
            $this->conjuntoShare->syncRoster($root, $actividad, $personaIds, $orgId, $actor->id);
        });

        return $this->activityRoster($actor, $actividad);
    }

    private function controlsParticipants(Event $actividad): bool
    {
        return $actividad->participantes_min !== null
            || $actividad->participantes_max !== null
            || (bool) $actividad->permite_inscribir_no_participantes
            || $actividad->participantes_genero !== null
            || $actividad->participantes_min_m !== null
            || $actividad->participantes_max_m !== null
            || $actividad->participantes_min_f !== null
            || $actividad->participantes_max_f !== null;
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function eligibleActivityMembers(Event $root, Event $actividad, int $organizacionId): Collection
    {
        $scopeOrgIds = $this->conjuntoShare->scopeOrganizationIds($actividad, $organizacionId);
        $rol = $actividad->es_conjunto ? $this->conjuntoShare->normalizedRol($actividad->rol_conjunto) : null;

        $memberships = PersonaOrganizacion::query()
            ->with('organizacion:id,nombre')
            ->whereIn('organizacion_id', $scopeOrgIds === [] ? [0] : $scopeOrgIds)
            ->where('estado', true)
            ->when($rol !== null, function ($query) use ($rol) {
                $query->whereHas('rolesAsignados.rol', fn ($q) => $q->where('name', $rol));
            })
            ->get();

        $orgNamesByPersona = [];
        foreach ($memberships as $membership) {
            $personaId = (int) $membership->persona_id;
            $orgName = $membership->organizacion?->nombre;
            if (! isset($orgNamesByPersona[$personaId])) {
                $orgNamesByPersona[$personaId] = [];
            }
            if ($orgName) {
                $orgNamesByPersona[$personaId][$orgName] = $orgName;
            }
        }

        $personaIds = array_keys($orgNamesByPersona);

        $inscritosEvento = [];
        $inscripcion = $this->findRootInscripcion($root, $organizacionId);
        if ($inscripcion) {
            $inscritosEvento = EventoInscripcionPersona::query()
                ->where('inscripcion_id', $inscripcion->id)
                ->whereIn('tipo', [
                    EventoInscripcionPersona::TIPO_MIEMBRO,
                    EventoInscripcionPersona::TIPO_DIRECTIVA,
                ])
                ->where('estado', '!=', EventoInscripcionPersona::ESTADO_CANCELADA)
                ->pluck('persona_id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        $allowNonEnrolled = (bool) $actividad->permite_inscribir_no_participantes
            || (bool) $actividad->es_conjunto;
        $genero = $actividad->participantes_genero;

        return Persona::query()
            ->whereIn('id', $personaIds === [] ? [0] : $personaIds)
            ->orderBy('apellido1')
            ->orderBy('nombre1')
            ->get()
            ->map(function (Persona $persona) use ($inscritosEvento, $allowNonEnrolled, $genero, $orgNamesByPersona) {
                $sexo = $this->normalizeSexo($persona->sexo);
                $inscrito = in_array((int) $persona->id, $inscritosEvento, true);
                $eligible = $allowNonEnrolled || $inscrito;
                if ($genero === 'M' && $sexo !== 'M') {
                    $eligible = false;
                }
                if ($genero === 'F' && $sexo !== 'F') {
                    $eligible = false;
                }

                return [
                    'id' => (int) $persona->id,
                    'nombre' => $persona->full_name,
                    'sexo' => $sexo,
                    'organizacion' => implode(' · ', array_values($orgNamesByPersona[(int) $persona->id] ?? [])),
                    'inscrito_evento' => $inscrito,
                    'elegible' => $eligible,
                ];
            })
            ->filter(fn (array $row) => $row['elegible'])
            ->values();
    }

    /**
     * @param  list<int>  $personaIds
     * @param  Collection<int, array<string, mixed>>  $eligible
     */
    private function assertRosterCounts(Event $actividad, array $personaIds, Collection $eligible): void
    {
        $selected = $eligible->only($personaIds);
        $count = count($personaIds);
        $countM = $selected->where('sexo', 'M')->count();
        $countF = $selected->where('sexo', 'F')->count();
        $genero = $actividad->participantes_genero;

        if ($genero === 'M' && $countF > 0) {
            throw ValidationException::withMessages([
                'persona_ids' => ['Esta actividad solo admite integrantes masculinos.'],
            ]);
        }
        if ($genero === 'F' && $countM > 0) {
            throw ValidationException::withMessages([
                'persona_ids' => ['Esta actividad solo admite integrantes femeninos.'],
            ]);
        }

        if ($genero === 'mixto') {
            $minM = $actividad->participantes_min_m !== null ? (int) $actividad->participantes_min_m : 0;
            $maxM = $actividad->participantes_max_m !== null ? (int) $actividad->participantes_max_m : null;
            $minF = $actividad->participantes_min_f !== null ? (int) $actividad->participantes_min_f : 0;
            $maxF = $actividad->participantes_max_f !== null ? (int) $actividad->participantes_max_f : null;
            if ($minM > 0 && $countM < $minM) {
                throw ValidationException::withMessages([
                    'persona_ids' => ["Debes inscribir al menos {$minM} integrantes masculinos."],
                ]);
            }
            if ($maxM !== null && $countM > $maxM) {
                throw ValidationException::withMessages([
                    'persona_ids' => ["No puedes inscribir más de {$maxM} integrantes masculinos."],
                ]);
            }
            if ($minF > 0 && $countF < $minF) {
                throw ValidationException::withMessages([
                    'persona_ids' => ["Debes inscribir al menos {$minF} integrantes femeninos."],
                ]);
            }
            if ($maxF !== null && $countF > $maxF) {
                throw ValidationException::withMessages([
                    'persona_ids' => ["No puedes inscribir más de {$maxF} integrantes femeninos."],
                ]);
            }

            $maxTotal = $actividad->participantes_max !== null ? (int) $actividad->participantes_max : null;
            if ($maxTotal !== null && $count > $maxTotal) {
                throw ValidationException::withMessages([
                    'persona_ids' => ["No puedes inscribir más de {$maxTotal} integrantes."],
                ]);
            }

            return;
        }

        $min = $actividad->participantes_min !== null ? (int) $actividad->participantes_min : 0;
        $max = $actividad->participantes_max !== null ? (int) $actividad->participantes_max : null;
        if ($min > 0 && $count < $min) {
            throw ValidationException::withMessages([
                'persona_ids' => ["Debes inscribir al menos {$min} integrantes."],
            ]);
        }
        if ($max !== null && $count > $max) {
            throw ValidationException::withMessages([
                'persona_ids' => ["No puedes inscribir más de {$max} integrantes."],
            ]);
        }
    }

    public function unlockEvidenciaEdicion(int $eventoId, int $organizacionId): int
    {
        $updated = EventoCalificacion::query()
            ->where('evento_id', $eventoId)
            ->where('organizacion_id', $organizacionId)
            ->whereNull('persona_id')
            ->whereNotNull('calificado_por')
            ->update(['permite_editar_evidencia' => true]);

        if ($updated === 0) {
            throw ValidationException::withMessages([
                'evento' => ['Aún no hay calificación de jueces para habilitar la edición.'],
            ]);
        }

        return $updated;
    }

    public function unlockEvidenciaEdicionForDirector(User $actor, Event $actividad): void
    {
        $ctx = $this->assertClubDirectorContext($actor);
        $root = $this->resolveRoot($actividad);

        if (! $actor->can('view', $root)) {
            throw new AccessDeniedHttpException('No puedes ver este evento.');
        }

        $this->unlockEvidenciaEdicion((int) $actividad->id, $ctx['organizacion_id']);
    }

    public function judgeScoresBlockEvidence(Event $actividad, int $organizacionId): bool
    {
        $flags = EventoCalificacion::query()
            ->where('evento_id', $actividad->id)
            ->where('organizacion_id', $organizacionId)
            ->whereNull('persona_id')
            ->whereNotNull('calificado_por')
            ->pluck('permite_editar_evidencia');

        if ($flags->isEmpty()) {
            return false;
        }

        return $flags->every(fn ($flag) => ! $flag);
    }

    private function assertDirectorCanEditEvidenceAfterScore(Event $actividad, int $organizacionId): void
    {
        if ($this->judgeScoresBlockEvidence($actividad, $organizacionId)) {
            throw ValidationException::withMessages([
                'evento' => ['El juez ya calificó. Habilita la edición de evidencia para poder cambiarla.'],
            ]);
        }
    }

    private function assertDirectorCanAccess(Event $actividad): void
    {
        $current = $actividad;
        $guard = 0;
        while ($current && $guard < 20) {
            if ($current->isHiddenFromParticipants()) {
                throw new AccessDeniedHttpException('Este subevento no está disponible.');
            }

            if ($current->isPreparationLockedForParticipants()) {
                throw ValidationException::withMessages([
                    'evento' => ['Este subevento está en preparación. Aún no puedes acceder.'],
                ]);
            }

            if (! $current->evento_padre_id) {
                break;
            }

            $current = $current->padre ?? Event::query()->find($current->evento_padre_id);
            $guard++;
        }
    }

    private function assertDirectorCanModify(Event $actividad): void
    {
        $this->assertDirectorCanAccess($actividad);
        $root = $this->resolveRoot($actividad);
        if ($this->directorModificationsLocked($root) || $actividad->locksDirectorModifications()) {
            throw ValidationException::withMessages([
                'evento' => ['El evento está en proceso. Ya no puedes modificar la participación.'],
            ]);
        }
        if ($actividad->locksDirectorAfterDeadline()) {
            throw ValidationException::withMessages([
                'evento' => ['El plazo de este subevento venció. Ya no puedes cambiar ni adjuntar evidencia.'],
            ]);
        }
    }

    private function assertDirectorCanSubmitEvidence(Event $actividad): void
    {
        $this->assertDirectorCanAccess($actividad);
        $root = $this->resolveRoot($actividad);
        if ($root->estado === Event::ESTADO_CANCELADO || $actividad->estado === Event::ESTADO_CANCELADO) {
            throw ValidationException::withMessages([
                'evento' => ['El evento está cerrado. Ya no puedes cambiar la evidencia.'],
            ]);
        }
        if ($actividad->locksDirectorAfterDeadline()) {
            throw ValidationException::withMessages([
                'evento' => ['El plazo de este subevento venció. Ya no puedes cambiar ni adjuntar evidencia.'],
            ]);
        }
    }

    private function assertRosterEnrollmentOpen(Event $actividad): void
    {
        if ($actividad->locksRosterAfterEnrollmentDeadline()) {
            throw ValidationException::withMessages([
                'persona_ids' => ['Venció la fecha límite de inscripción. Ya no puedes cambiar los participantes.'],
            ]);
        }
    }

    private function directorModificationsLocked(Event $root): bool
    {
        return $root->locksDirectorModifications();
    }

    /**
     * @return array<string, mixed>
     */
    private function activityRosterConfig(Event $actividad): array
    {
        return [
            'id' => (int) $actividad->id,
            'name' => $actividad->name,
            'participantes_min' => $actividad->participantes_min !== null ? (int) $actividad->participantes_min : null,
            'participantes_max' => $actividad->participantes_max !== null ? (int) $actividad->participantes_max : null,
            'permite_inscribir_no_participantes' => (bool) $actividad->permite_inscribir_no_participantes,
            'fecha_limite_inscripcion' => $actividad->fecha_limite_inscripcion?->toIso8601String(),
            'participantes_genero' => $actividad->participantes_genero,
            'participantes_min_m' => $actividad->participantes_min_m !== null ? (int) $actividad->participantes_min_m : null,
            'participantes_max_m' => $actividad->participantes_max_m !== null ? (int) $actividad->participantes_max_m : null,
            'participantes_min_f' => $actividad->participantes_min_f !== null ? (int) $actividad->participantes_min_f : null,
            'participantes_max_f' => $actividad->participantes_max_f !== null ? (int) $actividad->participantes_max_f : null,
            'es_conjunto' => (bool) $actividad->es_conjunto,
            'nivel_conjunto' => $actividad->nivel_conjunto,
            'rol_conjunto' => $actividad->rol_conjunto,
        ];
    }

    private function normalizeSexo(?string $sexo): ?string
    {
        $value = strtoupper(trim((string) $sexo));
        if (in_array($value, ['M', 'MASCULINO', 'HOMBRE'], true)) {
            return 'M';
        }
        if (in_array($value, ['F', 'FEMENINO', 'MUJER'], true)) {
            return 'F';
        }

        return null;
    }
}
