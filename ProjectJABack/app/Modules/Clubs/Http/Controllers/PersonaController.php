<?php

namespace App\Modules\Clubs\Http\Controllers;

use App\Modules\Clubs\Http\Requests\SetPersonaMembershipRequest;
use App\Modules\Clubs\Http\Requests\SetPersonaUserAccessRequest;
use App\Modules\Clubs\Http\Requests\StorePersonaRequest;
use App\Modules\Clubs\Http\Requests\UpdatePersonaPasswordRequest;
use App\Modules\Clubs\Http\Requests\UpdatePersonaRequest;
use App\Modules\Clubs\Models\Club;
use App\Modules\Clubs\Models\Persona;
use App\Modules\Clubs\Services\PersonaService;
use App\Modules\Shared\Http\Responses\ApiResponse;
use App\Modules\Shared\Services\PublicFileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class PersonaController
{
    public function __construct(
        private readonly PersonaService $personaService,
        private readonly PublicFileService $publicFiles,
    ) {}

    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('viewAny', Persona::class), Response::HTTP_FORBIDDEN);

        $paginator = $this->personaService->list(
            $request->user(),
            $request->only([
                'q',
                'sin_usuario',
                'organizacion_id',
                'organizacion_padre_id',
                'solo_tipo_club',
                'include_inactive',
                'incluir_club_activo',
            ]),
            (int) $request->integer('per_page', 20),
        );
        $paginator->getCollection()->transform(fn (Persona $persona) => $this->payload($persona));

        return ApiResponse::fromPaginator($paginator);
    }

    public function organizacionOptions(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('create', Persona::class) || $request->user()->can('viewAny', Persona::class), Response::HTTP_FORBIDDEN);

        return ApiResponse::success($this->personaService->organizacionOptions(
            $request->user(),
            filter_var($request->query('solo_tipo_club', false), FILTER_VALIDATE_BOOLEAN),
        ));
    }

    public function store(StorePersonaRequest $request): JsonResponse
    {
        $persona = $this->personaService->create($request->validated(), $request->user());

        return ApiResponse::success($this->payload($persona), 'Persona creada', Response::HTTP_CREATED);
    }

    public function show(Request $request, Persona $persona): JsonResponse
    {
        abort_unless($request->user()->can('view', $persona), Response::HTTP_FORBIDDEN);
        $persona->loadMissing([
            'user:id,persona_id,name,email,is_active',
            'organizaciones.organizacion:id,nombre,codigo',
        ]);

        return ApiResponse::success($this->payload($persona));
    }

    public function update(UpdatePersonaRequest $request, Persona $persona): JsonResponse
    {
        $persona = $this->personaService->update($persona, $request->validated(), $request->user());

        return ApiResponse::success($this->payload($persona), 'Persona actualizada');
    }

    public function updatePassword(UpdatePersonaPasswordRequest $request, Persona $persona): JsonResponse
    {
        $this->personaService->updatePassword(
            $persona,
            $request->validated('password'),
            $request->user(),
        );

        return ApiResponse::success(null, 'Contraseña actualizada');
    }

    public function setMembership(SetPersonaMembershipRequest $request, Persona $persona): JsonResponse
    {
        $persona = $this->personaService->setMembership(
            $persona,
            $request->boolean('estado'),
            $request->user(),
            $request->validated('organizacion_id') !== null
                ? (int) $request->validated('organizacion_id')
                : null,
        );

        return ApiResponse::success(
            $this->payload($persona),
            $request->boolean('estado')
                ? 'Integrante y acceso reactivados en el club'
                : 'Integrante marcado como no activo y acceso desactivado',
        );
    }

    public function setUserAccess(SetPersonaUserAccessRequest $request, Persona $persona): JsonResponse
    {
        $persona = $this->personaService->setUserAccess(
            $persona,
            $request->boolean('is_active'),
            $request->user(),
            $request->validated('password'),
        );

        return ApiResponse::success(
            $this->payload($persona),
            $request->boolean('is_active') ? 'Acceso activado' : 'Acceso desactivado',
        );
    }

    public function storeFoto(Request $request, Persona $persona): JsonResponse
    {
        abort_unless($request->user()->can('managePhotos', $persona), Response::HTTP_FORBIDDEN);
        $request->validate([
            'foto' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $persona = $this->personaService->storeFoto($persona, $request->file('foto'), $request->user());

        return ApiResponse::success($this->payload($persona), 'Foto actualizada');
    }

    public function destroyFoto(Request $request, Persona $persona): JsonResponse
    {
        abort_unless($request->user()->can('managePhotos', $persona), Response::HTTP_FORBIDDEN);
        $persona = $this->personaService->deleteFoto($persona, $request->user());

        return ApiResponse::success($this->payload($persona), 'Foto eliminada');
    }

    public function destroy(Request $request, Persona $persona): JsonResponse
    {
        abort_unless($request->user()->can('delete', $persona), Response::HTTP_FORBIDDEN);
        $this->personaService->delete($persona);

        return ApiResponse::success(null, 'Persona eliminada');
    }

    private function payload(Persona $persona): array
    {
        $clubs = $persona->clubsViaOrganizacion();

        $organizaciones = $persona->relationLoaded('organizaciones')
            ? $persona->organizaciones
            : $persona->organizaciones()->with('organizacion:id,nombre,codigo')->get();

        $user = $persona->relationLoaded('user')
            ? $persona->user
            : $persona->user()->first(['id', 'persona_id', 'name', 'email', 'is_active', 'avatar_url']);

        return [
            'id' => $persona->id,
            'user_id' => $user?->id,
            'user_is_active' => $user ? (bool) $user->is_active : null,
            'tipo_identificacion' => $persona->tipo_identificacion,
            'identificacion' => $persona->identificacion,
            'nombre1' => $persona->nombre1,
            'nombre2' => $persona->nombre2,
            'apellido1' => $persona->apellido1,
            'apellido2' => $persona->apellido2,
            'fecha_nacimiento' => $persona->fecha_nacimiento?->format('Y-m-d'),
            'sexo' => $persona->sexo,
            'discapacidad' => (bool) $persona->discapacidad,
            'tipo_sangre' => $persona->tipo_sangre,
            'rh' => $persona->rh,
            'telefono' => $persona->telefono,
            'correo' => $persona->correo,
            'direccion_actual' => $persona->direccion_actual,
            'foto' => $persona->foto,
            'foto_url' => $this->publicFiles->url($persona->foto)
                ?: $this->publicFiles->url($user?->avatar_url),
            'full_name' => $persona->full_name,
            'club_ids' => $clubs->pluck('id')->values()->all(),
            'clubs' => $clubs->map(fn (Club $club) => [
                'id' => $club->id,
                'nombre' => $club->nombre,
                'distrito' => $club->distrito,
                'ciudad' => $club->ciudad,
                'tipos' => array_values($club->tipos ?? []),
            ])->values()->all(),
            'organizacion_ids' => $organizaciones
                ->where('estado', true)
                ->pluck('organizacion_id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all(),
            'organizaciones' => $organizaciones->map(fn ($po) => [
                'id' => $po->id,
                'organizacion_id' => $po->organizacion_id,
                'organizacion_nombre' => $po->organizacion?->nombre,
                'estado' => (bool) $po->estado,
            ])->values()->all(),
            'created_at' => $persona->created_at,
            'updated_at' => $persona->updated_at,
        ];
    }
}
