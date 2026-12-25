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
        $asignaciones = $club ? $this->asignaciones($organizacion, $club) : $this->emptyAsignaciones();
        $bloqueadoPorClub = $club !== null && $this->tieneAsignaciones($asignaciones);

        $mensaje = null;
        if ($tieneHijas) {
            $mensaje = 'No se puede eliminar: tiene organizaciones hijas. Reasigna o elimina las hijas primero.';
        } elseif ($bloqueadoPorClub) {
            $mensaje = $this->mensajeBloqueo($asignaciones);
        } elseif ($club !== null) {
            $mensaje = 'Esta organización está relacionada con el club '.$club->nombre.'. Si continúas, también se eliminará el club.';
        }

        return [
            'puede_eliminar' => ! $tieneHijas && ! $bloqueadoPorClub,
            'tiene_hijas' => $tieneHijas,
            'club' => $club ? ['id' => (int) $club->id, 'nombre' => (string) $club->nombre] : null,
            'eliminara_club' => $club !== null && ! $bloqueadoPorClub && ! $tieneHijas,
            'integrantes' => $asignaciones['integrantes'],
            'personas' => $asignaciones['personas'],
            'usuarios' => $asignaciones['usuarios'],
            'mensaje' => $mensaje,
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
    private function asignaciones(Organizacion $organizacion, Club $club): array
    {
        $membresias = PersonaOrganizacion::query()
            ->where('organizacion_id', $organizacion->id)
            ->with(['persona' => fn ($query) => $query->withTrashed()])
            ->get();

        $integrantes = $this->personasDesdeMembresias(
            $membresias->filter(fn (PersonaOrganizacion $membresia) => (bool) $membresia->estado),
        );
        $personas = $this->personasDesdeMembresias($membresias);
        $usuarios = $this->usuariosAsignados($organizacion, $club, $membresias);

        return [
            'integrantes' => $integrantes,
            'personas' => $personas,
            'usuarios' => $usuarios,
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
