<?php

namespace App\Modules\Organizations\Services;

use App\Models\User;
use App\Modules\Clubs\Models\Club;
use App\Modules\Clubs\Models\Persona;
use App\Modules\Organizations\Models\Organizacion;
use App\Modules\Organizations\Models\PersonaOrganizacion;
use App\Modules\Shared\Services\AuditLogger;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

final class OrganizacionClubEliminacionService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * @return array{
     *     puede_eliminar: bool,
     *     tiene_hijas: bool,
     *     club: array{id: int, nombre: string}|null,
     *     eliminara_club: bool,
     *     integrantes: list<array{id: int, nombre: string}>,
     *     personas: list<array{id: int, nombre: string}>,
     *     usuarios: list<array{id: int, nombre: string}>,
     *     mensaje: string|null
     * }
     */
    public function preview(Organizacion $organizacion): array
    {
        $tieneHijas = $organizacion->hijas()->exists();
        $club = $this->relatedClub($organizacion);
        $asignaciones = $this->asignaciones($organizacion, $club);
        $bloqueadoPorDatos = $this->tieneAsignaciones($asignaciones);

        $mensaje = null;
        if ($tieneHijas) {
            $mensaje = 'No se puede eliminar: tiene organizaciones hijas. Reasigna o elimina las hijas primero.';
        } elseif ($bloqueadoPorDatos) {
            $mensaje = $this->mensajeBloqueo($asignaciones);
        } elseif ($club !== null) {
            $mensaje = 'Esta organización está relacionada con el club '.$club->nombre.'. Si continúas, también se eliminará el club.';
        }

        return [
            'puede_eliminar' => ! $tieneHijas && ! $bloqueadoPorDatos,
            'tiene_hijas' => $tieneHijas,
            'club' => $club ? ['id' => (int) $club->id, 'nombre' => (string) $club->nombre] : null,
            'eliminara_club' => $club !== null && ! $bloqueadoPorDatos && ! $tieneHijas,
            'integrantes' => $asignaciones['integrantes'],
            'personas' => $asignaciones['personas'],
            'usuarios' => $asignaciones['usuarios'],
            'mensaje' => $mensaje,
        ];
    }

    /**
     * @param  Collection<int, Organizacion>  $organizaciones
     * @return array{
     *     eliminables: list<array<string, mixed>>,
     *     bloqueadas: list<array<string, mixed>>
     * }
     */
    public function previewMany(Collection $organizaciones): array
    {
        $selectedIds = $organizaciones->pluck('id')->map(fn ($id) => (int) $id)->all();
        $byId = $organizaciones->keyBy(fn (Organizacion $org) => (int) $org->id);
        $deletableIds = [];
        $changed = true;

        while ($changed) {
            $changed = false;
            foreach ($byId as $id => $organizacion) {
                if (in_array($id, $deletableIds, true)) {
                    continue;
                }
                if ($this->canDeleteInBatch($organizacion, $deletableIds)) {
                    $deletableIds[] = $id;
                    $changed = true;
                }
            }
        }

        $eliminables = [];
        $bloqueadas = [];
        foreach ($byId as $id => $organizacion) {
            $item = $this->batchItem($organizacion, $deletableIds);
            if (in_array($id, $deletableIds, true)) {
                $eliminables[] = $item;
            } else {
                $bloqueadas[] = $item;
            }
        }

        return [
            'eliminables' => $eliminables,
            'bloqueadas' => $bloqueadas,
        ];
    }

    /**
     * @param  Collection<int, Organizacion>  $organizaciones
     * @return array{
     *     eliminadas: list<array{id: int, nombre: string}>,
     *     bloqueadas: list<array<string, mixed>>
     * }
     */
    public function deleteMany(Collection $organizaciones, callable $deleteOne): array
    {
        $preview = $this->previewMany($organizaciones);
        $eliminadas = [];

        $pending = collect($preview['eliminables'])->pluck('id')->map(fn ($id) => (int) $id)->all();
        while ($pending !== []) {
            $progress = false;
            foreach ($pending as $index => $id) {
                $organizacion = $organizaciones->first(fn (Organizacion $org) => (int) $org->id === $id);
                if (! $organizacion instanceof Organizacion) {
                    unset($pending[$index]);
                    continue;
                }
                if ($organizacion->hijas()->exists()) {
                    continue;
                }
                $deleteOne($organizacion);
                $eliminadas[] = [
                    'id' => (int) $organizacion->id,
                    'nombre' => (string) $organizacion->nombre,
                ];
                unset($pending[$index]);
                $progress = true;
            }
            $pending = array_values($pending);
            if (! $progress) {
                break;
            }
        }

        return [
            'eliminadas' => $eliminadas,
            'bloqueadas' => $preview['bloqueadas'],
        ];
    }

    public function assertCanDelete(Organizacion $organizacion): void
    {
        $preview = $this->preview($organizacion);
        if ($preview['puede_eliminar']) {
            return;
        }

        throw ValidationException::withMessages([
            'organizacion' => [$preview['mensaje'] ?? 'No se puede eliminar esta organización.'],
        ]);
    }

    public function deleteRelatedClubIfEmpty(Organizacion $organizacion): void
    {
        $club = $this->relatedClub($organizacion);
        if ($club === null) {
            return;
        }

        $this->assertCanDelete($organizacion);

        $old = $club->toArray();
        $club->organizacion_id = null;
        $club->save();

        if (! $club->trashed()) {
            $club->delete();
        }

        $this->auditLogger->log('clubs', 'delete', $old, null, $club);
    }

    private function relatedClub(Organizacion $organizacion): ?Club
    {
        if (! $organizacion->isClubTipo()) {
            return null;
        }

        return Club::withTrashed()
            ->where('organizacion_id', $organizacion->id)
            ->first();
    }

    /**
     * @return array{
     *     integrantes: list<array{id: int, nombre: string}>,
     *     personas: list<array{id: int, nombre: string}>,
     *     usuarios: list<array{id: int, nombre: string}>
     * }
     */
    private function asignaciones(Organizacion $organizacion, ?Club $club): array
    {
        $membresias = PersonaOrganizacion::query()
            ->where('organizacion_id', $organizacion->id)
            ->with(['persona' => fn ($query) => $query->withTrashed()])
            ->get();

        $integrantes = $this->personasDesdeMembresias(
            $membresias->filter(fn (PersonaOrganizacion $membresia) => (bool) $membresia->estado),
        );
        $personas = $this->personasDesdeMembresias($membresias);
        $usuarios = $club
            ? $this->usuariosAsignados($organizacion, $club, $membresias)
            : $this->usuariosDeOrganizacion($organizacion, $membresias);

        return [
            'integrantes' => $integrantes,
            'personas' => $personas,
            'usuarios' => $usuarios,
        ];
    }

    /**
     * @param  list<int>  $selectedIds
     * @param  list<int>  $deletableIds
     */
    private function canDeleteInBatch(Organizacion $organizacion, array $deletableIds): bool
    {
        $asignaciones = $this->asignaciones($organizacion, $this->relatedClub($organizacion));
        if ($this->tieneAsignaciones($asignaciones)) {
            return false;
        }

        $remainingChildren = $organizacion->hijas()
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->reject(fn (int $id) => in_array($id, $deletableIds, true))
            ->values();

        return $remainingChildren->isEmpty();
    }

    /**
     * @param  list<int>  $selectedIds
     * @param  list<int>  $deletableIds
     * @return array<string, mixed>
     */
    private function batchItem(Organizacion $organizacion, array $deletableIds): array
    {
        $preview = $this->preview($organizacion);
        $remainingChildren = $organizacion->hijas()
            ->get(['id', 'nombre'])
            ->filter(fn (Organizacion $hija) => ! in_array((int) $hija->id, $deletableIds, true))
            ->values();
        $tieneHijasPendientes = $remainingChildren->isNotEmpty();
        $puedeEliminar = in_array((int) $organizacion->id, $deletableIds, true);

        $mensaje = $preview['mensaje'];
        if ($puedeEliminar) {
            $mensaje = $preview['eliminara_club'] ? $preview['mensaje'] : null;
        } elseif ($this->tieneAsignaciones([
            'integrantes' => $preview['integrantes'],
            'personas' => $preview['personas'],
            'usuarios' => $preview['usuarios'],
        ])) {
            $mensaje = $this->mensajeBloqueo([
                'integrantes' => $preview['integrantes'],
                'personas' => $preview['personas'],
                'usuarios' => $preview['usuarios'],
            ]);
        } elseif ($tieneHijasPendientes) {
            $mensaje = 'No se puede eliminar: tiene organizaciones hijas. Reasigna o elimina las hijas primero.';
        }

        return [
            'id' => (int) $organizacion->id,
            'nombre' => (string) $organizacion->nombre,
            'puede_eliminar' => $puedeEliminar,
            'tiene_hijas' => $tieneHijasPendientes,
            'club' => $preview['club'],
            'eliminara_club' => $puedeEliminar && $preview['eliminara_club'],
            'integrantes' => $preview['integrantes'],
            'personas' => $preview['personas'],
            'usuarios' => $preview['usuarios'],
            'hijas' => $remainingChildren
                ->map(fn (Organizacion $hija) => [
                    'id' => (int) $hija->id,
                    'nombre' => (string) $hija->nombre,
                ])
                ->all(),
            'mensaje' => $mensaje,
        ];
    }

    /**
     * @param  Collection<int, PersonaOrganizacion>  $membresias
     * @return list<array{id: int, nombre: string}>
     */
    private function personasDesdeMembresias(Collection $membresias): array
    {
        return $membresias
            ->map(function (PersonaOrganizacion $membresia): ?array {
                $persona = $membresia->persona;
                if (! $persona instanceof Persona) {
                    return null;
                }

                return [
                    'id' => (int) $persona->id,
                    'nombre' => $persona->full_name !== '' ? $persona->full_name : 'Persona #'.$persona->id,
                ];
            })
            ->filter()
            ->unique('id')
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, PersonaOrganizacion>  $membresias
     * @return list<array{id: int, nombre: string}>
     */
    private function usuariosDeOrganizacion(Organizacion $organizacion, Collection $membresias): array
    {
        $personaIds = $membresias->pluck('persona_id')->filter()->unique()->all();

        $usuarios = User::query()
            ->where(function ($query) use ($organizacion, $personaIds) {
                $query->where('active_organizacion_id', $organizacion->id);
                if ($personaIds !== []) {
                    $query->orWhereIn('persona_id', $personaIds);
                }
            })
            ->orderBy('name')
            ->get(['id', 'name', 'email']);

        return $usuarios
            ->map(fn (User $user) => [
                'id' => (int) $user->id,
                'nombre' => trim((string) $user->name) !== '' ? (string) $user->name : (string) $user->email,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, PersonaOrganizacion>  $membresias
     * @return list<array{id: int, nombre: string}>
     */
    private function usuariosAsignados(Organizacion $organizacion, Club $club, Collection $membresias): array
    {
        $personaIds = $membresias->pluck('persona_id')->filter()->unique()->all();

        $usuarios = User::query()
            ->where(function ($query) use ($club, $organizacion, $personaIds) {
                $query->whereIn('id', $club->users()->select('users.id'))
                    ->orWhere('active_organizacion_id', $organizacion->id);

                if ($personaIds !== []) {
                    $query->orWhereIn('persona_id', $personaIds);
                }
            })
            ->orderBy('name')
            ->get(['id', 'name', 'email']);

        return $usuarios
            ->map(fn (User $user) => [
                'id' => (int) $user->id,
                'nombre' => trim((string) $user->name) !== '' ? (string) $user->name : (string) $user->email,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array{
     *     integrantes: list<array{id: int, nombre: string}>,
     *     personas: list<array{id: int, nombre: string}>,
     *     usuarios: list<array{id: int, nombre: string}>
     * }  $asignaciones
     */
    private function tieneAsignaciones(array $asignaciones): bool
    {
        return $asignaciones['integrantes'] !== []
            || $asignaciones['personas'] !== []
            || $asignaciones['usuarios'] !== [];
    }

    /**
     * @param  array{
     *     integrantes: list<array{id: int, nombre: string}>,
     *     personas: list<array{id: int, nombre: string}>,
     *     usuarios: list<array{id: int, nombre: string}>
     * }  $asignaciones
     */
    private function mensajeBloqueo(array $asignaciones): string
    {
        unset($asignaciones);

        return 'No se puede eliminar porque existen integrantes, usuarios o personas asignadas.';
    }

    /**
     * @return array{
     *     integrantes: list<array{id: int, nombre: string}>,
     *     personas: list<array{id: int, nombre: string}>,
     *     usuarios: list<array{id: int, nombre: string}>
     * }
     */
    private function emptyAsignaciones(): array
    {
        return [
            'integrantes' => [],
            'personas' => [],
            'usuarios' => [],
        ];
    }
}
