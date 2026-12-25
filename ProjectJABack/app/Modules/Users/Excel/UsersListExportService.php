<?php

namespace App\Modules\Users\Excel;

use App\Models\User;
use App\Modules\Users\Models\Role;
use App\Modules\Users\Services\UserService;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;

final class UsersListExportService
{
    public function __construct(
        private readonly UserService $userService,
        private readonly UsersListWorkbook $workbook,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     */
    public function download(User $actor, array $filters): Response
    {
        $users = $this->userService->matching($filters, $actor);
        $roleLabels = Role::query()->pluck('display_name', 'name');
        $rows = $users->map(fn (User $user) => $this->row($user, $roleLabels))->values()->all();
        $contents = $this->workbook->build($rows);

        return response($contents, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="usuarios.xlsx"',
        ]);
    }

    /**
     * @param  Collection<string, string|null>  $roleLabels
     * @return list<string>
     */
    private function row(User $user, Collection $roleLabels): array
    {
        $persona = $user->persona;
        $roles = collect($user->roleNames())
            ->map(fn (string $name) => (string) ($roleLabels[$name] ?: $name))
            ->unique()
            ->values()
            ->implode(', ');

        $organizaciones = $persona && $persona->relationLoaded('organizaciones')
            ? $persona->organizaciones
                ->filter(fn ($membership) => (bool) $membership->estado)
                ->map(fn ($membership) => (string) ($membership->organizacion?->nombre ?? ''))
                ->filter()
                ->unique()
                ->values()
                ->implode(', ')
            : '';

        $clubes = $user->relationLoaded('clubs')
            ? $user->clubs->pluck('nombre')->filter()->unique()->values()->implode(', ')
            : '';

        return [
            (string) ($persona?->full_name ?: $user->name),
            (string) $user->email,
            (string) ($persona?->tipo_identificacion ?? ''),
            (string) ($persona?->identificacion ?? ''),
            (string) ($persona?->telefono ?? ''),
            $roles,
            $user->is_active ? 'Activo' : 'Inactivo',
            $organizaciones,
            $clubes,
        ];
    }
}
