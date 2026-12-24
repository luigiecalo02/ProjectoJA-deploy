<?php

namespace App\Modules\Terrains\Services;

use App\Models\User;
use App\Modules\Clubs\Models\Club;
use App\Modules\Clubs\Services\ClubService;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventoInscripcion;
use App\Modules\Events\Models\EventoInscripcionComprobante;
use App\Modules\Events\Models\EventoPago;
use App\Modules\Shared\Services\PublicFileService;
use App\Modules\Terrains\Models\AsignacionLote;
use App\Modules\Terrains\Models\EventoLote;
use App\Modules\Terrains\Models\EventoTerreno;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AsignacionLoteService
{
    public function __construct(
        private readonly ClubService $clubs,
        private readonly PublicFileService $publicFiles,
    ) {}
    public function assign(
        EventoLote $lote,
        array $data,
        User $actor,
        bool $canOverrideCapacity = false,
        bool $requireAvailable = false,
    ): AsignacionLote {
        return DB::transaction(function () use ($lote, $data, $actor, $canOverrideCapacity, $requireAvailable) {
            $lote = EventoLote::query()->lockForUpdate()->findOrFail($lote->id);

            if (
                $lote->estado === EventoLote::ESTADO_NO_DISPONIBLE
                || ($requireAvailable && $lote->estado !== EventoLote::ESTADO_DISPONIBLE)
            ) {
                throw ValidationException::withMessages([
                    'lote' => ['El lote no está disponible para asignación.'],
                ]);
            }

            $activa = $lote->asignaciones()->where('estado', AsignacionLote::ESTADO_ACTIVA)->first();
            if ($activa) {
                throw ValidationException::withMessages([
                    'evento_lote_id' => ['El lote ya tiene una asignación activa. Libérala primero.'],
                ]);
            }

            $cantidad = (int) ($data['cantidad_personas'] ?? 0);
            $capacidad = $lote->capacidad_maxima;
            if ($capacidad !== null && $cantidad > $capacidad && ! $canOverrideCapacity) {
                throw ValidationException::withMessages([
                    'cantidad_personas' => ["La cantidad ({$cantidad}) supera la capacidad máxima ({$capacidad})."],
                ]);
            }

            $club = Club::query()->lockForUpdate()->findOrFail((int) $data['club_id']);
            $this->assertClubInscripcionAprobada($lote, $club);
            $this->assertClubHasNoActiveLote($lote, $club);

            $asignacion = AsignacionLote::query()->create([
                'evento_lote_id' => $lote->id,
                'club_id' => (int) $data['club_id'],
                'cantidad_personas' => $cantidad,
                'observaciones' => $data['observaciones'] ?? null,
                'estado' => AsignacionLote::ESTADO_ACTIVA,
                'asignado_por' => $actor->id,
            ]);

            $lote->update(['estado' => EventoLote::ESTADO_ASIGNADO]);

            return $asignacion->load('club:id,organizacion_id,nombre,nombre_corto,logo');
        });
    }

    /**
     * Turno de selección cuando el evento exige el orden de aprobación.
     *
     * @return array{aplica: bool, puede: bool, club_en_turno: ?string, puesto: ?int, turno_actual: ?int, fecha_pago: ?string, fecha_pago_turno_actual: ?string}
     */
    public function turnoSeleccionLote(int $eventoId, int $organizacionId): array
    {
        $terreno = EventoTerreno::query()->where('evento_id', $eventoId)->first();
        if (! $terreno || ! $terreno->seleccion_lote_en_orden) {
            return [
                'aplica' => false,
                'puede' => true,
                'club_en_turno' => null,
                'puesto' => $this->puestoAprobacion($eventoId, $organizacionId),
                'turno_actual' => null,
                'fecha_pago' => null,
                'fecha_pago_turno_actual' => null,
            ];
        }

        $rootId = $this->resolveRootEventId($eventoId);
        $inscripciones = EventoInscripcion::query()
            ->where('evento_id', $rootId)
            ->where('tipo', EventoInscripcion::TIPO_CLUB)
            ->where('estado', EventoInscripcion::ESTADO_APROBADA)
            ->with(['organizacion:id,nombre', 'comprobantes', 'pagos'])
            ->orderByRaw('CASE WHEN revisado_at IS NULL THEN 1 ELSE 0 END')
            ->orderBy('revisado_at')
            ->orderBy('id')
            ->get();

        $asignadas = AsignacionLote::query()
            ->where('estado', AsignacionLote::ESTADO_ACTIVA)
            ->whereHas(
                'eventoLote.eventoTerreno',
                fn ($query) => $query->where('evento_id', $eventoId),
            )
            ->with('club:id,organizacion_id')
            ->get()
            ->map(fn (AsignacionLote $asignacion) => (int) ($asignacion->club?->organizacion_id ?? 0))
            ->filter(fn (int $id) => $id > 0)
            ->all();

        $siguiente = $inscripciones->first(
            fn (EventoInscripcion $inscripcion) => ! in_array((int) $inscripcion->organizacion_id, $asignadas, true),
        );

        $puede = $siguiente !== null && (int) $siguiente->organizacion_id === $organizacionId;
        $puesto = null;
        $turnoActual = null;
        foreach ($inscripciones->values() as $index => $inscripcion) {
            $numero = $index + 1;
            if ($organizacionId > 0 && (int) $inscripcion->organizacion_id === $organizacionId) {
                $puesto = $numero;
            }
            if ($siguiente !== null && (int) $inscripcion->id === (int) $siguiente->id) {
                $turnoActual = $numero;
            }
        }

        $propia = $inscripciones->first(
            fn (EventoInscripcion $inscripcion) => (int) $inscripcion->organizacion_id === $organizacionId,
        );

        return [
            'aplica' => true,
            'puede' => $puede,
            'club_en_turno' => $puede ? null : ($siguiente?->organizacion?->nombre),
            'puesto' => $puesto,
            'turno_actual' => $turnoActual,
            'fecha_pago' => $propia ? $this->fechaConsignacion($propia) : null,
            'fecha_pago_turno_actual' => $siguiente ? $this->fechaConsignacion($siguiente) : null,
        ];
    }

    private function fechaConsignacion(EventoInscripcion $inscripcion): ?string
    {
        $comprobante = $inscripcion->comprobantes
            ->reject(fn (EventoInscripcionComprobante $item) => $item->estado === EventoInscripcionComprobante::ESTADO_RECHAZADO)
            ->sortBy(fn (EventoInscripcionComprobante $item) => $item->created_at?->getTimestamp() ?? PHP_INT_MAX)
            ->first();

        if ($comprobante?->created_at) {
            return $comprobante->created_at->toIso8601String();
        }

        $pago = $inscripcion->pagos
            ->filter(fn (EventoPago $item) => $item->pagado_at !== null)
            ->sortBy(fn (EventoPago $item) => $item->pagado_at?->getTimestamp() ?? PHP_INT_MAX)
            ->first();

        return $pago?->pagado_at?->toIso8601String();
    }

    private function puestoAprobacion(int $eventoId, int $organizacionId): ?int
    {
        if ($eventoId <= 0 || $organizacionId <= 0) {
            return null;
        }

        $rootId = $this->resolveRootEventId($eventoId);
        $ids = EventoInscripcion::query()
            ->where('evento_id', $rootId)
            ->where('tipo', EventoInscripcion::TIPO_CLUB)
            ->where('estado', EventoInscripcion::ESTADO_APROBADA)
            ->orderByRaw('CASE WHEN revisado_at IS NULL THEN 1 ELSE 0 END')
            ->orderBy('revisado_at')
            ->orderBy('id')
            ->pluck('organizacion_id');

        $index = $ids->search(fn ($id) => (int) $id === $organizacionId);

        return $index === false ? null : ((int) $index) + 1;
    }

    /**
     * @return array{evento_lote_id: int, codigo: string}|null
     */
    public function loteActivoDeOrganizacion(int $eventoId, int $organizacionId): ?array
    {
        if ($eventoId <= 0 || $organizacionId <= 0) {
            return null;
        }

        $asignacion = AsignacionLote::query()
            ->where('estado', AsignacionLote::ESTADO_ACTIVA)
            ->whereHas('club', fn ($query) => $query->where('organizacion_id', $organizacionId))
            ->whereHas(
                'eventoLote.eventoTerreno',
                fn ($query) => $query->where('evento_id', $eventoId),
            )
            ->with('eventoLote:id,codigo')
            ->first();

        $codigo = $asignacion?->eventoLote?->codigo;
        if (! $asignacion || $codigo === null || $codigo === '') {
            return null;
        }

        return [
            'evento_lote_id' => (int) $asignacion->evento_lote_id,
            'codigo' => (string) $codigo,
        ];
    }

    /**
     * Tarjeta de la asignación: lote, club y su ubicación en la organización.
     *
     * @return array{
     *     codigo: string,
     *     puesto: int|null,
     *     club: string,
     *     logo_url: string|null,
     *     zona: string|null,
     *     distrito: string|null,
     *     iglesia: string|null
     * }
     */
    public function tarjetaDeClub(Club $club, string $codigo, ?int $puesto = null): array
    {
        $ubicacion = $this->clubs->ubicacionDeClub($club);

        return [
            'codigo' => $codigo,
            'puesto' => $puesto,
            'club' => $club->nombre,
            'logo_url' => $this->publicFiles->url($club->logo),
            'zona' => $ubicacion['zona'],
            'distrito' => $ubicacion['distrito'],
            'iglesia' => $ubicacion['iglesia'],
        ];
    }

    /**
     * @return array{
     *     codigo: string,
     *     puesto: int|null,
     *     club: string,
     *     logo_url: string|null,
     *     zona: string|null,
     *     distrito: string|null,
     *     iglesia: string|null
     * }|null
     */
    public function tarjetaDeOrganizacion(int $eventoId, int $organizacionId): ?array
    {
        $lote = $this->loteActivoDeOrganizacion($eventoId, $organizacionId);
        if (! $lote) {
            return null;
        }

        $club = Club::query()->where('organizacion_id', $organizacionId)->first();
        if (! $club) {
            return null;
        }

        $puesto = $this->turnoSeleccionLote($eventoId, $organizacionId)['puesto'];

        return $this->tarjetaDeClub($club, $lote['codigo'], $puesto);
    }

    /**
     * @param  array{club_en_turno: ?string, puesto: ?int, turno_actual: ?int}  $turno
     */
    public function mensajeEsperaTurnoLote(array $turno, bool $revelarClub): string
    {
        if (! $revelarClub && $turno['puesto'] && $turno['turno_actual']) {
            return "Todavía no es el turno de tu club. Tu puesto es el {$turno['puesto']}. Van por el {$turno['turno_actual']}.";
        }

        if ($revelarClub && ! empty($turno['club_en_turno'])) {
            return "Todavía no es el turno de tu club. Sigue {$turno['club_en_turno']}.";
        }

        return 'Todavía no es el turno de tu club para elegir lote.';
    }

    public function assignForDirector(
        EventoLote $lote,
        Club $club,
        int $cantidadPersonas,
        User $actor,
        ?string $observaciones = null,
    ): AsignacionLote {
        if ($lote->estado !== EventoLote::ESTADO_DISPONIBLE) {
            throw ValidationException::withMessages([
                'lote' => ['Solo puedes elegir un lote que esté disponible.'],
            ]);
        }

        return $this->assign($lote, [
            'club_id' => $club->id,
            'cantidad_personas' => $cantidadPersonas,
            'observaciones' => $observaciones,
        ], $actor, false, true);
    }

    private function assertClubInscripcionAprobada(EventoLote $lote, Club $club): void
    {
        $lote->loadMissing('eventoTerreno');
        $eventoId = (int) ($lote->eventoTerreno?->evento_id ?? 0);
        if (! $eventoId || ! $club->organizacion_id) {
            throw ValidationException::withMessages([
                'inscripcion' => ['No se pudo validar la inscripción del club para este lote.'],
            ]);
        }

        $rootId = $this->resolveRootEventId($eventoId);
        $aprobada = EventoInscripcion::query()
            ->where('evento_id', $rootId)
            ->where('tipo', 'club')
            ->where('organizacion_id', $club->organizacion_id)
            ->where('estado', EventoInscripcion::ESTADO_APROBADA)
            ->exists();

        if (! $aprobada) {
            throw ValidationException::withMessages([
                'inscripcion' => ['El club debe tener la inscripción aprobada por el supervisor para elegir lote.'],
            ]);
        }
    }

    private function assertClubHasNoActiveLote(
        EventoLote $lote,
        Club $club,
        ?int $ignoreAssignmentId = null,
    ): void {
        $lote->loadMissing('eventoTerreno');
        $eventoId = (int) ($lote->eventoTerreno?->evento_id ?? 0);
        $query = AsignacionLote::query()
            ->where('club_id', $club->id)
            ->where('estado', AsignacionLote::ESTADO_ACTIVA)
            ->whereHas(
                'eventoLote.eventoTerreno',
                fn ($query) => $query->where('evento_id', $eventoId),
            );
        if ($ignoreAssignmentId) {
            $query->where('id', '!=', $ignoreAssignmentId);
        }
        $alreadyAssigned = $query->exists();

        if ($alreadyAssigned) {
            throw ValidationException::withMessages([
                'club' => ['El club ya tiene un lote asignado para este evento.'],
            ]);
        }
    }

    private function resolveRootEventId(int $eventoId): int
    {
        $current = Event::query()->find($eventoId);
        if (! $current) {
            return $eventoId;
        }
        while ($current->evento_padre_id) {
            $current = Event::query()->findOrFail($current->evento_padre_id);
        }

        return (int) $current->id;
    }

    public function liberar(AsignacionLote $asignacion): AsignacionLote
    {
        return DB::transaction(function () use ($asignacion) {
            if ($asignacion->estado !== AsignacionLote::ESTADO_ACTIVA) {
                throw ValidationException::withMessages([
                    'asignacion' => ['La asignación ya está liberada.'],
                ]);
            }

            $asignacion->update(['estado' => AsignacionLote::ESTADO_LIBERADA]);
            $lote = $asignacion->eventoLote;
            if ($lote && ! $lote->asignaciones()->where('estado', AsignacionLote::ESTADO_ACTIVA)->exists()) {
                $lote->update(['estado' => EventoLote::ESTADO_DISPONIBLE]);
            }

            return $asignacion->fresh(['club']);
        });
    }

    public function update(AsignacionLote $asignacion, array $data, bool $canOverrideCapacity = false): AsignacionLote
    {
        if ($asignacion->estado !== AsignacionLote::ESTADO_ACTIVA) {
            throw ValidationException::withMessages([
                'asignacion' => ['Solo se pueden editar asignaciones activas.'],
            ]);
        }

        if (array_key_exists('cantidad_personas', $data)) {
            $cantidad = (int) $data['cantidad_personas'];
            $capacidad = $asignacion->eventoLote?->capacidad_maxima;
            if ($capacidad !== null && $cantidad > $capacidad && ! $canOverrideCapacity) {
                throw ValidationException::withMessages([
                    'cantidad_personas' => ["La cantidad ({$cantidad}) supera la capacidad máxima ({$capacidad})."],
                ]);
            }
        }

        if (array_key_exists('club_id', $data)) {
            $club = Club::query()->findOrFail((int) $data['club_id']);
            $lote = $asignacion->eventoLote;
            $this->assertClubInscripcionAprobada($lote, $club);
            $this->assertClubHasNoActiveLote($lote, $club, $asignacion->id);
        }

        $asignacion->update(array_intersect_key($data, array_flip([
            'club_id',
            'cantidad_personas',
            'observaciones',
        ])));

        return $asignacion->fresh(['club:id,organizacion_id,nombre,nombre_corto,logo']);
    }
}
