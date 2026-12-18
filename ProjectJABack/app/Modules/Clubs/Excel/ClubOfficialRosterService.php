<?php

namespace App\Modules\Clubs\Excel;

use App\Models\User;
use App\Modules\Clubs\Models\Club;
use App\Modules\Clubs\Models\Persona;
use App\Modules\Clubs\Services\ClubService;
use App\Modules\Clubs\Services\PersonaService;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventoInscripcion;
use App\Modules\Events\Models\EventoInscripcionPersona;
use App\Modules\Events\Services\EventParticipationService;
use App\Modules\Organizations\Models\Organizacion;
use App\Modules\Organizations\Models\PersonaOrganizacion;
use App\Modules\Shared\Services\PublicFileService;
use App\Modules\Users\Models\Role;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

final class ClubOfficialRosterService
{
    public function __construct(
        private readonly EventParticipationService $participation,
        private readonly PersonaService $personaService,
        private readonly ClubOfficialRosterWorkbook $workbook,
        private readonly ClubService $clubService,
        private readonly PublicFileService $publicFiles,
    ) {}

    public function download(User $actor, Event $event): Response
    {
        $context = $this->participation->assertClubDirectorContext($actor);
        $club = $this->clubFromContext((int) $context['organizacion_id']);
        $header = $this->header($club, $event);
        $contents = $this->workbook->build(
            $header,
            $this->existingRows($club, (int) $context['organizacion_id'], (int) $event->id),
        );
        $filename = Str::slug('listado-oficial-'.$club->nombre).'.xlsx';

        return response($contents, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    /**
     * @return array{
     *   created: int,
     *   updated: int,
     *   unchanged: int,
     *   errors: list<array{row: int, message: string}>,
     *   conflicts: list<array{row: int, identificacion: string, nombre: string, organizaciones: list<string>, message: string}>,
     *   miembros: list<array<string, mixed>>
     * }
     */
    public function import(User $actor, Event $event, UploadedFile $file): array
    {
        $context = $this->participation->assertClubDirectorContext($actor);
        $club = $this->clubFromContext((int) $context['organizacion_id']);
        $orgId = (int) $context['organizacion_id'];

        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: '');
        if (! in_array($extension, ['xlsx', 'xls'], true)) {
            throw ValidationException::withMessages([
                'archivo' => ['El archivo debe ser un Excel (.xlsx).'],
            ]);
        }

        $path = $file->getRealPath() ?: $file->getPathname();
        $this->assertTemplateOrigin($path, $event, $orgId);
        $parsed = $this->workbook->parse($path);
        $created = 0;
        $updated = 0;
        $unchanged = 0;
        $errors = [];
        $conflicts = [];
        $miembros = [];
        $seenIdentificaciones = [];

        foreach ($parsed as $row) {
            $excelRow = (int) $row['row'];
            if (! empty($row['fecha_error'])) {
                $errors[] = ['row' => $excelRow, 'message' => (string) $row['fecha_error']];
                continue;
            }
            if ($row['nombre1'] === '' || $row['apellido1'] === '' || $row['identificacion'] === '') {
                $errors[] = [
                    'row' => $excelRow,
                    'message' => 'Primer nombre, primer apellido e identificación son obligatorios.',
                ];
                continue;
            }

            $rol = ClubOfficialRosterCatalog::normalizeRol($row['rol'] ?? null);
            $descuentoTexto = $row['descuento'] ?? null;
            $descuentoCodigo = ClubOfficialRosterCatalog::normalizeDescuento($descuentoTexto);
            if ($descuentoCodigo === null && ! ClubOfficialRosterCatalog::isExplicitNoDiscount($descuentoTexto)) {
                $descuentoCodigo = $rol['descuento'];
            }
            $payload = [
                'tipo_identificacion' => $row['tipo_identificacion'],
                'identificacion' => $this->normalizedIdentificacion($row['identificacion'] ?? ''),
                'nombre1' => trim((string) $row['nombre1']),
                'nombre2' => filled($row['nombre2'] ?? null) ? trim((string) $row['nombre2']) : null,
                'apellido1' => trim((string) $row['apellido1']),
                'apellido2' => filled($row['apellido2'] ?? null) ? trim((string) $row['apellido2']) : null,
                'fecha_nacimiento' => $row['fecha_nacimiento'] ?? null,
                'discapacidad' => (bool) ($row['discapacidad'] ?? false),
                'tipo_sangre' => $row['tipo_sangre'] ?? null,
                'rh' => $row['rh'] ?? null,
            ];
            if ($payload['identificacion'] === '') {
                $errors[] = [
                    'row' => $excelRow,
                    'message' => 'Primer nombre, primer apellido e identificación son obligatorios.',
                ];
                continue;
            }
            $identityKey = mb_strtolower($payload['identificacion']);
            if (isset($seenIdentificaciones[$identityKey])) {
                $errors[] = [
                    'row' => $excelRow,
                    'message' => 'El documento '.$payload['identificacion'].' está repetido en la plantilla (fila '.$seenIdentificaciones[$identityKey].').',
                ];
                continue;
            }
            $seenIdentificaciones[$identityKey] = $excelRow;

            try {
                $resolved = $this->resolveImportPersona($row, $payload, $orgId);
                if ($resolved['conflict'] !== null) {
                    $conflicts[] = $resolved['conflict'];
                    continue;
                }

                $existing = $resolved['persona'];
                if ($existing) {
                    if (! $this->personaHasChanges($existing, $payload)) {
                        $unchanged++;
                        $persona = $existing;
                    } else {
                        $this->personaService->update($existing, $payload, $actor);
                        $persona = $existing->fresh();
                        $updated++;
                    }
                } else {
                    $persona = $this->personaService->create([
                        ...$payload,
                        'organizacion_ids' => [$orgId],
                        'club_ids' => [$club->id],
                    ], $actor);
                    $created++;
                }
            } catch (ValidationException $exception) {
                $message = collect($exception->errors())->flatten()->first() ?: $exception->getMessage();
                $errors[] = ['row' => $excelRow, 'message' => (string) $message];
                continue;
            } catch (UniqueConstraintViolationException) {
                $errors[] = [
                    'row' => $excelRow,
                    'message' => $this->duplicateIdentityMessage($payload['identificacion']),
                ];
                continue;
            } catch (\Throwable $exception) {
                if ($this->isDuplicateIdentityException($exception)) {
                    $errors[] = [
                        'row' => $excelRow,
                        'message' => $this->duplicateIdentityMessage($payload['identificacion']),
                    ];
                    continue;
                }
                report($exception);
                $errors[] = [
                    'row' => $excelRow,
                    'message' => 'No se pudo importar esta fila. Revisa los datos e inténtalo de nuevo.',
                ];
                continue;
            }

            $miembros[] = [
                'id' => $persona->id,
                'nombre' => $persona->full_name,
                'identificacion' => $persona->identificacion,
                'fecha_nacimiento' => $persona->fecha_nacimiento?->toDateString(),
                'cargo_directiva' => $rol['cargo'],
                'descuento_codigo' => $descuentoCodigo,
                'inscripcion' => (bool) ($row['inscripcion'] ?? true),
                'seguro' => (bool) ($row['seguro'] ?? false),
                'discapacidad' => (bool) $persona->discapacidad,
                'tipo_sangre' => $persona->tipo_sangre,
                'rh' => $persona->rh,
            ];
        }

        return [
            'created' => $created,
            'updated' => $updated,
            'unchanged' => $unchanged,
            'errors' => $errors,
            'conflicts' => $conflicts,
            'miembros' => $miembros,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function header(Club $club, Event $event): array
    {
        $club->loadMissing(['organizacion.padre.padre.padre']);
        $org = $club->organizacion;
        $iglesia = $this->ancestorOfType($org, Organizacion::TIPO_IGLESIA) ?? $org?->padre;
        $distrito = $this->ancestorOfType($org, Organizacion::TIPO_DISTRITO)
            ?? ($iglesia?->padre && (int) $iglesia->padre->tipo_organizacion_id === Organizacion::TIPO_DISTRITO
                ? $iglesia->padre
                : null);
        $asociacion = $this->ancestorOfType($org, Organizacion::TIPO_ASOCIACION);
        $year = $event->starts_at?->year ?? now()->year;
        $fueraDeTiempo = $event->estaFueraDeFechaLimiteInscripcion();
        $precio = (float) (
            $fueraDeTiempo
                ? ($event->precio_fuera_tiempo ?? $event->precio ?? 0)
                : ($event->precio ?? 0)
        );
        $precioDirectiva = (float) (
            ($fueraDeTiempo ? $event->precio_directiva_fuera_tiempo : null)
                ?? $event->precio_directiva
                ?? $precio
        );
        $descuentos = is_array($event->descuentos_directiva) && $event->descuentos_directiva !== []
            ? array_values($event->descuentos_directiva)
            : Event::defaultDescuentosDirectiva();

        return [
            'asociacion' => $asociacion?->nombre,
            'club' => $club->nombre,
            'distrito' => $distrito?->nombre ?: $club->distrito,
            'iglesia' => $iglesia?->nombre,
            'anio' => (string) $year,
            'pastor' => $iglesia ? $this->pastorName($iglesia) : null,
            'tipo_club' => ClubOfficialRosterCatalog::clubTypeLabel($club->tipos),
            'evento' => $event->name,
            'evento_id' => $event->id,
            'organizacion_id' => $club->organizacion_id,
            'club_logo_path' => $this->publicFiles->absolutePath($club->logo),
            'evento_logo_path' => $this->publicFiles->absolutePath($event->image_url ?: $event->banner_url),
            'precio_inscripcion' => $precio,
            'precio_directiva' => $precioDirectiva,
            'seguro_valor' => (float) ($event->seguro_valor ?? 0),
            'descuentos' => $descuentos,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function existingRows(Club $club, int $organizacionId, int $eventoId): array
    {
        $bloqueados = $this->personaIdsConMovimientoCerrado($eventoId, $organizacionId);
        $personaIds = PersonaOrganizacion::query()
            ->where('organizacion_id', $organizacionId)
            ->where('estado', true)
            ->pluck('persona_id')
            ->reject(fn ($id) => isset($bloqueados[(int) $id]));

        $cargoPorPersona = [];
        foreach ($this->clubService->boardAssignments($club) as $assignment) {
            $personaId = (int) ($assignment['persona_id'] ?? 0);
            if ($personaId <= 0) {
                continue;
            }
            $ministry = (string) ($assignment['ministry'] ?? '');
            $cargoPorPersona[$personaId] = $ministry === Club::BOARD_SECRETARIA
                ? 'secretario'
                : $ministry;
        }

        return Persona::query()
            ->whereIn('id', $personaIds)
            ->orderBy('apellido1')
            ->orderBy('nombre1')
            ->get()
            ->map(fn (Persona $persona) => [
                'persona_id' => $persona->id,
                'nombre1' => $persona->nombre1,
                'nombre2' => $persona->nombre2,
                'apellido1' => $persona->apellido1,
                'apellido2' => $persona->apellido2,
                'tipo_identificacion' => $persona->tipo_identificacion,
                'identificacion' => $persona->identificacion,
                'fecha_nacimiento' => $persona->fecha_nacimiento?->toDateString(),
                'rol' => ClubOfficialRosterCatalog::rolLabel($cargoPorPersona[$persona->id] ?? null),
                'discapacidad' => (bool) $persona->discapacidad,
                'tipo_sangre' => $persona->tipo_sangre,
                'rh' => $persona->rh,
                'inscripcion' => false,
                'seguro' => false,
            ])
            ->all();
    }

    /**
     * @return array<int, true>
     */
    private function personaIdsConMovimientoCerrado(int $eventoId, int $organizacionId): array
    {
        return EventoInscripcionPersona::query()
            ->whereNotNull('persona_id')
            ->where('estado', '!=', EventoInscripcionPersona::ESTADO_CANCELADA)
            ->whereHas('inscripcion', function ($query) use ($eventoId, $organizacionId) {
                $query->where('evento_id', $eventoId)
                    ->where('organizacion_id', $organizacionId)
                    ->whereIn('estado', [
                        EventoInscripcion::ESTADO_PENDIENTE_REVISION,
                        EventoInscripcion::ESTADO_EN_REVISION,
                        EventoInscripcion::ESTADO_APROBADA,
                    ]);
            })
            ->pluck('persona_id')
            ->mapWithKeys(fn ($id) => [(int) $id => true])
            ->all();
    }

    private function assertTemplateOrigin(string $path, Event $event, int $organizacionId): void
    {
        $origin = $this->workbook->origin($path);
        if ($origin === null) {
            throw ValidationException::withMessages([
                'archivo' => ['El archivo no es la plantilla oficial de este evento. Descárgala aquí y vuelve a subirla.'],
            ]);
        }
        if ((int) $origin['evento_id'] !== (int) $event->id) {
            $nombre = $origin['evento'] !== '' ? $origin['evento'] : 'otro evento';
            throw ValidationException::withMessages([
                'archivo' => ['Esta plantilla es de '.$nombre.'. Descarga y sube la plantilla de este evento.'],
            ]);
        }
        if ((int) $origin['organizacion_id'] !== $organizacionId) {
            $nombre = $origin['club'] !== '' ? $origin['club'] : 'otro club';
            throw ValidationException::withMessages([
                'archivo' => ['Esta plantilla es del club '.$nombre.'. Descarga y sube la plantilla de tu organización.'],
            ]);
        }
    }

    private function clubFromContext(int $organizacionId): Club
    {
        $club = Club::query()->where('organizacion_id', $organizacionId)->first();
        if (! $club) {
            throw ValidationException::withMessages([
                'club' => ['No hay un club asociado al contexto actual.'],
            ]);
        }

        return $club;
    }

    private function ancestorOfType(?Organizacion $org, int $tipoId): ?Organizacion
    {
        $current = $org;
        $guard = 0;
        while ($current && $guard < 8) {
            if ((int) $current->tipo_organizacion_id === $tipoId) {
                return $current;
            }
            $current = $current->padre ?: (
                $current->organizacion_padre_id
                    ? Organizacion::query()->find((int) $current->organizacion_padre_id)
                    : null
            );
            $guard++;
        }

        return null;
    }

    private function pastorName(Organizacion $iglesia): ?string
    {
        $roleId = Role::query()->where('name', 'pastor')->value('id');
        if (! $roleId) {
            return null;
        }

        $membership = PersonaOrganizacion::query()
            ->where('organizacion_id', $iglesia->id)
            ->where('estado', true)
            ->whereHas('rolesAsignados', fn ($query) => $query->where('rol_id', $roleId))
            ->with('persona')
            ->first();

        return $membership?->persona?->full_name;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $payload
     * @return array{persona: ?Persona, conflict: ?array{row: int, identificacion: string, nombre: string, organizaciones: list<string>, message: string}}
     */
    private function resolveImportPersona(array $row, array $payload, int $organizacionId): array
    {
        $excelRow = (int) $row['row'];
        $byIdentity = $this->personaByIdentity($payload);
        if ($byIdentity !== null) {
            if (! $this->belongsToOrganization($byIdentity, $organizacionId)) {
                return ['persona' => null, 'conflict' => $this->otherOrganizationConflict($excelRow, $payload, $byIdentity)];
            }

            return ['persona' => $byIdentity, 'conflict' => null];
        }

        $trashed = $this->personaByIdentity($payload, null, true);
        if ($trashed !== null) {
            throw ValidationException::withMessages([
                'identificacion' => [
                    'El documento '.$payload['identificacion'].' ya existe como registro inactivo. No se creó de nuevo.',
                ],
            ]);
        }

        // El documento no existe: se crea una persona nueva aunque la fila
        // conserve el id de alguien que venía en la plantilla.
        return ['persona' => null, 'conflict' => null];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function personaByIdentity(array $payload, ?int $exceptId = null, bool $onlyTrashed = false): ?Persona
    {
        $query = $onlyTrashed ? Persona::onlyTrashed() : Persona::query();

        return $query
            ->where('identificacion', $payload['identificacion'])
            ->when($exceptId !== null, fn ($q) => $q->where('id', '!=', $exceptId))
            ->first();
    }

    private function normalizedIdentificacion(mixed $value): string
    {
        return preg_replace('/\s+/', '', trim((string) $value)) ?? '';
    }

    private function duplicateIdentityMessage(string $identificacion): string
    {
        return 'El documento '.$identificacion.' ya está registrado. Si es de este club, descárgalo en la plantilla; si pertenece a otra organización, no se puede crear aquí.';
    }

    private function isDuplicateIdentityException(\Throwable $exception): bool
    {
        $message = $exception->getMessage();

        return str_contains($message, 'personas_identificacion_unique')
            || (str_contains($message, 'Duplicate entry') && str_contains($message, 'identificacion'));
    }

    private function belongsToOrganization(Persona $persona, int $organizacionId): bool
    {
        return PersonaOrganizacion::query()
            ->where('persona_id', $persona->id)
            ->where('organizacion_id', $organizacionId)
            ->where('estado', true)
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{row: int, identificacion: string, nombre: string, organizaciones: list<string>, message: string}
     */
    private function otherOrganizationConflict(int $excelRow, array $payload, Persona $persona): array
    {
        $organizaciones = $persona->organizaciones()
            ->where('estado', true)
            ->with('organizacion')
            ->get()
            ->map(fn (PersonaOrganizacion $membership) => trim((string) ($membership->organizacion?->nombre ?? '')))
            ->filter()
            ->unique()
            ->values()
            ->all();
        $nombre = $persona->full_name !== ''
            ? $persona->full_name
            : trim($payload['nombre1'].' '.$payload['apellido1']);
        $identificacion = (string) $payload['identificacion'];
        $message = $organizaciones !== []
            ? 'El documento '.$identificacion.' ('.$nombre.') ya está en otra organización: '.implode(', ', $organizaciones).'. No se actualizó.'
            : 'El documento '.$identificacion.' ('.$nombre.') ya existe y no pertenece a este club. No se actualizó.';

        return [
            'row' => $excelRow,
            'identificacion' => $identificacion,
            'nombre' => $nombre,
            'organizaciones' => array_values($organizaciones),
            'message' => $message,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function personaHasChanges(Persona $persona, array $payload): bool
    {
        $fields = ['tipo_identificacion', 'identificacion', 'nombre1', 'nombre2', 'apellido1', 'apellido2', 'tipo_sangre', 'rh'];
        foreach ($fields as $field) {
            if ($this->nullableString($persona->{$field} ?? null) !== $this->nullableString($payload[$field] ?? null)) {
                return true;
            }
        }
        if ((bool) $persona->discapacidad !== (bool) ($payload['discapacidad'] ?? false)) {
            return true;
        }

        return $persona->fecha_nacimiento?->toDateString() !== ($payload['fecha_nacimiento'] ?? null);
    }

    private function nullableString(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? null : $text;
    }

}
